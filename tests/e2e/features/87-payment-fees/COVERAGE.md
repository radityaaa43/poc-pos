# 87-payment-fees

| Steps | Roles |
|---|---|
| `01-save-rate`: an outlet without rates says "Belum diatur"; 0,7 % shows "Rp 100.000 → biaya Rp 700" and saves; a rate from tomorrow is added above it, today's rate unchanged (@REQ-013-AC-18); the page, menu entry and example in English (@REQ-013-AC-32) | super-admin |
| `02-no-permission`: no menu entry, the page and the save answer 403 (@REQ-013-AC-25) | manager, cashier (refused) |
| `03-single-and-split-fee`: a paid QRIS sale at 0,7 % costs "Rp 700"; cash without a rate says "Belum diatur", and with a saved 0 % rate "Rp 0" (@REQ-013-AC-20, @BR-1) | super-admin |
| `04-split-each-method`: each part of a split uses its own method's rate (@REQ-013-AC-21) | super-admin |
| `05-no-fee-until-received`: pending, expired, unpaid and cancelled sales cost nothing; the fee appears once paid (@REQ-013-AC-22) | super-admin |
| `06-fee-stays-after-return`: a returned sale keeps its fee (@REQ-013-AC-23) | super-admin |
| `07-breakdown-and-not-configured`: payments and fee per method; an outlet without rates says "Belum diatur" (@REQ-013-AC-24); the same in English (@REQ-013-AC-32) | super-admin |
| `08-net-profit`: net profit is the profit after waste less the cost lines, also below zero (@REQ-013-AC-27); a filter hides the fee, its breakdown and the net profit and says why (@BR-2) | super-admin |
| `09-no-backfill`: money received before a rate's first day is not charged; without rates the net profit is the profit after waste (@REQ-013-AC-34) | super-admin |
| `10-dine-split-and-receivable`: the two parts of a table bill (cash, confirmed transfer) and a receivable payment each count once; a payment typed for yesterday lands on yesterday (@REQ-013-AC-20) | super-admin |
| `11-pending-ledger-part`: a transfer part of a table bill carries no fee until the cashier confirms it (@REQ-013-AC-22) | super-admin |
| `12-sale-filters`: an invoice filter hides the fee line, its breakdown and Laba bersih and says why (@REQ-013-AC-28) | super-admin |

Not in the browser: one active outlet and no total across outlets (AC-30, `ProfitReportPaymentFeeTest::test_a_user_of_two_outlets_gets_the_active_outlets_fee_never_a_total`, `::test_without_an_active_outlet_the_cost_lines_are_hidden`); the refusals and their two languages (AC-19, `PaymentFeeRateTest::test_refusals`), the audit row (AC-26, `PaymentFeeRateTest::test_save_is_audited`) and the outlet that keeps its rates (AC-33, `OutletDeleteTest::test_rates_block_delete`).
