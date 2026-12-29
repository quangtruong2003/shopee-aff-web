@props([
    'title' => 'Chưa có dữ liệu',
    'description' => null,
    'icon' => 'box',
    'illustration' => false,
    'actionLabel' => null,
    'actionHref' => null,
    'actionAjax' => false,
])

<div {{ $attributes->class(['account-empty', 'account-empty--illustrated' => $illustration]) }}>
    @if ($illustration)
        <img src="{{ \App\Support\PublicAsset::url('brand/empty-state.webp') }}"
            srcset="{{ \App\Support\PublicAsset::url('brand/empty-state-sm.webp') }} 160w, {{ \App\Support\PublicAsset::url('brand/empty-state.webp') }} 320w"
            sizes="112px" width="320" height="320" alt="" loading="lazy" decoding="async" class="empty-illustration">
    @else
        <x-ui-icon :name="$icon" class="empty-icon" />
    @endif
    <div class="empty-copy">
        <h3>{{ $title }}</h3>
        @if ($description)
            <p>{{ $description }}</p>
        @endif
        @if (isset($actions) && ! $actions->isEmpty())
            <div class="inline-actions">{{ $actions }}</div>
        @elseif ($actionLabel && $actionHref)
            <div class="inline-actions">
                <a href="{{ $actionHref }}" @if ($actionAjax) data-ajax-link @endif class="btn btn-secondary">{{ $actionLabel }}</a>
            </div>
        @endif
    </div>
</div>
