# 0002. Compute payment fees at report time from effective-dated rates

- **Status:** accepted
- **Date:** 2026-12-01
- **Issue:** #676

## Context

Reports need the fee a payment provider takes from each payment. Storing the fee on each payment would change six money
write paths that hold locks (checkout, settlement, retry, webhook, ledger, receivable) and still miss sales paid only
by webhook.

## Decision

Store rates only, one row per outlet, method and effective date, and compute fees when a report is read. A rate is
added, never edited, and its effective date cannot be before today. A payment is priced on the day its money arrived:
`transactions.paid_at` (stamped once, when a sale first becomes paid), a tender's own `paid_at`, and the sale's
`created_at` where neither exists (sales from before the column, parts paid at checkout).

## Consequences

Payment writes stay unchanged and past fees stay stable. A rate effective today also applies to the payments already
received today (the screen says so). Reports pay the computation on each read.
