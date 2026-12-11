import js from '@eslint/js'
import globals from 'globals'
import tseslint from 'typescript-eslint'

export default tseslint.config(
    { ignores: ['node_modules/**', 'public/**', 'vendor/**'] },
    {
        files: ['resources/js/**/*.js'],
        languageOptions: { globals: { ...globals.browser } },
        rules: { ...js.configs.recommended.rules },
    },
    {
        files: ['vite.config.js', 'playwright.config.mjs', 'tests/browser/*.mjs'],
        languageOptions: { globals: { ...globals.node, window: 'readonly', document: 'readonly', innerWidth: 'readonly' } },
        rules: { ...js.configs.recommended.rules },
    },
    {
        files: ['resources/js/**/*.{ts,tsx}'],
        extends: [tseslint.configs.recommended],
        languageOptions: { globals: globals.browser },
    },
)
