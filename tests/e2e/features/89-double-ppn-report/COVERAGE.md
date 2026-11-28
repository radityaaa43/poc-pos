# 89-double-ppn-report

| Steps | Roles |
|---|---|
| `01-list-and-totals`: a sale charged PPN on top of an inclusive price is listed with the amount charged, what should have been charged and the overcharge; the per-outlet-and-month summary row and the totals add up; a sale whose product changed since is "Perlu dicek" with no exact amount; an exclusive-only sale, the fixed-code sale and the other outlet's sale are not listed; the detection limit is stated in one line (BR-1, BR-2, BR-5) | manager |
| `02-read-only-and-access`: the page offers no write action and visiting it leaves the sale's `grand_total` unchanged; a `reports-access` user sees it, a cashier without it is refused, the other outlet's invoice is not shown, and Indonesian and English both render (BR-3, BR-4) | manager, cashier |

Not in the browser (PHPUnit `DoublePpnReportTest`): the cutoff at the first `tax_included > 0` sale, a pre-#489 sale with a NULL `tax_kind`, the app-timezone month boundary, a completed return marked and not netted, POST/PUT/DELETE answered with 405 and no audit row, `profits-access` alone refused, and a forged `outlet_id` refused.
