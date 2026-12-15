@props([
    'title' => 'Chưa có dữ liệu',
    'description' => null,
    'icon' => 'box',
    'actionLabel' => null,
    'actionHref' => null,
    'actionAjax' => false,
])

<div {{ $attributes->class('account-empty') }}>
    <x-ui-icon :name="$icon" class="empty-icon" />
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
