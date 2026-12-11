@props(['title' => 'Chưa có dữ liệu', 'description' => null, 'icon' => 'box'])

<div {{ $attributes->class('account-empty') }}>
    <x-ui-icon :name="$icon" class="empty-icon" />
    <div class="empty-copy">
        <h3>{{ $title }}</h3>
        @if ($description)
            <p>{{ $description }}</p>
        @endif
        @if (isset($actions) && ! $actions->isEmpty())
            <div class="inline-actions">{{ $actions }}</div>
        @endif
    </div>
</div>
