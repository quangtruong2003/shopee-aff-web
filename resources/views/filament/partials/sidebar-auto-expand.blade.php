@php
    $cspNonce = \Illuminate\Support\Facades\Vite::cspNonce();
@endphp
<script data-navigate-once @if (filled($cspNonce)) nonce="{{ $cspNonce }}" @endif>
    (() => {
        const syncTheme = () => {
            try {
                const runtime = window.__ADMIN_PREFS_RUNTIME;
                const prefs = runtime?.getSaved ? runtime.getSaved() : null;
                const fallback = localStorage.getItem('filament:theme:mode') ?? window.theme ?? 'system';
                const mode = prefs?.mode ?? fallback;
                const prefersDark = window.matchMedia?.('(prefers-color-scheme: dark)').matches;
                const dark = mode === 'dark' || (mode === 'system' && prefersDark);
                document.documentElement.classList.toggle('dark', dark);
                document.documentElement.dataset.theme = dark ? 'dark' : 'light';
            } catch {
                // Ignore storage read errors in restricted browsing contexts.
            }
        };

        // Group memory and expand-all behavior are now coordinated by admin-preferences.js.
        window.__shopeeSyncSidebarHierarchy = () => {
            syncTheme();
        };

        document.addEventListener('livewire:navigating', syncTheme);
        document.addEventListener('livewire:navigated', syncTheme);
        syncTheme();
    })();
</script>
