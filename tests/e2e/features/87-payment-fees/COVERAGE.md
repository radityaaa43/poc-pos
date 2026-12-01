# 87-payment-fees

| Steps | Roles |
|---|---|
| `01-save-rate`: an outlet without rates says "Belum diatur"; 0,7 % shows "Rp 100.000 → biaya Rp 700" and saves; a rate from tomorrow is added above it, today's rate unchanged (@REQ-013-AC-18); the page, menu entry and example in English (@REQ-013-AC-32) | super-admin |
| `02-no-permission`: no menu entry, the page and the save answer 403 (@REQ-013-AC-25) | manager, cashier (refused) |

Not in the browser: the refusals and their two languages (AC-19, `PaymentFeeRateTest::test_refusals`), the audit row (AC-26, `PaymentFeeRateTest::test_save_is_audited`) and the outlet that keeps its rates (AC-33, `OutletDeleteTest::test_rates_block_delete`).
