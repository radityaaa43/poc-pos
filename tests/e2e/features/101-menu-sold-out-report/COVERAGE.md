# 101-menu-sold-out-report

| Steps | Roles |
|---|---|
| `01-access` (#709 BR-1): **Menu habis** sits among the reports for `reports-access`; a cashier has no entry and gets 403 | manager, cashier |
| `02-usage` (BR-2): the month's marks and the menus marked most often; an empty month shows the sentence and no table | `reports-access` |
| `03-rejections` (BR-3): QR orders rejected as sold out before and after the first mark; another reason is not counted | `reports-access` |
| `04-short-and-never` (BR-4): the short after period is named; an outlet that never marked sees only that sentence | `reports-access` |
| `05-english` (BR-5): the report's texts in English | `reports-access` |

PHPUnit only (`MenuSoldOutReportTest`): another outlet, ties and renamed menus, the WIB month and day edges, the 30-day cap, the reason rule's other cases.
