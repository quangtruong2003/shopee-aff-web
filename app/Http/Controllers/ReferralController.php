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
        $settings = AppSetting::current();
        abort_unless($settings->isReferralEnabled(), 404);

        /** @var User|null $user */
        $user = $request->user();
        $program = [
            'qualifying_comm_min_vnd' => $settings->effectiveReferralQualifyingCommMinVnd(),
            'hold_days' => $settings->effectiveReferralHoldDays(),
            'activation_bonus_enabled' => $settings->isReferralActivationBonusEnabled(),
            'referrer_fixed_bonus_vnd' => $settings->isReferralActivationBonusEnabled()
                ? $settings->effectiveReferralReferrerFixedBonusVnd()
                : 0,
            'referee_welcome_bonus_vnd' => $settings->isReferralActivationBonusEnabled()
                ? $settings->effectiveReferralRefereeWelcomeBonusVnd()
                : 0,
            'post_signup_bind_hours' => $settings->effectiveReferralPostSignupBindHours(),
            'reward_duration_days' => $settings->effectiveReferralRewardDurationDays(),
            'withdrawal_fee_vnd' => (int) $settings->withdrawal_fee_vnd,
        ];

        if ($user === null) {
            return response()
                ->view('referrals.index', [
                    'appSetting' => $settings,
                    'user' => null,
                    'program' => $program,
                    'stats' => null,
                    'activeTab' => 'referrals',
                    'referrals' => null,
                    'commissions' => null,
                    'referredByUser' => null,
                    'canBindPostSignup' => false,
                ])
                ->header('X-Robots-Tag', 'noindex, follow');
        }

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
                'program' => $program,
                'stats' => $stats,
                'activeTab' => $activeTab,
                'referrals' => $referrals,
                'commissions' => $commissions,
                'referredByUser' => $referredByUser,
                'canBindPostSignup' => (bool) ($stats['can_bind_post_signup'] ?? false),
            ])
            ->header('Cache-Control', 'private, no-store, no-transform')
            ->header('X-Robots-Tag', 'noindex, follow');
    }

    public function bindCode(Request $request, ReferralService $referralService): RedirectResponse
    {
        abort_unless(AppSetting::current()->isReferralEnabled(), 404);

        $validated = $request->validate([
            'referral_code' => ['required', 'string', 'min:4', 'max:16', 'regex:/^[A-Za-z0-9]+$/'],
        ], [
            'referral_code.required' => 'Vui lòng nhập mã mời.',
            'referral_code.min' => 'Mã mời phải có ít nhất 4 ký tự.',
            'referral_code.max' => 'Mã mời không được vượt quá 16 ký tự.',
            'referral_code.regex' => 'Mã mời chỉ gồm chữ cái và số.',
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
            ->with('success', 'Đã gắn mã mời thành công. Khoản thưởng chào mừng sẽ được ghi nhận khi đơn hàng đủ điều kiện đối soát.');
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
