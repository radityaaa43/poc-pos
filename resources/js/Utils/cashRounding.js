// The till's cash rounding rule (Pembulatan, REQ-010). Mirrors App\Support\CashRounding::adjustment so the
// page shows the same cash due the server will charge.

// Round up to the nearest `step` (used by the quick-cash buttons).
export const roundUpToNearest = (value, step) => Math.ceil(value / step) * step;

// The signed difference between the amount owed and the cash due: 150 at unit 100 gives +50, 149 gives -49.
// Zero for a non-cash amount or an outlet without rounding, and a positive amount never rounds to 0.
export function cashAdjustment(amount, unit) {
    if (unit <= 0 || amount <= 0) return 0;

    const due = Math.max(Math.trunc((amount + Math.trunc(unit / 2)) / unit) * unit, unit);

    return due - amount;
}

// The quick-cash suggestions for an amount: the due itself and the next round notes above it.
export function quickCashAmounts(due) {
    if (due <= 0) return [];

    return [...new Set([
        due,
        roundUpToNearest(due, 10000),
        roundUpToNearest(due, 50000),
        roundUpToNearest(due, 100000),
    ])]
        .filter((amount) => amount >= due)
        .slice(0, 4);
}
