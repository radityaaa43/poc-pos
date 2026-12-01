# 69-ready-screen-board

| Steps | Roles |
|---|---|
| `01-columns-privacy` (AC-13, BR-9): two columns, numbers only on the page and in the poll answer | no login |
| `02-enters-kitchen` (AC-14): oldest first; a bank transfer only once confirmed | no login, manager |
| `03-all-stations-ready` (AC-15, BR-5): ready only when both stations pressed Siap | no login, cashier |
| `04-add-on` (AC-16): an add-on returns the number to Sedang dibuat | no login |
| `05-handover` (AC-17, BR-6): partial stays, the last Serahkan removes | no login, cashier |
| `06-timeout` (AC-18, BR-6): 16 minutes ready and 121 minutes making leave; Serahkan still works | no login, cashier |
| `07-return` (AC-19): a return drops items; no word about cancelling | no login |
| `08-forced-close` (AC-20): Tidak diambil leaves the screen | no login, manager |
| `09-pay-later` (AC-21): listed without payment state; the kitchen still shows Belum lunas | no login, cashier |
| `10-latency-two-screens` (AC-22, AC-29): within 10 seconds; two screens agree, one Serahkan counts | no login, cashier, manager |
| `11-other-outlet` (AC-30): another outlet's screen stays empty | no login |
| `12-settings-change` (AC-31): old numbers survive a prefix change and off/on; unnumbered sales never show | no login |
| `13-chime` (AC-23, BR-2): a mark without a tap, one chime per answer after it, no chime with sound off | no login |
| `14-layout` (AC-24): large numbers, titles with icons, the mark, reduced motion | no login |
| `15-disconnected` (AC-28): banner and dimmed columns, recovery without a reload | no login |
| `16-reconnect-silent` (AC-23): back after more than a minute, no chime and no mark | no login |
| `17-english` (AC-25, BR-1): an English screen on an Indonesian browser | no login |
| `18-overflow` (AC-24, BR-3): only whole numbers are shown, the rest counted beside the title | no login |

PHPUnit only (`ReadyBoardTest`): the status matrix, timeout edges and the outlet's own minutes, the same text on two orders or two outlets, missing timestamps, the cap of 30 and its counts, the query bound of a poll.

Vitest only: the count beyond the 30 cap (the cap itself is `ReadyBoardTest`), the 20-second and 60-second edges, a browser without `AudioContext`.
