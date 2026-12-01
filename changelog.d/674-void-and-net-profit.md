### Added

- **Cancel a daily operating expense** (#674): a user with `expenses-void` cancels a recorded expense with a reason; it shows who, when and why, and the cost reverses on the day of the cancellation. A resent form is matched only to the same user's record in the same outlet. `OperatingExpenseService::voidExpense`, `REQ-013 AC-04`.
- **Daily expenses in the profit report** (#674): **Biaya harian** is its own cost line and **Laba bersih** subtracts it; it equals the expense list's total for the same dates and is hidden under an invoice, cashier, customer or warehouse filter. `OperatingExpenseCostLine`.
