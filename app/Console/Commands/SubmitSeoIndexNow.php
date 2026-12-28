<?php

namespace App\Console\Commands;

use App\Services\AdminNotificationService;
use App\Services\SeoManager;
use Illuminate\Console\Command;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

class SubmitSeoIndexNow extends Command
{
    protected $signature = 'seo:indexnow {--all : Resubmit all currently eligible URLs}';

    protected $description = 'Notify IndexNow about added, updated and removed public SEO URLs';

    public function handle(SeoManager $seo): int
    {
        $key = $seo->indexNowKey();
        if (! app()->environment('production') || ! $key) {
            $this->info('IndexNow chưa được bật trên production.');

            return self::SUCCESS;
        }

        $stateKey = 'seo.indexnow.state.'.hash('sha256', $key);
        $previous = Cache::get($stateKey, []);
        $current = [];
        foreach ($seo->sitemapGroups() as $group) {
            foreach ($group as $entry) {
                $current[$entry['url']] = $entry['lastmod'] ?? 'static';
            }
        }

        $changes = $this->option('all') ? $current : array_diff_assoc($current, $previous);
        $removed = array_diff_key($previous, $current);
        $urls = array_slice(array_keys($changes + $removed), 0, 1000);
        if ($urls === []) {
            $this->info('Không có URL thay đổi.');

            return self::SUCCESS;
        }

        try {
            $response = Http::connectTimeout(3)->timeout(10)->post('https://api.indexnow.org/indexnow', [
                'host' => parse_url($seo->origin(), PHP_URL_HOST),
                'key' => $key,
                'keyLocation' => $seo->origin().'/indexnow-key.txt',
                'urlList' => $urls,
            ]);
        } catch (ConnectionException) {
            $this->warn('IndexNow chưa phản hồi. Giữ nguyên trạng thái để thử lại trong lịch tiếp theo.');
            app(AdminNotificationService::class)->send(
                'Gửi IndexNow thất bại',
                'Không kết nối được api.indexnow.org. Trạng thái URL được giữ nguyên để thử lại.',
                'warning',
                deduplicationKey: 'scheduled-failed:seo:indexnow',
            );

            return self::FAILURE;
        }

        if (! in_array($response->status(), [200, 202], true)) {
            $this->warn('IndexNow HTTP '.$response->status().'. Chưa ghi nhận gửi thành công.');
            app(AdminNotificationService::class)->send(
                'Gửi IndexNow thất bại',
                'api.indexnow.org trả về HTTP '.$response->status().'. Chưa ghi nhận gửi thành công.',
                'warning',
                deduplicationKey: 'scheduled-failed:seo:indexnow',
            );

            return self::FAILURE;
        }

        foreach ($urls as $url) {
            if (array_key_exists($url, $current)) {
                $previous[$url] = $current[$url];
            } else {
                unset($previous[$url]);
            }
        }
        Cache::forever($stateKey, $previous);
        $this->info('IndexNow đã tiếp nhận '.count($urls).' URL; không đồng nghĩa đã index.');

        return self::SUCCESS;
    }
}
