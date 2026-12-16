@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<script data-navigate-once @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    (() => {
        const storageKey = 'filament:sidebar:collapsed_groups';

        const preserveDarkMode = () => {
            try {
                const mode = localStorage.getItem('filament:theme:mode') ?? window.theme ?? 'system';
                const prefersDark = window.matchMedia?.('(prefers-color-scheme: dark)').matches;
                if (mode === 'dark' || (mode === 'system' && prefersDark)) {
                    document.documentElement.classList.add('dark');
                }
            } catch {
                // Ignore storage read errors in restricted browsing contexts.
            }
        };

        const syncSidebarHierarchy = () => {
            preserveDarkMode();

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
                    if (store && typeof store.groupIsCollapsed === 'function' && store.groupIsCollapsed(label)) {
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

        const scheduleSync = () => {
            syncSidebarHierarchy();
            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(syncSidebarHierarchy);
            }
        };

        window.__shopeeSyncSidebarHierarchy = scheduleSync;

        if (! window.__shopeeSidebarHierarchyBound) {
            window.__shopeeSidebarHierarchyBound = true;
            document.addEventListener('alpine:initialized', () => window.__shopeeSyncSidebarHierarchy?.(), { once: true });
            document.addEventListener('livewire:navigating', preserveDarkMode);
            document.addEventListener('livewire:navigated', () => window.__shopeeSyncSidebarHierarchy?.());
        }

        scheduleSync();
    })();
</script>
