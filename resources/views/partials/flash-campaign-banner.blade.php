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
        $endsLabel = $flashCampaign->ends_at->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m');
    @endphp
    <aside class="growth-flash-banner" role="region" aria-label="Chương trình ưu đãi hoàn tiền">
        <div class="growth-flash-main">
            <span class="growth-flash-pill num-tabular">
                <x-ui-icon name="spark" /> +{{ (int) $flashCampaign->boost_percent }}% thưởng thêm
            </span>
            <p class="growth-flash-title">{{ $flashCampaign->title }}</p>
            <span class="growth-flash-meta num-tabular">Áp dụng đến {{ $endsLabel }}</span>
        </div>
        @if($isSafeCta && $ctaHref !== route('deals.index'))
            <a class="text-link growth-flash-link" href="{{ $ctaHref }}" @if($isExternalCta) target="_blank" rel="noopener noreferrer" @endif>
                Xem chi tiết <x-ui-icon name="arrow" />
            </a>
        @endif
    </aside>
@endif
