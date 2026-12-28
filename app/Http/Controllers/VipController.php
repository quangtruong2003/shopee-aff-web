<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\User;
use App\Models\VipPlan;
use App\Models\VipSubscription;
use App\Services\VipService;
use DomainException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use RuntimeException;

class VipController extends Controller
{
    public function index(Request $request, VipService $vipService): Response
    {
        $settings = AppSetting::current();
        abort_unless($settings->isVipEnabled(), 404);

        /** @var User|null $user */
        $user = $request->user();
        $plans = $vipService->activePlans();

        $activeSubscription = null;
        $recentOrders = collect();
        $pendingVietQrOrder = null;
        $pendingVietQrDetails = null;
        $monthlyBoostUsedVnd = 0;

        if ($user !== null) {
            $activeSubscription = $user->activeVipSubscription()->with('plan')->first();
            $currentMonthKey = now('Asia/Ho_Chi_Minh')->format('Y-m');
            $monthlyBoostUsedVnd = $vipService->monthlyBoostUsedVnd((int) $user->id, $currentMonthKey);

            $recentOrders = $user->vipSubscriptions()
                ->with(['plan', 'promoCode'])
                ->latest('id')
                ->limit(15)
                ->get();

            $requestedOrderId = (int) ($request->session()->get('vip_vietqr_order_id') ?? $request->integer('vietqr'));

            // Query pending VietQR orders independently of recent history limits.
            $pendingVietQrQuery = $user->vipSubscriptions()
                ->with(['plan', 'promoCode'])
                ->where('payment_method', VipSubscription::METHOD_VIETQR)
                ->where('status', VipSubscription::STATUS_PENDING_PAYMENT);

            if ($requestedOrderId > 0) {
                $pendingVietQrOrder = (clone $pendingVietQrQuery)->whereKey($requestedOrderId)->first();
            }

            if ($pendingVietQrOrder === null) {
                $pendingVietQrOrder = $pendingVietQrQuery->latest('id')->first();
            }

            if ($pendingVietQrOrder instanceof VipSubscription) {
                $pendingVietQrDetails = $vipService->vietQrPaymentDetails($pendingVietQrOrder, $settings);
            }
        }

        return response()->view('vip.index', [
            'appSetting' => $settings,
            'user' => $user,
            'plans' => $plans,
            'activeSubscription' => $activeSubscription,
            'recentOrders' => $recentOrders,
            'pendingVietQrOrder' => $pendingVietQrOrder,
            'pendingVietQrDetails' => $pendingVietQrDetails,
            'availableBalance' => (int) ($user?->available_balance ?? 0),
            'walletDiscountPercent' => $settings->effectiveVipWalletDiscountPercent(),
            'vipEnabled' => $settings->isVipEnabled(),
            'walletConversionEnabled' => $settings->isVipWalletConversionEnabled(),
            'vietQrEnabled' => $settings->isVipVietQrEnabled(),
            'vietQrConfigured' => $settings->isVipVietQrConfigured(),
            'promoCodesEnabled' => $settings->isPromoCodesEnabled(),
            'currentMonthKey' => now('Asia/Ho_Chi_Minh')->format('Y-m'),
            'monthlyBoostUsedVnd' => $monthlyBoostUsedVnd,
        ]);
    }

