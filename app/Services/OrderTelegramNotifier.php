<?php

namespace App\Services;

use App\Jobs\SendTelegramMessageJob;
use App\Models\AppSetting;
use App\Models\CashbackOrder;
use App\Models\CashbackOrderEvent;
use App\Models\ImportBatch;
use App\Models\User;

class OrderTelegramNotifier
{
    /**
     * @var list<string>
     */
    private const EVENT_TYPES = [
        CashbackOrderEvent::TYPE_SYNCED,
        CashbackOrderEvent::TYPE_STATUS_CHANGED,
        CashbackOrderEvent::TYPE_COMMISSION_CHANGED,
        CashbackOrderEvent::TYPE_CLAWBACK,
        CashbackOrderEvent::TYPE_CANCELLED,
        CashbackOrderEvent::TYPE_UNLOCKED,
    ];

    /**
     * Sends one aggregated Telegram update per order for events recorded in a single import batch.
     */
    public function notifyBatch(ImportBatch $batch): void
    {
        $notifyUnlock = AppSetting::current()->shouldTelegramNotifyUserUnlock();

        $events = CashbackOrderEvent::query()
            ->where('import_batch_id', $batch->id)
            ->whereIn('event_type', self::EVENT_TYPES)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get();

        if ($events->isEmpty()) {
            return;
        }

        $orders = CashbackOrder::query()
            ->whereIn('id', $events->pluck('cashback_order_id')->unique()->values())
            ->get()
            ->keyBy('id');

        $users = User::query()
            ->whereIn('id', $orders->pluck('user_id')->filter()->unique()->values())
            ->whereNotNull('telegram_id')
            ->get()
            ->keyBy('id');

        $groups = [];
        foreach ($events as $event) {
            $order = $orders->get($event->cashback_order_id);
            if (! $order instanceof CashbackOrder || $order->user_id === null) {
                continue;
            }

            $user = $users->get($order->user_id);
            if (! $user instanceof User) {
                continue;
            }

            if ($event->event_type === CashbackOrderEvent::TYPE_UNLOCKED && ! $notifyUnlock) {
                continue;
            }

            if (! $this->shouldNotify($event)) {
                continue;
            }

            $groupKey = $order->user_id.'|'.$order->order_id;
            $groups[$groupKey] ??= [
                'user' => $user,
                'order_id' => (string) $order->order_id,
                'items' => [],
            ];
            $itemKey = (string) $order->id;
            $groups[$groupKey]['items'][$itemKey]['order'] ??= $order;
            $groups[$groupKey]['items'][$itemKey]['events'][] = [
                'type' => (string) $event->event_type,
                'summary' => $event->toBuyerSummary(),
            ];
        }

        foreach ($groups as $group) {
            $message = $this->buildMessage($group);
            if ($message !== null) {
                SendTelegramMessageJob::dispatch($group['user']->telegram_id, $message);
            }
        }
    }

    private function shouldNotify(CashbackOrderEvent $event): bool
    {
        if ($event->event_type === CashbackOrderEvent::TYPE_UNLOCKED && (int) $event->unlocked_amount_vnd <= 0) {
            return false;
        }

        return $event->event_type !== CashbackOrderEvent::TYPE_COMMISSION_CHANGED
            || (int) $event->cashback_delta_vnd !== 0;
    }

