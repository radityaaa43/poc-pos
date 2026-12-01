### Added

- **Cancel a daily operating expense** (#674): a user with `expenses-void` cancels a recorded expense with a reason; it shows who, when and why, and the cost reverses on the day of the cancellation. A resent form is matched only to the same user's record in the same outlet. `OperatingExpenseService::voidExpense`, `REQ-013 AC-04`.
