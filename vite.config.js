import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/filament/admin/theme.css',
                'resources/js/app.js',
                'resources/js/admin-passkeys.js',
                'resources/js/lg-console.js',
                'resources/js/telegram-mini-app.tsx',
                'resources/css/telegram-mini-app.css',
            ],
            refresh: true,
            fonts: [
                bunny('Be Vietnam Pro', {
                    weights: [400, 500, 600, 700],
                    subsets: ['vietnamese', 'latin'],
                    preload: [{ weight: 400 }, { weight: 700 }],
                    optimizedFallbacks: false,
                }),
            ],
        }),
        tailwindcss(),
    ],
    build: {
        rolldownOptions: {
            onwarn(warning, warn) {
                if (warning.code === 'MODULE_LEVEL_DIRECTIVE' && warning.message.includes('"use client"')
                    && /node_modules[\\/](?:@radix-ui|lucide-react)[\\/]/.test(warning.id || warning.message)) {
                    return;
                }
                warn(warning);
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
