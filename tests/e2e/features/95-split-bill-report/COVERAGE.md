# 95-split-bill-report

| Steps | Roles |
|---|---|
| `01-report`: the split share of a month's paid table bills — two paid bills, one paid with a split part → 2 paid, 1 split, 1 Bagi rata, 50,0%; the cashier is refused; the page reads in English (@BR-1, @BR-3) | manager, cashier (refused) |

Not in the browser: BR-2's month rule and the cancelled-split rule need fixed timestamps and ledger rows a browser step cannot arrange — `SplitBillReportTest` covers them (`test_a_bill_counts_in_the_month_it_was_fully_paid`, `test_split_bill_counts_once_in_the_month_of_its_last_part`, `test_a_split_marked_completed_by_a_cancel_still_counts`, `test_cancelled_split_without_a_paid_part_does_not_count`).
