import js from '@eslint/js'
import globals from 'globals'
import tseslint from 'typescript-eslint'

export default tseslint.config(
    { ignores: ['node_modules/**', 'product-data-hub/vendor/**', 'public/**', 'vendor/**'] },
    {
        files: ['resources/js/**/*.js', 'product-data-hub/extension/*.js', 'product-data-hub/public/copy-key.js'],
        languageOptions: { globals: { ...globals.browser, chrome: 'readonly', importScripts: 'readonly' } },
        rules: { ...js.configs.recommended.rules },
    },
    {
        files: ['product-data-hub/extension/background.js'],
        languageOptions: { globals: { productIdentity: 'readonly' } },
    },
    {
        files: ['product-data-hub/extension/content.js'],
        languageOptions: { globals: { readProduct: 'readonly' } },
    },
    {
        files: ['product-data-hub/extension/product.js'],
        rules: { 'no-unused-vars': ['error', { varsIgnorePattern: '^readProduct$' }] },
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
