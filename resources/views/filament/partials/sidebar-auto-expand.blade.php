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

        const openAllGroups = () => {
            const store = window.Alpine?.store('sidebar');
            if (! store) {
                return;
            }

            mainGroups().forEach((group) => {
                if (store.groupIsCollapsed(group.dataset.groupLabel)) {
                    store.toggleCollapsedGroup(group.dataset.groupLabel);
                }
            });
        };

        const syncSidebarHierarchy = () => {
            preserveDarkMode();
            openAllGroups();
        };

        window.__shopeeSyncSidebarHierarchy = syncSidebarHierarchy;

        document.addEventListener('alpine:initialized', syncSidebarHierarchy, { once: true });
        document.addEventListener('livewire:navigating', preserveDarkMode);
        document.addEventListener('livewire:navigated', syncSidebarHierarchy);
        syncSidebarHierarchy();
    })();
</script>
