@php
    /** @var \App\Models\CashbackOrder $record */
    /** @var \Illuminate\Support\Collection<int, \App\Models\CashbackOrder> $items */
    /** @var int|null $currentId */
    $money = static fn (mixed $value): string => \App\Filament\Support\AdminTable::money($value);
    $count = $items->count();
    $current = $items->firstWhere('id', $currentId) ?? $record;
    $memberName = $record->user?->name ?? 'Khách vãng lai';
    $memberLabel = $record->user ? "{$memberName} (u{$record->user_id})" : ($record->user_id ? "Thành viên #{$record->user_id}" : 'Chưa xác định thành viên');
    $cashbackTotal = (int) $items->sum('cashback_amount_vnd');
    $unlockedTotal = (int) $items->sum('unlocked_amount_vnd');
    $remainingTotal = (int) $items->sum(fn ($item): int => in_array($item->payout_status, ['pending', 'ready', 'unlocked'], true) && (int) $item->cashback_amount_vnd > (int) $item->unlocked_amount_vnd
        ? (int) $item->cashback_amount_vnd - (int) $item->unlocked_amount_vnd
        : 0);
    $netTotal = (int) $items->sum('net_commission_vnd');
    $statuses = $items->groupBy(fn ($item): string => $item->buyerPayoutLabel())->map->count();
    $reviewCount = $items->filter(fn ($item): bool => (bool) $item->attribution_review && $item->user_id === null)->count();
    $clawbackCount = $items->filter(fn ($item): bool => (bool) $item->has_clawback)->count();
@endphp

<div class="cashback-order-summary" aria-label="Tóm tắt nhóm đơn theo chủ sở hữu và mã đơn">
    <div class="cashback-order-summary__identity">
        <p class="cashback-order-summary__eyebrow">Nhóm đơn theo chủ sở hữu + mã đơn</p>
        <h3>{{ $record->order_id ?? '#'.$record->id }} <span aria-hidden="true">·</span> {{ $memberLabel }}</h3>
        <p class="cashback-order-summary__count">
            <strong>{{ number_format($count, 0, ',', '.') }} sản phẩm</strong>
            <span>· Dòng đang xem: {{ trim((string) $current->item_name) ?: 'Sản phẩm #'.$current->item_id }} (SP #{{ $current->item_id ?: $current->id }})</span>
        </p>
        @if ($reviewCount > 0 || $clawbackCount > 0)
            <p class="cashback-order-summary__alerts">
                @if ($reviewCount > 0)
                    <span class="cashback-order-summary__alert cashback-order-summary__alert--warning">{{ $reviewCount }} sản phẩm cần xác minh người nhận</span>
                @endif
                @if ($clawbackCount > 0)
                    <span class="cashback-order-summary__alert cashback-order-summary__alert--danger">{{ $clawbackCount }} sản phẩm có truy thu</span>
                @endif
            </p>
        @endif
    </div>

    <dl class="cashback-order-summary__metrics">
        <div>
            <dt>Hoa hồng ròng cả nhóm</dt>
            <dd>{{ $money($netTotal) }}</dd>
        </div>
        <div>
            <dt>Tổng tiền hoàn cả nhóm</dt>
            <dd>{{ $money($cashbackTotal) }}</dd>
        </div>
        <div>
            <dt>Đã cộng ví</dt>
            <dd>{{ $money($unlockedTotal) }}</dd>
        </div>
        <div>
            <dt>Còn chờ cộng</dt>
            <dd>{{ $money($remainingTotal) }}</dd>
        </div>
    </dl>

    <ul class="cashback-order-summary__statuses" aria-label="Trạng thái hoàn tiền từng sản phẩm trong nhóm">
        @foreach ($statuses as $label => $statusCount)
            <li><span>{{ $label }}</span><strong>{{ $statusCount }} sản phẩm</strong></li>
        @endforeach
    </ul>
</div>
