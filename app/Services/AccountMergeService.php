<?php

namespace App\Services;

use App\Models\LegalDocument;
use App\Models\User;
use App\Models\WalletTransaction;
use App\Models\Withdrawal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class AccountMergeService
{
    public function __construct(private WalletService $wallet, private MiniAppSecurityCode $security) {}

    public function start(User $target, string $session): array
    {
        abort_unless(TelegramRuntime::enabled('account_merge_enabled'), 503);
        $token = bin2hex(random_bytes(16));
        $id = (string) Str::uuid();
        DB::transaction(function () use ($target, $session, $token, $id): void {
            $target = User::query()->whereKey($target->id)->lockForUpdate()->firstOrFail();
            CanonicalAccount::assertActive($target);
            abort_if($target->is_admin || $target->telegram_id || ! LegalDocument::hasAccepted($target), 422, 'Tài khoản này không đủ điều kiện liên kết.');
            DB::table('account_merge_requests')->where('target_user_id', $target->id)->whereIn('status', ['issued', 'claimed', 'confirmed'])->update(['status' => 'cancelled', 'updated_at' => now()]);
            DB::table('account_merge_requests')->insert([
                'id' => $id, 'target_user_id' => $target->id, 'token_hash' => hash('sha256', $token),
                'web_session_hash' => $session, 'target_identity' => $this->security->identity($target),
                'status' => 'issued', 'expires_at' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 3);

        return ['id' => $id, 'code' => $token, 'expires_at' => now()->addMinutes(10)->timestamp];
    }

    public function claim(User $source, string $token, string $session, int $sessionId): array
    {
        abort_unless(TelegramRuntime::enabled('account_merge_enabled'), 503);
        $row = DB::table('account_merge_requests')->where('token_hash', hash('sha256', $token))->first();
        abort_unless($row && $row->status === 'issued', 404, 'Mã không hợp lệ.');

        return DB::transaction(function () use ($row, $source, $session, $sessionId): array {
            [$source, $target] = $this->accounts($source->id, $row->target_user_id);
            $row = $this->request($row->id);
            $this->assertMiniSession($source, $sessionId);
            abort_unless($row->status === 'issued' && $row->source_user_id === null && $source->telegram_id && ! $source->is_admin && ! $target->is_admin
                && hash_equals($row->target_identity, $this->security->identity($target)), 409, 'Yêu cầu đã thay đổi.');
            abort_unless(LegalDocument::hasAccepted($source) && LegalDocument::hasAccepted($target), 403);
            $preview = $this->preview($source, $target);
            DB::table('account_merge_requests')->where('id', $row->id)->update([
                'source_user_id' => $source->id, 'mini_session_hash' => $session, 'mini_session_id' => $sessionId,
                'preview_hash' => $this->fingerprint($source, $target, $preview), 'preview' => json_encode($preview, JSON_THROW_ON_ERROR),
                'status' => 'claimed', 'updated_at' => now(),
            ]);

            return ['id' => $row->id, 'status' => 'claimed', 'preview' => $preview];
        }, 3);
    }

    public function sourceConfirm(User $source, string $id, string $session, int $sessionId): array
    {
        abort_unless(TelegramRuntime::enabled('account_merge_enabled'), 503);
        $row = DB::table('account_merge_requests')->where('id', $id)->where('source_user_id', $source->id)->first();
        abort_unless($row, 404);

        return DB::transaction(function () use ($row, $source, $session, $sessionId): array {
            [$source, $target] = $this->accounts($source->id, $row->target_user_id);
            $row = $this->request($row->id);
            $this->assertMiniSession($source, $sessionId);
            abort_unless($row->status === 'claimed' && (int) $row->mini_session_id === $sessionId && hash_equals($row->mini_session_hash, $session), 409);
            $preview = $this->preview($source, $target);
            abort_unless(hash_equals($row->preview_hash, $this->fingerprint($source, $target, $preview)), 409, 'Dữ liệu đã thay đổi. Hãy tạo yêu cầu mới.');
            DB::table('account_merge_requests')->where('id', $row->id)->update(['status' => 'confirmed', 'source_confirmed_at' => now(), 'updated_at' => now()]);

            return ['id' => $row->id, 'status' => 'confirmed', 'preview' => $preview];
        }, 3);
    }

    public function webStatus(User $target, string $id, string $session): array
    {
        $row = DB::table('account_merge_requests')->where('id', $id)->where('target_user_id', $target->id)->first();
        abort_unless($row && hash_equals($row->web_session_hash, $session), 404);

        return ['id' => $id, 'status' => $row->expires_at <= now()->toDateTimeString() && in_array($row->status, ['issued', 'claimed', 'confirmed'], true) ? 'expired' : $row->status, 'preview' => $row->preview ? json_decode($row->preview, true, 32, JSON_THROW_ON_ERROR) : null];
    }

    public function confirm(User $target, string $id, string $session): array
    {
        abort_unless(TelegramRuntime::enabled('account_merge_enabled'), 503);
        $row = DB::table('account_merge_requests')->where('id', $id)->where('target_user_id', $target->id)->first();
        abort_unless($row && hash_equals($row->web_session_hash, $session) && $row->source_user_id, 404);

        return DB::transaction(function () use ($row, $target, $session): array {
            $rowId = $row->id;
            // The two user rows are always acquired in ascending ID order.
            // The existing immutable ledger is never reparented or rewritten.
            [$source, $target] = $this->accounts($row->source_user_id, $target->id, true);
            $current = DB::table('account_merge_requests')->where('id', $rowId)->lockForUpdate()->first();
            if (in_array($current->status, ['completed', 'review'], true)) {
                return ['id' => $rowId, 'status' => $current->status];
            }
            CanonicalAccount::assertActive($source);
            CanonicalAccount::assertActive($target);
            $row = $this->request($rowId);
            $this->assertMiniSession($source, (int) $row->mini_session_id);
            abort_unless($row->status === 'confirmed' && hash_equals($row->web_session_hash, $session)
                && hash_equals($row->target_identity, $this->security->identity($target)), 409);
            $preview = $this->preview($source, $target);
            abort_unless(hash_equals($row->preview_hash, $this->fingerprint($source, $target, $preview)), 409, 'Dữ liệu đã thay đổi. Hãy tạo yêu cầu mới.');
            if ($preview['reasons'] !== []) {
                DB::table('account_merge_requests')->where('id', $rowId)->update(['status' => 'review', 'updated_at' => now()]);
                $reviewUserIds = array_values(array_unique([(int) $source->id, (int) $target->id]));
                DB::afterCommit(static function () use ($reviewUserIds): void {
                    $engine = app(MemberRiskEngine::class);
                    foreach ($reviewUserIds as $reviewUserId) {
                        try {
                            $member = User::query()->find($reviewUserId);
                            if ($member === null) {
                                continue;
                            }
                            if (method_exists($engine, 'evaluateSafely')) {
                                $engine->evaluateSafely($member, 'merge_review');
                            } else {
                                $engine->evaluateUser($member);
                            }
                        } catch (Throwable $exception) {
                            Log::warning('Advisory risk evaluation failed on merge review.', [
                                'user_id' => $reviewUserId,
                                'exception_class' => $exception::class,
                            ]);
                        }
                    }
                });

                return ['id' => $rowId, 'status' => 'review'];
            }
            foreach (['pending', 'available'] as $bucket) {
                $amount = (int) $source->{$bucket.'_balance'};
                if ($amount !== 0) {
                    $operation = (string) Str::uuid();
                    $this->wallet->recordLedgerEntry($source, WalletTransaction::TYPE_ACCOUNT_MERGE, $bucket, -$amount, note: 'Chuyển số dư hợp nhất '.$rowId, operationId: $operation);
                    $this->wallet->recordLedgerEntry($target, WalletTransaction::TYPE_ACCOUNT_MERGE, $bucket, $amount, note: 'Nhận số dư hợp nhất '.$rowId, operationId: $operation);
                }
            }
            $source->refresh();
            $target->refresh();
            abort_unless($source->available_balance === 0 && $source->pending_balance === 0
                && $target->available_balance === $preview['total']['available'] && $target->pending_balance === $preview['total']['pending'], 409);
            $telegram = ['telegram_id' => $source->telegram_id, 'telegram_username' => $source->telegram_username, 'telegram_avatar_url' => $source->telegram_avatar_url];
            $source->forceFill(['telegram_id' => null, 'telegram_username' => null, 'telegram_avatar_url' => null, 'remember_token' => null,
                'bank_code' => null, 'bank_account_number' => null, 'bank_account_name' => null, 'merged_into_user_id' => $target->id, 'withdrawal_locked' => true])->save();
            $target->forceFill([...$telegram, 'remember_token' => Str::random(60)])->save();
            DB::table('telegram_shopping_items')->where('user_id', $source->id)->whereNotIn('status', ['done', 'discarded'])->update(['status' => 'discarded', 'input' => null, 'updated_at' => now()]);
            foreach (['converted_links', 'cashback_orders', 'withdrawals', 'shopping_favorites', 'member_support_requests', 'member_notifications', 'privacy_requests'] as $table) {
                DB::table($table)->where('user_id', $source->id)->update(['user_id' => $target->id]);
            }
            // Preserve opt-outs when combining accounts. Do not inherit email fallback consent.
            $preferences = app(MemberNotificationOutbox::class);
            $from = $preferences->preferences($source);
            $to = $preferences->preferences($target);
            DB::table('member_notification_preferences')->updateOrInsert(['user_id' => $target->id], [
                'orders' => $from['orders'] && $to['orders'], 'wallet' => $from['wallet'] && $to['wallet'],
                'email_fallback' => false, 'telegram_blocked' => $from['telegram_blocked'], 'updated_at' => now(),
            ]);
            DB::table('member_notifications')->where('user_id', $target->id)->whereIn('status', ['queued', 'sending'])->update(['status' => 'in_app', 'updated_at' => now()]);
            DB::table('attribution_aliases')->insert(['source_user_id' => $source->id, 'canonical_user_id' => $target->id, 'attribution_code' => $source->attribution_code, 'merge_request_id' => $rowId, 'created_at' => now()]);
            $ids = [$source->id, $target->id];
            DB::table('telegram_mini_app_sessions')->whereIn('user_id', $ids)->whereNull('revoked_at')->update(['revoked_at' => now()]);
            DB::table('telegram_link_tokens')->whereIn('user_id', $ids)->whereNull('used_at')->update(['used_at' => now()]);
            DB::table('telegram_conversations')->whereIn('user_id', $ids)->delete();
            DB::table('mini_app_security_codes')->whereIn('user_id', $ids)->delete();
            DB::table('withdrawal_otp_challenges')->whereIn('user_id', $ids)->whereNull('consumed_at')->update(['consumed_at' => now()]);
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))->whereIn('user_id', $ids)->delete();
            }
            DB::table('account_merge_requests')->where('id', $rowId)->update(['status' => 'completed', 'completed_at' => now(), 'updated_at' => now()]);
            DB::table('account_merge_requests')->where('id', '!=', $rowId)->whereIn('status', ['issued', 'claimed', 'confirmed'])->where(fn ($q) => $q->whereIn('source_user_id', $ids)->orWhereIn('target_user_id', $ids))->update(['status' => 'cancelled', 'updated_at' => now()]);

            if (MemberNotificationOutbox::configured()) {
                app(MemberNotificationOutbox::class)->emit($target, 'account_merged', $rowId);
            }

            return ['id' => $rowId, 'status' => 'completed', 'telegram_id' => $telegram['telegram_id']];
        }, 3);
    }

    public function cancel(User $user, string $id, string $session, bool $mini): void
    {
        $owner = $mini ? 'source_user_id' : 'target_user_id';
        $hash = $mini ? 'mini_session_hash' : 'web_session_hash';
        $updated = DB::table('account_merge_requests')->where('id', $id)->where($owner, $user->id)->where($hash, $session)
            ->whereIn('status', ['issued', 'claimed', 'confirmed'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        abort_unless($updated === 1, 409);
    }

    private function request(string $id): object
    {
        $row = DB::table('account_merge_requests')->where('id', $id)->lockForUpdate()->first();
        abort_unless($row && $row->expires_at > now()->toDateTimeString(), 409, 'Yêu cầu đã hết hạn.');

        return $row;
    }

    private function accounts(int $sourceId, int $targetId, bool $allowArchived = false): array
    {
        abort_if($sourceId === $targetId, 422);
        $accounts = User::query()->whereIn('id', [$sourceId, $targetId])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        abort_unless($accounts->count() === 2, 404);
        if (! $allowArchived) {
            foreach ($accounts as $user) {
                CanonicalAccount::assertActive($user);
            }
        }

        return [$accounts[$sourceId], $accounts[$targetId]];
    }

    private function assertMiniSession(User $source, int $id): void
    {
        $session = DB::table('telegram_mini_app_sessions')->where('id', $id)->where('user_id', $source->id)
            ->where('telegram_id', $source->telegram_id)->whereNull('revoked_at')->where('expires_at', '>', now())->lockForUpdate()->first();
        abort_unless($session, 401, 'Phiên Telegram đã hết hạn.');
    }

    private function preview(User $source, User $target): array
    {
        $reasons = [];
        if ($source->is_admin || $target->is_admin || ! $source->telegram_id || $target->telegram_id) {
            $reasons[] = 'identity_conflict';
        }
        // No silent credential/bank/policy selection. Unambiguous Telegram-only sources
        // can merge automatically; everything else is reviewed without moving funds.
        if ($source->email || $source->google_id || $source->password || ! $target->email_verified_at || ! $target->email || (! $target->password && ! $target->google_id)) {
            $reasons[] = 'credential_conflict';
        }
        if ($source->hasBankInfo() || $source->bank_code || $source->bank_account_number || $source->bank_account_name) {
            $reasons[] = 'bank_review';
        }
        if ($source->withdrawal_locked || $target->withdrawal_locked || $source->custom_cashback_rate !== $target->custom_cashback_rate) {
            $reasons[] = 'restriction_or_policy';
        }
        if (! LegalDocument::hasAccepted($source) || ! LegalDocument::hasAccepted($target)) {
            $reasons[] = 'terms_required';
        }
        $ids = [$source->id, $target->id];
        if (DB::table('withdrawals')->whereIn('user_id', $ids)->where('status', Withdrawal::STATUS_PENDING)->exists()) {
            $reasons[] = 'pending_withdrawal';
        }
        if (DB::table('privacy_requests')->whereIn('user_id', $ids)->where('status', '!=', 'closed')->exists()
            || DB::table('member_support_requests')->whereIn('user_id', $ids)->where('status', '!=', 'resolved')->exists()
            || DB::table('cashback_orders')->whereIn('user_id', $ids)->where('attribution_review', true)->exists()) {
            $reasons[] = 'open_review';
        }
        if (DB::table('attribution_aliases')->where('canonical_user_id', $source->id)->exists()) {
            $reasons[] = 'alias_chain';
        }
        if (DB::table('telegram_shopping_items')->whereIn('user_id', $ids)->whereIn('status', ['queued', 'processing'])->exists()) {
            $reasons[] = 'active_shopping';
        }
        if (DB::table('cashback_orders as a')->join('cashback_orders as b', function ($join): void {
            $join->on('a.order_id', '=', 'b.order_id');
        })->where('a.user_id', $source->id)->where('b.user_id', $target->id)->exists()) {
            $reasons[] = 'duplicate_order';
        }
        if (DB::table('shopping_favorites as a')->join('shopping_favorites as b', function ($join): void {
            $join->on('a.country', '=', 'b.country')->on('a.shop_id', '=', 'b.shop_id')->on('a.item_id', '=', 'b.item_id');
        })->where('a.user_id', $source->id)->where('b.user_id', $target->id)->exists()) {
            $reasons[] = 'duplicate_favorite';
        }
        $integrity = app(LedgerIntegrity::class);
        foreach ([$source, $target] as $user) {
            if (! $integrity->matches($user) || (int) $user->available_balance < 0 || (int) $user->pending_balance < 0) {
                $reasons[] = 'ledger_mismatch';
            }
        }
        $data = fn (User $user): array => ['member_code' => $user->trackingCode(), 'available' => (int) $user->available_balance, 'pending' => (int) $user->pending_balance,
            'orders' => $user->cashbackOrders()->count(), 'links' => $user->convertedLinks()->count(), 'withdrawals' => $user->withdrawals()->count()];

        return ['source' => $data($source), 'target' => $data($target), 'total' => ['available' => $source->available_balance + $target->available_balance, 'pending' => $source->pending_balance + $target->pending_balance], 'reasons' => array_values(array_unique($reasons))];
    }

    private function fingerprint(User $source, User $target, array $preview): string
    {
        $hasOpeningTable = Schema::hasTable('wallet_opening_reconciliations');
        $versions = [];
        foreach ([$source, $target] as $user) {
            $versions[] = [
                'wallet_transactions' => DB::table('wallet_transactions')
                    ->where('user_id', $user->id)
                    ->selectRaw('COUNT(*) AS c, COALESCE(MIN(id), 0) AS min_id, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(amount_vnd), 0) AS sum_amt, COALESCE(SUM(balance_after), 0) AS sum_after')
                    ->first(),
                'wallet_opening_reconciliations' => $hasOpeningTable
                    ? DB::table('wallet_opening_reconciliations')
                        ->where('user_id', $user->id)
                        ->selectRaw('COUNT(*) AS c, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(opening_balance_vnd), 0) AS sum_open')
                        ->first()
                    : null,
                'cashback_orders' => DB::table('cashback_orders')
                    ->where('user_id', $user->id)
                    ->selectRaw("COUNT(*) AS c, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(cashback_amount_vnd), 0) AS sum_cb, COALESCE(SUM(unlocked_amount_vnd), 0) AS sum_un, COALESCE(SUM(CASE WHEN attribution_review = 1 THEN 1 ELSE 0 END), 0) AS rev_c, COALESCE(SUM(CASE WHEN payout_status = 'pending' THEN 1 ELSE 0 END), 0) AS pend_c, COALESCE(SUM(CASE WHEN payout_status = 'ready' THEN 1 ELSE 0 END), 0) AS rdy_c, COALESCE(SUM(CASE WHEN payout_status = 'unlocked' THEN 1 ELSE 0 END), 0) AS unl_c, COALESCE(SUM(CASE WHEN payout_status = 'cancelled' THEN 1 ELSE 0 END), 0) AS can_c, COALESCE(SUM(CASE WHEN payout_status = 'clawback' THEN 1 ELSE 0 END), 0) AS clw_c, COALESCE(MAX(updated_at), '') AS max_u")
                    ->first(),
                'converted_links' => DB::table('converted_links')
                    ->where('user_id', $user->id)
                    ->selectRaw("COUNT(*) AS c, COALESCE(MAX(id), 0) AS max_id, COALESCE(MAX(updated_at), '') AS max_u")
                    ->first(),
                'withdrawals' => DB::table('withdrawals')
                    ->where('user_id', $user->id)
                    ->selectRaw("COUNT(*) AS c, COALESCE(MAX(id), 0) AS max_id, COALESCE(SUM(amount_vnd), 0) AS sum_amt, COALESCE(SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END), 0) AS pend_c, COALESCE(MAX(updated_at), '') AS max_u")
                    ->first(),
                'shopping_favorites' => DB::table('shopping_favorites')
                    ->where('user_id', $user->id)
                    ->selectRaw("COUNT(*) AS c, COALESCE(MAX(id), 0) AS max_id, COALESCE(MAX(updated_at), '') AS max_u")
                    ->first(),
            ];
        }

        return hash('sha256', json_encode([$this->security->identity($source), $this->security->identity($target), $preview, $versions], JSON_THROW_ON_ERROR));
    }
}
