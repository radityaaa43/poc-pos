# 89-tax-report

| Steps | Roles |
|---|---|
| `01-month-and-outlet`: the PPN and PB1 rows with their tax base, service charge, tax collected and the return subtracted, a before-release sale in its own row with a derived base, and paid sales only by sale date in WIB (@REQ-010-AC-11, @BR-2, @TC-3, @TC-4); `02-access-by-role`: a cashier has no menu entry and the page answers 403, a manager opens it from the menu (@BR-1, @TC-1); `03-inclusive-return-nets-out`: a return recorded with the included PPN nets the sale to 0 with no warning, an older inclusive return still warns and its PPN is not deducted (@BR-1, @TC-1, @BR-2, @TC-2) | manager, cashier |

Not in the browser (PHPUnit `TaxReportTest`): TC-2 the stored-column aggregates on SQLite (and the MySQL job); TC-5 two aggregate queries, no write; the WIB month edges against a UTC app timezone; a setting change not moving a past month; a forged outlet id refused; a return of an unpaid sale ignored; net negative; a pre-release return subtracting its stored base and tax. Vitest `Tax.test.jsx` covers the page states (loading, empty, validation error) and both languages, `Menu.test.jsx` the menu permission, `locales.test.js` the id/en parity.
