# 71-profit-report

| Steps | Roles |
|---|---|
| `01-locked-hpp-totals`: profit, margin and best sale from the HPP locked at sale time (buy price raised afterwards); `02-filters`: date, customer, cashier, empty range; `03-outlet-scope`: super admin follows the outlet switcher; `04-waste-cost`: waste as its own line, sales profit unchanged, invoice filter hides it | manager, super-admin |
| `05-net-profit` (REQ-013 AC-07, AC-27): **Biaya harian** equals the list total, **Laba bersih** subtracts it, a cancellation reverses on its own day; `06-net-hidden-by-filter` (AC-28): an invoice filter hides the line and the net and says why; `07-totals-without-expense-permission` (AC-31): the totals show without the list or its link | manager, `profits-access` only |

PHPUnit only (`ProfitExpenseLineTest`): the open period and the active outlet (AC-30), the other hiding filters, the API (AC-29).
