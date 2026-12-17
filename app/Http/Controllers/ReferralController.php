<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Referral;
use App\Models\ReferralCommission;
use App\Models\User;
use App\Services\ReferralService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;
use Throwable;

class ReferralController extends Controller
{
    public function redirect(Request $request, string $code, ReferralService $referralService): RedirectResponse
    {
        $destination = $this->sanitizeDestination($request->query('to'));
        $response = redirect($destination, 302);

        try {
            if (! AppSetting::current()->isReferralEnabled()) {
                return $response;
            }

            $existing = $referralService->currentAttributionPayload($request);
            $payload = $referralService->captureClick($code, $request, $destination);

            if ($payload === null) {
                return $response;
            }

            if ($request->hasSession()) {
                $request->session()->put(ReferralService::SESSION_KEY, $payload);
            }

            $isUnchangedFirstTouch = $existing !== null
                && $existing['referrer_id'] === $payload['referrer_id']
                && $existing['code'] === $payload['code']
                && $existing['click_id'] === $payload['click_id']
                && $existing['expires_at'] === $payload['expires_at'];

            if (! $isUnchangedFirstTouch) {
                $minutes = max(1, (int) ceil(($payload['expires_at'] - now()->timestamp) / 60));
                $encoded = json_encode($payload, JSON_THROW_ON_ERROR);

                $response->withCookie(cookie(
                    name: ReferralService::ATTR_COOKIE,
                    value: $encoded,
                    minutes: $minutes,
                    path: '/',
                    domain: config('session.domain'),
                    secure: (bool) (config('session.secure') ?? $request->isSecure()),
                    httpOnly: true,
                    raw: false,
                    sameSite: 'lax',
                ));
            }
        } catch (Throwable) {
            // Never reveal code validity or block public landing redirect.
        }

        return $response;
    }

    public function index(Request $request, ReferralService $referralService): Response
    {
        /** @var User $user */
        $user = $request->user();
        $settings = AppSetting::current();
        $stats = $referralService->dashboardStatsFor($user);

        $rawTab = $request->query('tab', 'referrals');
        $activeTab = is_string($rawTab) && in_array($rawTab, ['referrals', 'commissions'], true)
            ? $rawTab
            : 'referrals';

        $referrals = Referral::query()
            ->where('referrer_id', $user->id)
            ->with(['referredUser:id,name,created_at'])
            ->latest('id')
            ->paginate(10, ['*'], 'referrals_page')
            ->withQueryString();

        $commissions = ReferralCommission::query()
            ->where('referrer_id', $user->id)
            ->with(['referredUser:id,name'])
            ->latest('id')
            ->paginate(12, ['*'], 'commissions_page')
            ->withQueryString();

        $referredByUser = $user->referred_by_user_id !== null
            ? User::query()->select(['id', 'name', 'referral_code'])->find($user->referred_by_user_id)
            : null;

        return response()
            ->view('referrals.index', [
                'appSetting' => $settings,
                'user' => $user,
                'stats' => $stats,
                'activeTab' => $activeTab,
                'referrals' => $referrals,
                'commissions' => $commissions,
                'referredByUser' => $referredByUser,
                'canBindPostSignup' => (bool) ($stats['can_bind_post_signup'] ?? false),
                'vipWalletConversionEnabled' => $settings->isVipEnabled() && $settings->isVipWalletConversionEnabled(),
            ])
            ->header('Cache-Control', 'private, no-store, no-transform')
            ->header('X-Robots-Tag', 'noindex, follow');
    }

    public function bindCode(Request $request, ReferralService $referralService): RedirectResponse
    {
        $validated = $request->validate([
            'referral_code' => ['required', 'string', 'min:4', 'max:16', 'regex:/^[A-Za-z0-9]+$/'],
        ], [
            'referral_code.required' => 'Vui lòng nhập mã giới thiệu.',
            'referral_code.min' => 'Mã giới thiệu phải có ít nhất 4 ký tự.',
            'referral_code.max' => 'Mã giới thiệu không được vượt quá 16 ký tự.',
            'referral_code.regex' => 'Mã giới thiệu chỉ gồm chữ cái và số.',
        ]);

        try {
            /** @var User $user */
            $user = $request->user();
            $referralService->bindPostSignup($user, (string) $validated['referral_code'], $request);
        } catch (RuntimeException $exception) {
            return redirect()
                ->route('referrals.index')
                ->withErrors(['referral_code' => $exception->getMessage()])
                ->with('error', $exception->getMessage())
                ->withInput();
        }

        return redirect()
            ->route('referrals.index')
            ->with('success', 'Đã gắn mã giới thiệu thành công! Khi hoàn tất đơn hàng đủ điều kiện, bạn sẽ nhận ưu đãi chào mừng.');
    }

    private function sanitizeDestination(mixed $raw): string
    {
        if (! is_string($raw)) {
            return '/';
        }

        $target = trim($raw);
        if ($target === '' || strlen($target) > 512) {
            return '/';
        }

        if (! str_starts_with($target, '/') || str_starts_with($target, '//')) {
            return '/';
        }

        if (str_contains($target, '\\') || preg_match('/[\x00-\x20]/', $target) === 1) {
            return '/';
        }

        $parts = parse_url($target);
        if (
            ! is_array($parts)
            || isset($parts['scheme'])
            || isset($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
        ) {
            return '/';
        }

        return $target;
    }
}
