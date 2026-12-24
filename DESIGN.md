# DESIGN.md

The frontend design rules for developers and AI agents. Read this before you build or change a screen.
It covers every screen surface: the cashier POS, the admin dashboard, the kitchen display and the guest
pages (dine-in menu, order status, ready screen). Thermal receipts and print labels are out: print has
its own rules.

The look stays as it is today (indigo primary, slate neutral, Inter, light and dark mode), the same for
every tenant. These rules stop it drifting; they are not a redesign.

Where the rules live: this file for the rules, `resources/css/design-tokens.css` for colour values,
`npm run lint` for the colour ratchet. How code is written: [`CODING_STANDARDS.md`](CODING_STANDARDS.md).

## Colour

Pick a colour by its role, never by eye.

| Role | Palette | Use it for |
|---|---|---|
| Neutral | `slate` | Text, borders, surfaces, icons, disabled states. The only neutral: never `gray`, `zinc`, `neutral` or `stone` |
| Primary | `primary` (indigo) | Main actions and focus rings |
| Success | `success` | Done, paid, in stock, positive status |
| Warning | `warning` | Attention, low stock, pending |
| Danger | `danger` | Errors, destructive actions, overdue, out of stock |
| Accent | `accent` (cyan) | Information and highlights only; never an action or a status |

- **Steps** `50` to `950` exist for every palette (`bg-primary-600`, `text-danger-500`), and opacity
  modifiers work (`bg-primary-600/50`, `ring-primary-500/20`).
- `white`, `black` and `transparent` are fine. Any other Tailwind palette (`red`, `blue`, `gray`, ...) is
  not: it is rejected by lint.
- **One source for values.** Colour values live only in `resources/css/design-tokens.css`, as
  space-separated RGB channels (`--color-primary-600: 79 70 229`). `tailwind.config.js` reads each step
  as `rgb(var(--color-<palette>-<step>) / <alpha-value>)`. To change a colour, edit the variable; never
  put a hex or `rgb()` value in the Tailwind config or in JSX.
- **The ratchet.** `npm run lint` fails on a raw palette class (`bg-red-500`, `dark:text-gray-300`) or a
  hex colour (`"#4f46e5"`, `bg-[#fff]`) in `resources/js` (rule `no-restricted-syntax` in
  `eslint.config.js`). Old code that breaks it is listed in `eslint-suppressions.gen.json`: fix those
  lines when you touch the file, then shrink the baseline with `npx eslint resources/js
  --suppressions-location eslint-suppressions.gen.json --prune-suppressions`. Never use
  `--suppress-all` to hide a new violation.
- **Muted text** is `text-slate-500 dark:text-slate-400`, or `text-slate-600` on `slate-100`, `slate-200`
  and tinted surfaces, where `slate-500` falls under 4.5:1. `text-slate-400` is for icons, placeholders,
  disabled controls and dark surfaces; lint rejects it on a text element or literal text. It cannot see a
  `div` or `span` that only holds `{...}`, or a class kept in a variable: check those by eye.
- **Print output** (receipts, labels) may disable the rule with a one-line reason:
  `// eslint-disable-next-line no-restricted-syntax -- print: thermal receipt is black on white`.

## Dark mode

`darkMode: "class"`: the `dark` class on `<html>` switches it. Write every colour as a light class plus its
`dark:` pair. There are no auto-switching utilities (no `bg-surface`): the `--bg-*` and `--text-*`
variables in the tokens file only style `body`, and "primary" there is a surface, not the indigo palette.

| Element | Light | Dark |
|---|---|---|
| Page background | `bg-slate-50` | `dark:bg-slate-950` |
| Card, panel, header | `bg-white` | `dark:bg-slate-900` |
| Subdued surface (card footer, hover row) | `bg-slate-50` | `dark:bg-slate-800/50` |
| Field | `bg-slate-50` | `dark:bg-slate-800` |
| Border | `border-slate-200` | `dark:border-slate-800` (fields: `dark:border-slate-700`) |
| Text | `text-slate-800` | `dark:text-slate-200` |
| Label, secondary text | `text-slate-700` | `dark:text-slate-300` |
| Muted text, hints | `text-slate-500` | `dark:text-slate-400` |
| Hover on a quiet button | `hover:bg-slate-100` | `dark:hover:bg-slate-800` |
| Primary action | `bg-primary-500 hover:bg-primary-600 text-white` | same, no pair needed |
| Status chip | `bg-success-100 text-success-700` | `dark:bg-success-900/30 dark:text-success-400` |
| Error message | `text-danger-500` | `dark:text-danger-400` |

