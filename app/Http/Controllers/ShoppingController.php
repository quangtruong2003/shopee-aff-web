<?php

namespace App\Http\Controllers;

use App\Models\ConvertedLink;
use App\Models\User;
use App\Services\ShoppingService;
use App\Services\TelegramShoppingBulk;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ShoppingController extends Controller
{
    public function __construct(private ShoppingService $shopping) {}

    public function convert(Request $request): JsonResponse
    {
        $data = $request->validate(['input' => ['required', 'string', 'max:2048']]);

        return $this->json($this->shopping->convert($this->user($request), $data['input'], $this->source($request)));
    }

    public function bulk(Request $request): JsonResponse
    {
        abort_unless($this->shopping->bulkEnabled(), 503, 'Đổi nhiều link đang tạm tắt.');
        $rawList = $request->has('inputs')
            ? $request->input('inputs')
            : ($request->has('urls')
                ? $request->input('urls')
                : ($request->has('url') ? [$request->input('url')] : null));

        $validated = validator(
            ['urls' => $rawList],
            ['urls' => ['required', 'array', 'list', 'min:1', 'max:10'], 'urls.*' => ['required', 'string', 'max:2048']],
        )->validate();

        $user = $this->user($request);
        $this->shopping->requireTerms($user);
        $items = [];
        $deadline = microtime(true) + 25.0;
        $truncated = false;
        foreach ($validated['urls'] as $input) {
            if (connection_aborted() !== 0 || microtime(true) >= $deadline) {
                $truncated = true;
                break;
            }
            try {
                $items[] = ['ok' => true, 'result' => $this->shopping->convert($user, $input, $this->source($request))];
            } catch (ValidationException $e) {
                $items[] = ['ok' => false, 'error' => $e->errors()['input'][0] ?? 'Không đổi được link.'];
            } catch (HttpException $e) {
                if ($e->getStatusCode() !== 429) {
                    throw $e;
                }
                $items[] = ['ok' => false, 'error' => 'Đã đạt giới hạn đổi link.'];
            }
        }

        return $this->json(['items' => $items, 'truncated' => $truncated]);
    }

    public function cancelBulk(Request $request, string $batchId): JsonResponse
    {
        abort_unless($this->shopping->bulkEnabled(), 503, 'Đổi nhiều link đang tạm tắt.');
        $cancelled = app(TelegramShoppingBulk::class)->cancelBatch($this->user($request), $batchId);

        return $this->json(['batch_id' => $batchId, 'cancelled' => $cancelled]);
    }

    public function history(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:120'], 'source' => ['nullable', 'in:web,tg'],
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        return $this->json($this->shopping->history($this->user($request), $filters));
    }

    public function favorites(Request $request): JsonResponse
    {
        $data = $request->validate(['page' => ['nullable', 'integer', 'min:1', 'max:1000']]);

        return $this->json($this->shopping->favorites($this->user($request), (int) ($data['page'] ?? 1)));
    }

    public function saveFavorite(Request $request, int $link): JsonResponse
    {
        $this->shopping->saveFavorite($this->user($request), $link);

        return $this->json(['saved' => true]);
    }

    public function removeFavorite(Request $request, int $link): JsonResponse
    {
        $this->shopping->removeFavorite($this->user($request), $link);

        return $this->json(['saved' => false]);
    }

    public function priceAlert(Request $request, int $link): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $this->shopping->setPriceAlert($this->user($request), $link, (bool) $data['enabled']);

        return $this->json(['enabled' => (bool) $data['enabled']]);
    }

    public function deals(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->json($this->shopping->deals($this->user($request), $data['q'] ?? '', (int) ($data['page'] ?? 1)));
    }

    public function vouchers(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:120'], 'page' => ['nullable', 'integer', 'min:1', 'max:100']]);

        return $this->json($this->shopping->vouchers($data['q'] ?? '', (int) ($data['page'] ?? 1)));
    }

    public function price(Request $request, string $item): JsonResponse
    {
        $data = $request->validate(['days' => ['nullable', 'integer', 'in:30,90,180,365']]);

        return $this->json($this->shopping->price($item, (int) ($data['days'] ?? 90)));
    }

    private function user(Request $request): User
    {
        $identity = $request->attributes->get('telegram_mini_user') ?? $request->user();
        abort_unless($identity instanceof User, 401);
        $user = User::query()->whereKey($identity->id)->whereNull('merged_into_user_id')->first();
        abort_if($user === null, 401, 'Phiên không còn hợp lệ.');

        return $user;
    }

    private function source(Request $request): string
    {
        return $request->attributes->has('telegram_mini_user') ? ConvertedLink::SOURCE_TELEGRAM : ConvertedLink::SOURCE_WEB;
    }

    private function json(array $data): JsonResponse
    {
        return response()->json($data, 200, ['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer', 'X-Robots-Tag' => 'noindex, nofollow']);
    }
}
