# 85-credit-exceptions

| Steps | Roles |
|---|---|
| `01-approved-exception-listed`: an over-limit sale is asked as an exception and approved, a second request is denied; the manager opens **Pengecualian kredit** and finds exactly the approved row (customer, Rp 300.000 sale, sisa Rp 100.000, "Melebihi Rp 200.000", approver, cashier, reason) with a count of 1, and the denied request in neither the list nor the count (BR-1, BR-2). Permission, outlet scoping and the month boundaries are covered in `tests/Feature/Reports/CreditExceptionReportTest.php`; the id/en render in `CreditExceptions.test.jsx` and `locales.test.js` | cashier, manager |
