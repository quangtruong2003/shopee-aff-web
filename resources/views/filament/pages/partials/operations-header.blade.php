<div class="admin-page-head admin-ov-head">
    <div class="admin-page-head__main">
        <h1 class="admin-page-title">{{ $this->getTitle() }}</h1>
        <div class="admin-page-meta admin-ov-meta">
            <span id="admin-overview-last-snapshot"><span x-text="transportFailed ? 'Không cập nhật được · Lần gần nhất' : 'Cập nhật lúc'"></span> {{ $updatedAt }} · {{ $updatedDate }}</span>
            <button type="button" class="admin-ico-btn admin-refresh-btn" x-on:click="submitQuery('$refresh')" x-bind:aria-disabled="checking ? 'true' : null" aria-label="Cập nhật dữ liệu" title="Cập nhật dữ liệu">
                <x-filament::icon icon="heroicon-o-arrow-path" class="admin-refresh-icon" />
            </button>
        </div>
    </div>
</div>
