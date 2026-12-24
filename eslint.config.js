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

// Muted text is `text-slate-500 dark:text-slate-400`: slate-400 on white is 2.6:1. Only text is checked (text
// elements, and any element with literal text), so icons stay; a disabled control (`cursor-not-allowed`) too.
const LIGHT_MUTED = '/^(?!.*cursor-not-allowed)(?:.*\\s)?text-slate-400(?![\\w-])/';
const TEXT_ELEMENT =
    ':matches(JSXOpeningElement[name.name=/^(p|h[1-6]|li|label|th|td|dt|dd)$/], JSXElement:has(> JSXText[value=/\\S/]) > JSXOpeningElement)';
// slate-500 alone is 3.1:1 to 4.2:1 on the dark surfaces, so it needs a dark colour beside it.
const NO_DARK_HALF = '/^(?!.*dark:text-)(?:.*\\s)?text-slate-500(?![\\w-])/';
const onText = (value, message) =>
    [`Literal[value=${value}]`, `TemplateElement[value.raw=${value}]`].map((text) => ({
        selector: `${TEXT_ELEMENT} > JSXAttribute[name.name="className"] ${text}`,
        message: `${message}: use text-slate-500 dark:text-slate-400 (see DESIGN.md).`,
    }));
const noLightMutedText = onText(LIGHT_MUTED, 'Light-mode text-slate-400 is under 4.5:1');
const noDarklessMutedText = onText(NO_DARK_HALF, 'text-slate-500 is under 4.5:1 in dark mode');
// Print output and the pages with no dark styles.
const LIGHT_ONLY = [
    'resources/js/Components/{Barcode,Receipt}/**',
    'resources/js/Components/Dine/GuestPayPanel.jsx',
    'resources/js/Layouts/PublicLayout.jsx',
    'resources/js/Pages/{Welcome,Contributing}.jsx',
    'resources/js/Pages/Public/**',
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
            'no-restricted-syntax': ['error', ...noRawColour, ...noLightMutedText, ...noDarklessMutedText],
            // DESIGN.md → Feedback: useConfirm and toasts, never a browser box.
            'no-alert': 'error',
        },
    },
    {
        files: LIGHT_ONLY,
        rules: { 'no-restricted-syntax': ['error', ...noRawColour, ...noLightMutedText] },
    },
    {
        files: ['**/*.test.{js,jsx}'],
        languageOptions: { globals: { ...globals.vitest } },
        // Tests assert on classes and snippets; the colour rule is for shipped UI.
        rules: { 'no-restricted-syntax': 'off' },
    },
]);
