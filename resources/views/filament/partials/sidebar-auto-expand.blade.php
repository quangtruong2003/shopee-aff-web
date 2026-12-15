@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<script @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    (() => {
        const storageKey = 'filament:sidebar:collapsed_groups';

        const syncSidebarHierarchy = () => {
            const nav = document.querySelector('.fi-main-sidebar .fi-sidebar-nav');
            if (! nav) {
                return;
            }

            let collapsed = [];
            try {
                const raw = JSON.parse(localStorage.getItem(storageKey) || '[]');
                collapsed = Array.isArray(raw) ? raw : [];
            } catch {
                collapsed = [];
            }

            let changed = false;

            nav.querySelectorAll('.fi-sidebar-group').forEach((group) => {
                const label = group.dataset.groupLabel;
                const hasQueue = Boolean(group.querySelector('.fi-sidebar-item-badge-ctn'));
                group.toggleAttribute('data-has-queue', hasQueue);

                if (group.classList.contains('fi-active') && label) {
                    if (collapsed.includes(label)) {
                        collapsed = collapsed.filter((item) => item !== label);
                        changed = true;
                    }
                    group.classList.remove('fi-collapsed');
                    const itemsList = group.querySelector('.fi-sidebar-group-items');
                    if (itemsList) {
                        itemsList.style.removeProperty('display');
                    }
                    const store = window.Alpine?.store?.('sidebar');
                    if (store && store.groupIsCollapsed(label)) {
                        store.toggleCollapsedGroup(label);
                    }
                }
            });

            if (changed) {
                try {
                    localStorage.setItem(storageKey, JSON.stringify(collapsed));
                } catch {
                    // Ignore storage write errors in restricted browsing contexts.
                }
            }
        };

        syncSidebarHierarchy();
        document.addEventListener('alpine:initialized', syncSidebarHierarchy, { once: true });
        document.addEventListener('livewire:navigated', syncSidebarHierarchy);
    })();
</script>
