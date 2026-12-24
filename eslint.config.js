import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import { defineConfig, globalIgnores } from 'eslint/config';

// Design-system ratchet (DESIGN.md): colour comes from the semantic palettes, never from a raw Tailwind one or a hex.
// Print output (receipts, labels) may opt out with `// eslint-disable-next-line no-restricted-syntax -- print: <why>`.
const RAW_PALETTE = '-(?:gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose)-(?:50|[1-9]00|950)\\b';
const HEX = '^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$|\\[#[0-9a-fA-F]{3,8}\\]';
const rawPaletteMessage = 'Raw Tailwind palette colour: use primary, accent, success, warning, danger or slate (see DESIGN.md).';
const noRawColour = [
    { selector: `Literal[value=/${RAW_PALETTE}/]`, message: rawPaletteMessage },
    { selector: `TemplateElement[value.raw=/${RAW_PALETTE}/]`, message: rawPaletteMessage },
    { selector: `Literal[value=/${HEX}/]`, message: 'Hex colour: colour values live in resources/css/design-tokens.css (see DESIGN.md).' },
];

export default defineConfig([
    globalIgnores(['public/build/**', 'vendor/**', 'node_modules/**', 'storage/**']),
    {
        files: ['resources/js/**/*.{js,jsx}'],
        extends: [js.configs.recommended],
        languageOptions: {
            globals: { ...globals.browser, route: 'readonly' },
            parserOptions: { ecmaFeatures: { jsx: true } },
        },
        plugins: { 'react-hooks': reactHooks },
        rules: {
            // Capitalised names (JSX components) count as used: no react plugin to track JSX usage.
            'no-unused-vars': ['error', { varsIgnorePattern: '^[A-Z]' }],
            'react-hooks/rules-of-hooks': 'error',
            'react-hooks/exhaustive-deps': 'warn',
            'no-restricted-syntax': ['error', ...noRawColour],
            // DESIGN.md → Feedback: useConfirm and toasts, never a browser box.
            'no-alert': 'error',
        },
    },
    {
        files: ['**/*.test.{js,jsx}'],
        languageOptions: { globals: { ...globals.vitest } },
        // Tests assert on classes and snippets; the colour rule is for shipped UI.
        rules: { 'no-restricted-syntax': 'off' },
    },
]);
