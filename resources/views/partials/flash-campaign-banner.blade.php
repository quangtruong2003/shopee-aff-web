@php
    $flashSettings = $appSetting ?? \App\Models\AppSetting::current();
    $liveCampaigns = $flashSettings->isFlashDealsEnabled()
        ? ($flashCampaigns ?? app(\App\Services\PromoFlashService::class)->activeFlashCampaigns())
        : collect();
    /** @var \App\Models\FlashCampaign|null $flashCampaign */
    $flashCampaign = $liveCampaigns->first(static fn (\App\Models\FlashCampaign $item): bool => $item->hasCapacity())
        ?? $liveCampaigns->first();
@endphp

@if($flashCampaign !== null && $flashCampaign->ends_at !== null)
    @php
        $rawCtaUrl = trim((string) ($flashCampaign->cta_url ?? ''));
        $isSafeCta = $rawCtaUrl !== '' && (
            (str_starts_with($rawCtaUrl, '/') && ! str_starts_with($rawCtaUrl, '//'))
            || (str_starts_with(strtolower($rawCtaUrl), 'https://') && filter_var($rawCtaUrl, FILTER_VALIDATE_URL) !== false)
        );
        $ctaHref = $isSafeCta ? $rawCtaUrl : route('deals.index');
        $isExternalCta = str_starts_with(strtolower($ctaHref), 'https://');

        $progressPercent = null;
        $progressLabel = null;
        if ($flashCampaign->max_claims !== null && (int) $flashCampaign->max_claims > 0) {
            $remainingSlots = $flashCampaign->remainingSlots() ?? 0;
            $progressPercent = min(100, (int) floor(((int) $flashCampaign->claimed_count * 100) / (int) $flashCampaign->max_claims));
            $progressLabel = 'Còn ' . number_format($remainingSlots, 0, ',', '.') . '/' . number_format((int) $flashCampaign->max_claims, 0, ',', '.') . ' suất';
        } elseif ($flashCampaign->budget_cap_vnd !== null && (int) $flashCampaign->budget_cap_vnd > 0) {
            $remainingBudget = $flashCampaign->remainingBudgetVnd() ?? 0;
            $progressPercent = min(100, (int) floor(((int) $flashCampaign->budget_spent_vnd * 100) / (int) $flashCampaign->budget_cap_vnd));
            $progressLabel = 'Quỹ thưởng còn ' . number_format($remainingBudget, 0, ',', '.') . 'đ';
        }
    @endphp
    <aside class="growth-flash-banner" role="region" aria-label="Chiến dịch tăng hoàn tiền Flash">
        <div class="growth-flash-main">
            <div class="growth-flash-badges">
                <span class="growth-flash-pill num-tabular">
                    <x-ui-icon name="zap" />
                    +{{ (int) $flashCampaign->boost_percent }}% thưởng Flash
                </span>
                @if($flashCampaign->badge_text)
                    <span class="growth-flash-tag">{{ $flashCampaign->badge_text }}</span>
                @endif
                <span class="growth-flash-timer num-tabular" aria-live="off">
                    <x-ui-icon name="clock" />
                    <time datetime="{{ $flashCampaign->ends_at->toIso8601String() }}" data-countdown-end="{{ $flashCampaign->ends_at->toIso8601String() }}">
                        --:--:--
                    </time>
                </span>
            </div>
            <h2 class="growth-flash-title">{{ $flashCampaign->title }}</h2>
            @if($flashCampaign->subtitle)
                <p class="field-hint">{{ $flashCampaign->subtitle }}</p>
            @endif
            @if($progressPercent !== null && $progressLabel !== null)
                <div class="growth-flash-progress">
                    <progress class="sp-progress" max="100" value="{{ $progressPercent }}" aria-label="{{ $progressLabel }}"></progress>
                    <span class="field-hint num-tabular">{{ $progressLabel }}</span>
                </div>
            @endif
        </div>
        <div class="growth-flash-cta">
            <a class="btn btn-primary btn-sm" href="{{ $ctaHref }}" @if($isExternalCta) target="_blank" rel="noopener noreferrer" @endif>
                Săn ưu đãi ngay <x-ui-icon name="arrow" />
            </a>
        </div>
    </aside>
@endif
