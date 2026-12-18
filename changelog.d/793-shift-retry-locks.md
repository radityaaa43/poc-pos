### Fixed

- **Opening a shift twice, a cash in/out against a closing shift, and a failed payment retry can no longer corrupt a shift or a paid bill** (#793): the open and the cash movement re-check the shift under a lock, and a failed gateway retry no longer overwrites a bill the webhook already paid. `CashierShiftService`, `TransactionPaymentRetryService`.
