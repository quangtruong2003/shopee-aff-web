<div class="admin-error-banner" role="alert">
    <div class="admin-error-banner__body">
        <strong>{{ $loadError ? $loadErrorTitle : 'Khoảng thời gian chưa hợp lệ' }}</strong>
        <span>{{ $errorMessage }}</span>
    </div>
    <button
        type="button"
        class="admin-error-banner__retry admin-btn-inline"
        wire:click="{{ $loadError ? '$refresh' : 'resetRange' }}"
        wire:loading.attr="disabled"
        wire:target="{{ $loadError ? '$refresh' : $rangeTargets }}"
    >
        <span class="admin-btn-inline__spinner" wire:loading.inline-flex wire:target="{{ $loadError ? '$refresh' : 'resetRange' }}" aria-hidden="true"></span>
        <span class="admin-btn-inline__label">{{ $loadError ? 'Thử lại' : $resetLabel }}</span>
    </button>
</div>
