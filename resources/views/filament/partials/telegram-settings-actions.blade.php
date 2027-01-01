<div class="shopee-admin-settings__telegram-groups">
    <div class="shopee-admin-settings__telegram-group">
        <div class="shopee-admin-settings__telegram-group-title">{{ $layout['title'] }}</div>
        <div class="shopee-admin-settings__tools">
            @foreach ($layout['actions'] as $action)
                @php($target = "mountAction('confirmSettings', { operation: '{$action['operation']}' })")
                <x-filament::button
                    type="button"
                    :color="$action['color']"
                    :size="$layout['size']"
                    :icon="$action['icon']"
                    :outlined="$action['outlined'] ?? false"
                    :title="$action['tooltip'] ?? null"
                    :data-admin-loading-control-width="$action['width']"
                    :data-admin-loading-control-keyline="$action['keyline'] ? 'true' : 'false'"
                    wire:click="{{ $target }}"
                    wire:loading.attr="disabled"
                    wire:target="{{ $target }}"
                >
                    {{ $action['label'] }}
                </x-filament::button>
            @endforeach
        </div>
    </div>
</div>