    public function quote(Request $request, VipService $vipService): JsonResponse
    {
        abort_unless(AppSetting::current()->isVipEnabled(), 404);

        $validated = $request->validate([
            'vip_plan_id' => ['required', 'integer', 'exists:vip_plans,id'],
            'payment_method' => ['required', 'string', Rule::in([VipSubscription::METHOD_WALLET, VipSubscription::METHOD_VIETQR])],
            'promo_code' => ['nullable', 'string', 'max:64'],
        ], [
            'vip_plan_id.required' => 'Vui lòng chọn gói VIP.',
            'vip_plan_id.exists' => 'Gói VIP được chọn không tồn tại.',
            'payment_method.required' => 'Vui lòng chọn phương thức thanh toán.',
            'payment_method.in' => 'Phương thức thanh toán VIP không hợp lệ.',
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var VipPlan $plan */
        $plan = VipPlan::query()->findOrFail((int) $validated['vip_plan_id']);
        $promoCode = is_string($validated['promo_code'] ?? null) && trim($validated['promo_code']) !== ''
            ? trim($validated['promo_code'])
            : null;

        try {
            $quote = $vipService->calculateCheckoutQuote(
                user: $user,
                plan: $plan,
                paymentMethod: (string) $validated['payment_method'],
                promoCode: $promoCode,
            );
        } catch (DomainException|RuntimeException $exception) {
            return response()
                ->json([
                    'ok' => false,
                    'message' => $exception->getMessage(),
                ], 422)
                ->header('Cache-Control', 'private, no-store');
        }

        $availableBalance = (int) $user->available_balance;

        return response()
            ->json([
                'ok' => true,
                'quote' => $quote,
                'available_balance' => $availableBalance,
                'can_afford_wallet' => $availableBalance >= (int) $quote['paid_amount_vnd'],
            ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function purchaseWithWallet(Request $request, VipService $vipService): RedirectResponse
    {
        abort_unless(AppSetting::current()->isVipEnabled(), 404);

        $validated = $request->validate([
            'vip_plan_id' => ['required', 'integer', 'exists:vip_plans,id'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:64'],
        ], [
            'vip_plan_id.required' => 'Vui lòng chọn gói VIP cần nâng cấp.',
            'vip_plan_id.exists' => 'Gói VIP không tồn tại.',
            'idempotency_key.required' => 'Thiếu khóa chống trùng lặp giao dịch. Vui lòng thử lại.',
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var VipPlan $plan */
        $plan = VipPlan::query()->findOrFail((int) $validated['vip_plan_id']);
        $promoCode = is_string($validated['promo_code'] ?? null) && trim($validated['promo_code']) !== ''
            ? trim($validated['promo_code'])
            : null;

        try {
            $subscription = $vipService->purchaseWithWallet(
                user: $user,
                plan: $plan,
                idempotencyKey: (string) $validated['idempotency_key'],
                promoCode: $promoCode,
            );
        } catch (DomainException|RuntimeException $exception) {
            return redirect()
                ->route('vip.index')
                ->with('error', $exception->getMessage());
        }

        $paidFmt = number_format((int) $subscription->paid_amount_vnd, 0, ',', '.');
        $expiresLabel = $subscription->ends_at !== null
            ? $subscription->ends_at->timezone('Asia/Ho_Chi_Minh')->format('d/m/Y H:i')
            : '';

        $message = "Nâng cấp {$plan->name} thành công (-{$paidFmt}đ từ ví Khả dụng). "
            ."Gói VIP tăng +{$subscription->cashback_boost_percent_snapshot}% hoàn tiền"
            .($expiresLabel !== '' ? ", hiệu lực đến {$expiresLabel}." : '.');

        return redirect()
            ->route('vip.index')
            ->with('success', $message);
    }

    public function createVietQr(Request $request, VipService $vipService): RedirectResponse
    {
        abort_unless(AppSetting::current()->isVipEnabled(), 404);

        $validated = $request->validate([
            'vip_plan_id' => ['required', 'integer', 'exists:vip_plans,id'],
            'idempotency_key' => ['required', 'string', 'min:8', 'max:100'],
            'promo_code' => ['nullable', 'string', 'max:64'],
        ], [
            'vip_plan_id.required' => 'Vui lòng chọn gói VIP cần nâng cấp.',
            'vip_plan_id.exists' => 'Gói VIP không tồn tại.',
            'idempotency_key.required' => 'Thiếu khóa chống trùng lặp giao dịch. Vui lòng thử lại.',
        ]);

        /** @var User $user */
        $user = $request->user();
        /** @var VipPlan $plan */
        $plan = VipPlan::query()->findOrFail((int) $validated['vip_plan_id']);
        $promoCode = is_string($validated['promo_code'] ?? null) && trim($validated['promo_code']) !== ''
            ? trim($validated['promo_code'])
            : null;

        try {
            $subscription = $vipService->createVietQrOrder(
                user: $user,
                plan: $plan,
                idempotencyKey: (string) $validated['idempotency_key'],
                promoCode: $promoCode,
            );
        } catch (DomainException|RuntimeException $exception) {
            return redirect()
                ->route('vip.index')
                ->with('error', $exception->getMessage());
        }

        $paidFmt = number_format((int) $subscription->paid_amount_vnd, 0, ',', '.');

        return redirect()
            ->route('vip.index', ['vietqr' => $subscription->id])
            ->with('vip_vietqr_order_id', $subscription->id)
            ->with('success', "Đã tạo lệnh chuyển khoản VietQR cho {$plan->name} ({$paidFmt}đ). Chuyển khoản đúng mã {$subscription->transfer_code} để kích hoạt VIP.");
    }

    public function cancelVietQr(Request $request, VipSubscription $subscription, VipService $vipService): RedirectResponse
    {
        abort_unless(AppSetting::current()->isVipEnabled(), 404);

        /** @var User $user */
        $user = $request->user();

        try {
            $cancelled = $vipService->cancelPendingVietQrOrder($user, $subscription);
        } catch (DomainException|RuntimeException $exception) {
            return redirect()
                ->route('vip.index')
                ->with('error', $exception->getMessage());
        }

        $code = $cancelled->transfer_code ?: "#{$cancelled->id}";

        return redirect()
            ->route('vip.index')
            ->with('success', "Đã hủy lệnh chuyển khoản VietQR {$code}.");
    }
}
