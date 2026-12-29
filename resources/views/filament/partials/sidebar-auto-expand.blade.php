@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<script data-navigate-once @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    (() => {
        const mainGroups = () => document.querySelectorAll('.fi-main-sidebar .fi-sidebar-group.fi-collapsible[data-group-label]:not([data-group-label=""])');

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

        const collapseOthers = (current) => {
            const store = window.Alpine?.store('sidebar');
            if (! store) {
                return;
            }

            mainGroups().forEach((group) => {
                if (group !== current) {
                    store.collapseGroup(group.dataset.groupLabel);
                }
            });
        };

        const syncSidebarHierarchy = () => {
            preserveDarkMode();
            const active = document.querySelector('.fi-main-sidebar .fi-sidebar-group.fi-active[data-group-label]:not([data-group-label=""])');
            collapseOthers(active);

            const store = window.Alpine?.store('sidebar');
            if (active && store?.groupIsCollapsed(active.dataset.groupLabel)) {
                store.toggleCollapsedGroup(active.dataset.groupLabel);
            }
        };

        window.__shopeeSyncSidebarHierarchy = syncSidebarHierarchy;

        document.addEventListener('click', (event) => {
            const button = event.target.closest('.fi-main-sidebar .fi-collapsible > .fi-sidebar-group-btn');
            if (button) {
                collapseOthers(button.parentElement);
            }
        }, true);

        document.addEventListener('alpine:initialized', syncSidebarHierarchy, { once: true });
        document.addEventListener('livewire:navigating', preserveDarkMode);
        document.addEventListener('livewire:navigated', syncSidebarHierarchy);
        syncSidebarHierarchy();
    })();
</script>
