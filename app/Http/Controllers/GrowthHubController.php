<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\Mission;
use App\Models\PromoRedemption;
use App\Models\User;
use App\Models\UserBoostTicket;
use App\Services\CheckinMissionService;
use App\Services\PromoFlashService;
use App\Services\ReferralFraudService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use RuntimeException;

class GrowthHubController extends Controller
{
    public function index(
        Request $request,
        CheckinMissionService $checkinMissionService,
        PromoFlashService $promoFlashService,
    ): Response|RedirectResponse {
        $settings = AppSetting::current();
        abort_unless($settings->isMissionsEnabled() || $settings->isPromoCodesEnabled(), 404);

        /** @var User|null $user */
        $user = $request->user();
        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        $checkinState = $checkinMissionService->getCheckinState($user);
        $missions = $checkinMissionService->listMissionsWithProgress($user);

        $activeBoostTickets = UserBoostTicket::query()
            ->where('user_id', $user->id)
            ->usable()
            ->orderBy('expires_at')
            ->limit(12)
            ->get();

        $recentRedemptions = PromoRedemption::query()
            ->where('user_id', $user->id)
            ->with(['promoCode:id,code,name,reward_type,reward_value'])
            ->latest('id')
            ->limit(10)
            ->get();

        $flashCampaigns = $settings->isFlashDealsEnabled()
            ? $promoFlashService->activeFlashCampaigns()
            : collect();

        return response()
            ->view('growth.index', [
                'appSetting' => $settings,
                'user' => $user,
                'checkinState' => $checkinState,
                'missions' => $missions,
                'activeBoostTickets' => $activeBoostTickets,
                'recentRedemptions' => $recentRedemptions,
                'flashCampaigns' => $flashCampaigns,
                'missionsEnabled' => $settings->isMissionsEnabled(),
                'promoCodesEnabled' => $settings->isPromoCodesEnabled(),
                'flashDealsEnabled' => $settings->isFlashDealsEnabled(),
            ])
            ->header('Cache-Control', 'private, no-store, no-transform')
            ->header('X-Robots-Tag', 'noindex, follow');
    }

    public function checkin(
        Request $request,
        CheckinMissionService $checkinMissionService,
        ReferralFraudService $fraudService,
    ): RedirectResponse {
        abort_unless(AppSetting::current()->isMissionsEnabled(), 404);

        try {
            /** @var User $user */
            $user = $request->user();
            $result = $checkinMissionService->performCheckin(
                user: $user,
                source: 'web',
                ipHash: $fraudService->hmacHash($request->ip()),
            );
        } catch (RuntimeException|DomainException $exception) {
            return redirect()
                ->route('growth.index')
                ->with('error', $exception->getMessage());
        }

        return redirect()
            ->route('growth.index')
            ->with('success', (string) $result['message']);
    }

    public function claimMission(
        Request $request,
        Mission $mission,
        CheckinMissionService $checkinMissionService,
    ): RedirectResponse {
        abort_unless(AppSetting::current()->isMissionsEnabled(), 404);

        try {
            /** @var User $user */
            $user = $request->user();
            $claim = $checkinMissionService->claimMission($user, $mission);
        } catch (RuntimeException|DomainException $exception) {
            return redirect()
                ->route('growth.index')
                ->with('error', $exception->getMessage());
        }

        $rewardText = match ($claim->reward_type) {
            Mission::REWARD_WALLET_BONUS => '+'.number_format((int) $claim->reward_value, 0, ',', '.').'đ vào ví Khả dụng',
            Mission::REWARD_BOOST_TICKET => "Vé tăng +{$claim->reward_value}% hoàn tiền",
            Mission::REWARD_VIP_TRIAL_DAYS => "{$claim->reward_value} ngày trải nghiệm gói VIP",
            default => 'phần thưởng nhiệm vụ',
        };

        return redirect()
            ->route('growth.index')
            ->with('success', "Nhận thưởng thành công: {$mission->title} ({$rewardText}).");
    }

    public function redeemPromo(Request $request, PromoFlashService $promoFlashService): RedirectResponse
    {
        abort_unless(AppSetting::current()->isPromoCodesEnabled(), 404);

        $validated = $request->validate([
            'code' => ['required', 'string', 'min:2', 'max:64'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
        ], [
            'code.required' => 'Vui lòng nhập mã khuyến mãi.',
            'code.min' => 'Mã khuyến mãi không hợp lệ.',
            'code.max' => 'Mã khuyến mãi quá dài.',
            'idempotency_key.required' => 'Thiếu khóa giao dịch. Vui lòng thử lại.',
        ]);

        try {
            /** @var User $user */
            $user = $request->user();
            $result = $promoFlashService->redeemPromoCode(
                user: $user,
                rawCode: (string) $validated['code'],
                idempotencyKey: (string) $validated['idempotency_key'],
            );
        } catch (DomainException|RuntimeException $exception) {
            return back()
                ->withErrors(['promo_code' => $exception->getMessage()])
                ->with('error', $exception->getMessage())
                ->withInput();
        }

        $flashTone = ($result['consumed'] ?? true) ? 'success' : 'info';

        return back()->with($flashTone, (string) $result['message']);
    }
}