The same chip pattern applies to `warning`, `danger` and `accent`.

## Touch targets

| Surface | Every interactive element is at least |
|---|---|
| POS, kitchen display, guest pages | 44px: `min-h-touch` and `min-w-touch` (`min-h-touch-lg` is 48px) |
| Admin dashboard | 24px (WCAG 2.2 AA); `Input`, `Select` and `Button` already clear it |

`min-h-touch` and `min-w-touch` come from `tailwind.config.js`. `h-11` and `size-11` also give 44px. An
icon-only button is the usual miss: give it a size, not just padding.

## Numbers

Money, quantities and stock use `tabular-nums` so columns line up and totals do not jitter when a digit
changes. This is a rule for review, not a lint check.

## Icons

`@tabler/icons-react` only. Do not add a second icon library.

## Feedback

- **Result of an action** (saved, deleted, failed): a toast from `react-hot-toast`. `<Toaster />` is
  mounted in `DashboardLayout` and `POSLayout`; pages call `toast.success(...)` or `toast.error(...)`
  (flash messages from the server go through the same calls).
- **A confirmation before something destructive or irreversible**: `Dashboard/Modal`, with a cancel and
  a confirm action. `useConfirm` (`Dashboard/ConfirmDialog`) is that dialog as a promise:
  `const [confirm, confirmDialog] = useConfirm();`, then `if (await confirm({ title, text, confirmText,
  cancelText, danger })) { ... }`, and render `{confirmDialog}` once in the component.
- `sweetalert2` and the Breeze components (`PrimaryButton`, `TextInput`, `InputLabel`, `Components/Modal`,
  `Dropdown`, ...) are gone (#798). Do not add them back; use `Dashboard/*`.

## Components

`resources/js/Components/Dashboard/*` is the house component family. Reuse one before you write a new
one; import it as `@/Components/Dashboard/<Name>`. Domain components (`POS/`, `Kitchen/`, `Dine/`, ...)
sit beside it and are built from these.

**Forms**

| Component | What it is for |
|---|---|
| `Input` | Labelled text field (`label`, `errors`, `icon`); wires the error to the field for screen readers |
| `TextArea` | Labelled multi-line field |
| `Select` | Labelled native select; also exports `PurchasedBySelect` |
| `InputSelect` | Headless UI picker, single or multiple choice, optional search |
| `PermissionPicker` | Permission check boxes grouped by area, with search (role form) |
| `RolePicker` | Role section of the user forms: work roles, then the single-area sets |
| `Checkbox` | Labelled checkbox |
| `InputError` | Validation message under a field that is not a `Input` (`Input` shows its own `errors`) |
| `Search` | Search box that reloads a list page with `?search=` |

**Actions and overlays**

| Component | What it is for |
|---|---|
| `Button` | Action by `type`: `link`, `button`, `submit`, `edit`, `modal`, `bulk`, `delete`. It sets shape and spacing only: pass the colours in `className` |
| `Modal` | Dialog (Headless UI): `show`, `title`, `maxWidth`, `onClose`. Used for forms and confirmations |
| `ConfirmDialog` | `useConfirm()`: a `Modal` that answers a promise, for "are you sure?" before a delete or a mark |

**Content and layout**

| Component | What it is for |
|---|---|
| `Card` | Titled panel with optional icon, footer and `form` wrapper |
| `Table` | Table set: `Table.Card`, `.Thead`, `.Tbody`, `.Th`, `.Td`, `.Empty` |
| `Pagination` | Laravel paginator links plus the per-page choice (`?per_page=`) |
| `Widget` | Stat tile: title, subtitle, icon and a total |
| `Skeleton` | Loading placeholders: `Skeleton`, `SkeletonText`, `SkeletonCard`, `SkeletonTable`, `SkeletonProductGrid` |
| `SetupChecklist` | First-run setup steps on the dashboard home |

**Shell** (used by `DashboardLayout`; you rarely use these directly)

`Navbar`, `Sidebar`, `LinkItem`, `LinkItemDropdown`, `AuthDropdown`, `Notification` (bell for low stock,
expiring batches, receivables and payables), `LanguageSwitcher`, `OutletSwitcher`.

**Single-purpose panels** (one screen each; reuse only for the same screen)

`OpnameTemplatePanel`, `OpnameVarianceByMonth`, `OverdueTrend`, `WasteRecorderDays`.

`Barcode`, `Header` and `ImportButton` have no importers today: check before you build on them.