    /**
     * @param  array{user: User, order_id: string, items: array<string, array{order: CashbackOrder, events: list<array{type: string, summary: array<string, mixed>}>}>}  $group
     */
    private function buildMessage(array $group): ?string
    {
        $orderId = $group['order_id'];
        $orderIdEsc = $this->esc($orderId);
        $isNew = false;
        $itemBlocks = [];

        foreach ($group['items'] as $itemGroup) {
            $order = $itemGroup['order'];
            $eventLines = [];
            foreach ($itemGroup['events'] as $eventData) {
                if ($eventData['type'] === CashbackOrderEvent::TYPE_SYNCED
                    || ($eventData['type'] === CashbackOrderEvent::TYPE_CANCELLED
                        && ($eventData['summary']['from_payout_status'] ?? null) === null)) {
                    $isNew = true;
                }
                $line = $this->eventLine($eventData['type'], $eventData['summary'], $order);
                if ($line !== null) {
                    $eventLines[] = '  '.$line;
                }
            }

            if ($eventLines === []) {
                continue;
            }

            $itemBlocks[] = '';
            $itemBlocks[] = '• <b>'.$this->esc($this->itemLabel($order)).'</b>';
            array_push($itemBlocks, ...$eventLines);
        }

        if ($itemBlocks === []) {
            return null;
        }

        $header = $isNew
            ? "🛍 <b>Đơn Shopee mới đã được ghi nhận!</b>\n\n• Mã đơn: <code>{$orderIdEsc}</code>"
            : "📦 <b>Cập nhật đơn hàng</b> <code>{$orderIdEsc}</code>";

        $lines = [$header, ...$itemBlocks, '', "Gõ <code>/don {$orderIdEsc}</code> để xem chi tiết đơn hàng."];

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function eventLine(string $eventType, array $summary, CashbackOrder $order): ?string
    {
        $delta = (int) ($summary['cashback_delta_vnd'] ?? 0);
        $amount = (int) ($summary['cashback_amount_vnd'] ?? 0);

        return match ($eventType) {
            CashbackOrderEvent::TYPE_SYNCED => ($order->payout_status === CashbackOrder::PAYOUT_READY && $order->commission_certainty !== CashbackOrder::CERTAINTY_CONFIRMED)
                ? 'Đã ghi nhận · Đang chờ xác nhận hoa hồng'
                : 'Đã ghi nhận · Hoàn tiền dự kiến: <b>+'.$this->fmt($amount).'</b>',
            CashbackOrderEvent::TYPE_STATUS_CHANGED => $this->statusChangeLine($summary, $delta, $amount),
            CashbackOrderEvent::TYPE_COMMISSION_CHANGED => $delta !== 0
                ? 'Điều chỉnh hoàn tiền: '.$this->signedVnd($delta).' (hiện tại '.$this->fmt($amount).')'
                : null,
            CashbackOrderEvent::TYPE_CANCELLED => $this->cancelledLine($summary, $order, $delta, $amount),
            CashbackOrderEvent::TYPE_CLAWBACK => $this->clawbackLine($summary, $delta, $amount),
            CashbackOrderEvent::TYPE_UNLOCKED => 'Đã cộng vào ví Khả dụng: <b>+'.$this->fmt((int) ($summary['unlocked_amount_vnd'] ?? 0)).'</b>',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function statusChangeLine(array $summary, int $delta, int $amount): string
    {
        $parts = $this->transitionParts($summary);
        if ($delta !== 0) {
            $parts[] = 'Hoàn tiền: '.$this->signedVnd($delta).' (hiện tại '.$this->fmt($amount).')';
        }

        return $parts !== [] ? implode(' · ', $parts) : 'Cập nhật trạng thái đơn hàng';
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function cancelledLine(array $summary, CashbackOrder $order, int $delta, int $amount): string
    {
        $line = 'Đơn hàng bị hủy / không hợp lệ';
        $reason = trim((string) ($order->invalid_reason ?? ''));
        if ($reason !== '') {
            $line .= ': '.$this->esc(mb_substr($reason, 0, 160));
        }

        $parts = $this->transitionParts($summary);
        if ($delta !== 0) {
            $parts[] = 'Hoàn tiền: '.$this->signedVnd($delta).' (hiện tại '.$this->fmt($amount).')';
        }
        if ($parts !== []) {
            $line .= ' · '.implode(' · ', $parts);
        }

        return $line;
    }

    /**
     * @param  array<string, mixed>  $summary
     */
    private function clawbackLine(array $summary, int $delta, int $amount): string
    {
        $parts = ['Thu hồi sau đối soát'];
        array_push($parts, ...$this->transitionParts($summary));
        $parts[] = 'Hoàn tiền: '.$this->signedVnd($delta).' (hiện tại '.$this->fmt($amount).')';

        return implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<string>
     */
    private function transitionParts(array $summary): array
    {
        $parts = [];

        $shopee = $this->transition(
            (string) ($summary['from_shopee_status_label'] ?? ''),
            (string) ($summary['to_shopee_status_label'] ?? ''),
        );
        if ($shopee !== null) {
            $parts[] = 'Sàn: '.$shopee;
        }

        $toShopeeLabel = (string) ($summary['to_shopee_status_label'] ?? '');
        $toItemLabel = (string) ($summary['to_item_status_label'] ?? '');
        if ($toItemLabel !== '' && $toItemLabel !== $toShopeeLabel) {
            $item = $this->transition(
                (string) ($summary['from_item_status_label'] ?? ''),
                $toItemLabel,
            );
            if ($item !== null) {
                $parts[] = 'Sản phẩm: '.$item;
            }
        }

        $payout = $this->transition(
            (string) ($summary['from_payout_status_label'] ?? ''),
            (string) ($summary['to_payout_status_label'] ?? ''),
        );
        if ($payout !== null) {
            $parts[] = 'Trạng thái hoàn tiền: '.$payout;
        }

        return $parts;
    }

    private function transition(string $from, string $to): ?string
    {
        if ($to === '') {
            return null;
        }
        if ($from !== '' && $from !== $to) {
            return $this->esc($from).' → '.$this->esc($to);
        }

        return $this->esc($to);
    }

    private function itemLabel(CashbackOrder $order): string
    {
        $name = trim((string) ($order->item_name ?? ''));
        if ($name === '') {
            $name = $order->item_id ? 'Sản phẩm #'.$order->item_id : 'Sản phẩm';
        }
        if (mb_strlen($name) > 80) {
            $name = mb_substr($name, 0, 77).'...';
        }

        return $name;
    }

    private function signedVnd(int $amount): string
    {
        return ($amount > 0 ? '+' : '−').$this->fmt(abs($amount));
    }

    private function fmt(int $amount): string
    {
        return number_format($amount, 0, ',', '.').'đ';
    }

    private function esc(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
