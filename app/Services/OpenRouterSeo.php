<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\Article;
use App\Models\ArticleCategory;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

class OpenRouterSeo
{
    private const BASE = 'https://openrouter.ai/api/v1';

    public function models(): array
    {
        try {
            return Cache::remember('seo.openrouter.models.v1', now()->addHour(), function (): array {
                $response = Http::acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)->get(self::BASE.'/models');
                if (! $response->successful() || ! is_array($response->json('data'))) {
                    throw new DomainException('Không tải được danh sách model.');
                }
                $options = [];
                foreach ($response->json('data') as $row) {
                    $id = $row['id'] ?? null;
                    $modalities = $row['architecture']['output_modalities'] ?? [];
                    if (! is_string($id) || ! $this->validModel($id) || ! in_array('text', $modalities, true)) {
                        continue;
                    }
                    $free = isset($row['pricing']['prompt'], $row['pricing']['completion']) && is_numeric($row['pricing']['prompt']) && is_numeric($row['pricing']['completion']) && (float) $row['pricing']['prompt'] === 0.0 && (float) $row['pricing']['completion'] === 0.0;
                    $options[$id] = $id.($free ? ' · Free' : '');
                }
                asort($options);

                return $options;
            });
        } catch (Throwable) {
            return [];
        }
    }

    public function validModel(string $model): bool
    {
        return strlen($model) <= 200 && preg_match('~^[A-Za-z0-9._-]+/[A-Za-z0-9._:-]+$~D', $model) === 1;
    }

    public function verifyKey(string $key): bool
    {
        try {
            $response = Http::withToken($key)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(8)->get(self::BASE.'/key');

            return $response->successful() && is_array($response->json('data')) && ! $response->json('data.is_management_key', false) && ! $response->json('data.is_provisioning_key', false);
        } catch (Throwable) {
            return false;
        }
    }

    public function keywords(): array
    {
        $options = [];
        foreach (config('seo-keywords', []) as $cluster) {
            foreach ($cluster['terms'] as $term) {
                $options[$term] = $term;
            }
        }

        return $options;
    }

    public function generate(string $keyword): Article
    {
        abort_unless(auth()->user()?->is_admin, 403);
        $settings = AppSetting::current(fresh: true);
        $key = $settings->effectiveOpenRouterKey();
        $model = $settings->effectiveOpenRouterModel();
        if ($key === '' || ! $this->validModel($model) || ! array_key_exists($keyword, $this->keywords())) {
            throw new DomainException('Hãy lưu API key, model và chọn từ khóa hợp lệ.');
        }
        $slug = Str::limit(Str::slug($keyword), 160, '');
        $categorySlug = 'lich-su-gia';
        foreach (config('seo-keywords', []) as $cluster => $data) {
            if (in_array($keyword, $data['terms'], true)) {
                $categorySlug = match ($cluster) {
                    'voucher', 'shipping', 'deals' => 'voucher',
                    'cashback', 'cashback-estimate', 'brand' => 'hoan-tien',
                    default => 'lich-su-gia',
                };
                break;
            }
        }
        $category = ArticleCategory::query()->where('slug', $categorySlug)->first();
        if (! $category || $slug === '' || Article::query()->where('slug', $slug)->exists()) {
            throw new DomainException('Chủ đề đã có bài hoặc chưa có danh mục. Chọn từ khóa khác.');
        }
        $lock = Cache::lock('seo.openrouter.generate', 90);
        if (! $lock->get()) {
            throw new DomainException('Đang có một yêu cầu tạo bài.');
        }
        try {
            if (Article::query()->where('slug', $slug)->exists()) {
                throw new DomainException('Chủ đề đã có bài.');
            }
            $dailyLimit = $settings->effectiveOpenRouterDailyLimit();
            if (RateLimiter::tooManyAttempts('seo.openrouter.daily', $dailyLimit)) {
                throw new DomainException("Đã đạt giới hạn {$dailyLimit} lượt tạo bài trong 24 giờ.");
            }
            RateLimiter::hit('seo.openrouter.daily', 86400);
            try {
                $response = Http::withToken($key)->acceptJson()->withoutRedirecting()->connectTimeout(5)->timeout(55)->post(self::BASE.'/chat/completions', [
                    'model' => $model,
                    'stream' => false,
                    'max_tokens' => $settings->effectiveOpenRouterMaxTokens(),
                    'messages' => [
                        ['role' => 'system', 'content' => $settings->effectiveOpenRouterSystemPrompt()],
                        ['role' => 'user', 'content' => 'Từ khóa mục tiêu: '.$keyword.'. Viết một hướng dẫn đúng nhu cầu, không nhồi từ khóa. Không nhắc tên thương hiệu của bất kỳ sàn nào; dùng cách gọi chung như "sàn đối tác". Tiền hoàn chỉ được xác nhận khi đơn đáp ứng điều kiện đối soát. Giá cuối cùng kiểm tra tại bước thanh toán.'],
                    ],
                ]);
                $content = $response->json('choices.0.message.content');
                if (! $response->successful() || ! is_string($content) || strlen($content) > 60000 || $response->json('choices.0.finish_reason') === 'length') {
                    throw new DomainException('Invalid completion.');
                }
                $content = preg_replace('/^\s*```(?:json)?\s*|\s*```\s*$/i', '', trim($content));
                $data = json_decode($content, true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($data)) {
                    throw new DomainException('Invalid draft.');
                }
                $draft = Validator::make($data, [
                    'title' => ['required', 'string', 'max:180'],
                    'summary' => ['required', 'string', 'max:1000'],
                    'body' => ['required', 'string', 'min:600', 'max:30000'],
                    'seo_title' => ['required', 'string', 'max:120'],
                    'seo_description' => ['required', 'string', 'max:300'],
                ])->validate();
                if (! str_contains($draft['body'], '## ') || preg_match('~https?://|<[^>]+>~i', $draft['body'])) {
                    throw new DomainException('Draft requires clean Markdown.');
                }
            } catch (Throwable) {
                throw new DomainException('OpenRouter không trả về bản nháp hợp lệ. Kiểm tra model, hạn mức và API key; yêu cầu có thể đã tiêu token.');
            }
            if (Article::query()->where('title', $draft['title'])->exists()) {
                throw new DomainException('Tiêu đề trùng với bài đã có. Không lưu bản nháp.');
            }
            $draftText = implode(' ', [$draft['title'], $draft['summary'], $draft['body'], $draft['seo_title'], $draft['seo_description'], $slug]);
            if (preg_match('/\bshopee\b/iu', $draftText) === 1) {
                throw new DomainException('Bản nháp chứa từ khóa thương hiệu bị cấm. Không lưu bản nháp.');
            }

            return Article::query()->create($draft + ['slug' => $slug, 'article_category_id' => $category->id, 'status' => 'draft', 'reviewed' => false, 'published_at' => null]);
        } finally {
            $lock->release();
        }
    }
}
