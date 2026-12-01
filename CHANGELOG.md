# Changelog

All notable application releases are listed here. Git tags using the same
`vMAJOR.MINOR.PATCH` version are the authoritative release identifiers.

## [Unreleased]

### Added

- **Record a short transfer receipt** on a Bayar sekarang transfer sale: confirming less than it asked records what arrived, the sale stays Belum Lunas and **Bayar selisih** collects the rest; each shift counts the money it received. `#646`.
- **Queue numbers at checkout**: counter and takeaway sales with food to prepare get the outlet's next number (web and API), shown on the sale, the sales list and its search; a held number is skipped and an add-on keeps its order's number. `QueueNumberService`, `#670`.
- **Reject a pending bank transfer**: a user with the transfer permission rejects it with an audited reason from the confirm dialog (**Tolak transfer**; web and API). The sale becomes failed and is paid by any method; the short-receipt refusal now names this action. `TransactionTenderService::rejectTransfer`, `#599`.
- **Queue number settings per outlet** (Layar Pesanan Siap): switch, prefix, digits, daily reset, ready timeout and chime in the outlet form and the outlet API, with a preview and an audit row. Every outlet is off; numbering at checkout follows. `QueueNumberSettingsService`, `#655`.
- **Saving the store settings needs `settings-manage`** (#650): the store profile, loyalty, printer and sales-target writes, web and API, answer 403 without it, and the pages are read-only with no save button. `manager`, `super-admin` and every role holding `roles-update` get it on release; API users log in again for a new token.
- **A rounded cash split part prints Pembulatan** (#649): its receipt shows the cash due and the rounding, like the sale and pay-together receipts. `ThermalPrintService`, `REQ-010 AC-08`.
- `manager` role and `manager@gmail.com` demo account (scoped to outlets MAL + TKB) to demonstrate multi-outlet RBAC without super-admin privileges.
- `docs/demo-data.md` — single reference for the demo dataset, credentials, reset steps, and production-safety guidance. Linked from `README.md`, `docs/README.md`, and `docs/getting-started.md`.
- Demo seeder now seeds the full settings surface: store NPWP/NIB, default tax rate, printer, WhatsApp, discount-approval thresholds, and loyalty earn/redeem + tier thresholds.
- **Split-part payment through the gateway and by transfer**: a part of a table bill can now be paid by QRIS/Midtrans/Xendit — its own charge, order `BP{id}`, the part paid when the gateway webhook confirms — or by a bank transfer the cashier confirms. A live charge holds the part against cancel or another payment; a late or duplicate gateway payment is booked when safe, otherwise flagged **Bayar ganda — refund manual** and never dropped. A paid part offers **Cetak struk**. `BillPaymentGatewayService`, `#429`.
- **Double PPN report**: a read-only page at `/dashboard/reports/double-ppn` lists the sales recorded before #576 that were charged PPN on top of a tax-inclusive price, with the exact overcharge when today's product tax settings reconcile with the stored `tax_total` and a "needs checking" mark for the rest. Nothing is refunded or changed. `#577`.
- **A served table's bill is reachable from the POS Belum Lunas panel**: a dine bill row with a table gets a **Tagihan meja** link (with `dine-orders-process`) to that table's bill, so the cashier can split or pay per part after the order has left the Orders queue. `#626`.

### Added

- **Split Bill report**: a read-only page at `/dashboard/reports/split-bill` gives the share of table bills paid with a split, per outlet and month (WIB): paid table bills, how many were split (Bagi rata, per item) and the percent, counting each bill once in the month of its last payment and a bill as split when any split part was paid. `SplitBillReportService`, `#557`.
- **Pay several tables together** (#430): **Bayar bersama** pays several tables' open bills in one cash payment, or splits the union. `BillPaymentService::payBills`, `BillSplitService::createForTables`.
- **Move a dine-in order to another table** (#430): **Pindah meja** moves an order and its add-ons to another table (the bill, kitchen card and ticket, and the guest status page follow; every move is audited). The new `dine-orders-move` permission hides the button and answers 403 without it. `DineOrderMoveService`.
### Changed

- **A return of a tax-inclusive line gives back the PPN inside its price**: the return records the included PPN in the new `sales_returns.tax_included_refunded` (proportional to the units returned, at the line's frozen rate) and the profit reversal nets it, so a full return of an inclusive sale leaves 0 profit, as an exclusive one does. The refund amount is unchanged. Exclusive lines, PB1 and returns completed before this release keep their figures and read NULL. `ReturnBillShareService::includedTax`, `#611`.
- **The tax report nets out the PPN of a tax-inclusive return**: it reads `sales_returns.tax_included_refunded`, so a return recorded after #611 takes that PPN off the base and adds it to the tax given back — a full inclusive return ends at 0 base and 0 tax. The warning about un-netted inclusive returns now shows only for returns completed before #611, which read NULL. `TaxReportService`, `#613`.
- **A sale line freezes its tax type and rate**: returns and the double-PPN detection read the frozen values, so a product edited after a sale no longer changes what that sale refunds. Lines from before this release keep the fallback to the product's setting. `TransactionDetail::chargedTaxType()`, `#582`.
- **A sale's profit is net of every discount**: the profit ledger now takes off vouchers, redeemed points and the PPN a price already includes as well as the manual discount (promotions were already inside the line price), and denying a manual discount rebuilds the sale's rows from the restored bill. Sales recorded before this release keep the profit they recorded. `ProfitLedgerService`, `#570`.
- **A tax-inclusive price is no longer charged its PPN twice**: the PPN inside an inclusive product's price is reported in `tax_total` and the new `transactions.tax_included`, and never added to `grand_total`; exclusive lines, shipping and the service charge keep their PPN on top. Receipts and the invoice show the included part on its own line ("Termasuk PPN 11%") and the subtotal equals the items; returns no longer refund the included PPN again. Sales recorded before this release keep the figures they were charged. `BillTotalService`, `#576`.
- **Email verification disabled**: `User` no longer implements `MustVerifyEmail`; the `verified` middleware, verification routes/controllers, and `Auth/VerifyEmail` page are removed. The setup wizard and public registration now land users directly on the dashboard. `markEmailAsVerified()` remains available via the retained trait for seeders/tests.
- `DineInSettingsSeeder` now sets `dine_in_pay_online_enabled = 0` to match the enforced behavior (only `pay_at_counter` is accepted).
- `seed:demo` and `DemoSeeder` output now lists all three demo accounts with role and outlet scope.
- **Returns refund service charge and tax**: a sales return now gives back the returned items' proportional share of the sale's service charge and tax (a default PPN outlet included), not the items alone. Cash rounding is never refunded; returns completed before this release keep their items-only figures. `total_return_amount` includes the share, so the refund, store credit and what an unpaid bill still owes follow it (`REQ-010 AC-10`).
- **QR and dine-in bills are now taxed like POS sales** (REQ-010 decision 12): accepting a guest order runs the same `BillTotalService` as the checkout with `dine_in = true`, so the bill stores the outlet's service charge and PPN or PB1 and `grand_total` is the taxed total the guest pays online. The guest status page shows Subtotal, Service charge, PPN/PB1 and Total (an estimate with a note before staff accept, the stored figures after), the cashier's open bill says what the total already includes, and the menu cart warns that service charge and tax are added. An accepted bill is never recomputed, so bills accepted before this release keep their totals. `#451`
- **Returns refund what was paid after a discount, and move loyalty points**: a return now refunds the returned items' price net of the bill-level discount, promotion and voucher (recorded in `discount_deducted`), so a full return equals the money paid instead of paying the discount back. Loyalty points the sale redeemed come back as points and points it earned are taken back in proportion to the return; the balance stops at 0 and a shortfall is written to the return's audit entry (`points_shortfall`). Returns completed before this release keep their recorded refund and count in full (#545).
- **Returns take back the profit the sale actually made**: a completed return writes one profit row equal to minus the returned items' net revenue (after the bill-level discount) plus the cost of the units put back in stock, using one running-share cost helper (`TransactionDetail::costOfUnits`) that the waste report's sales cost shares. A line not restocked keeps its cost, so returning a cooked item shows the ingredient loss; a full restocked return of a discounted sale brings that sale's profit to 0. Returns completed before this release keep their recorded rows. Vouchers and redeemed points are already netted out of the sale's own profit (#570, merged in #573).

- **Dining-area writes need their own permission on the web**: creating, editing and deleting an area now requires `dine-tables-create`, `dine-tables-update` and `dine-tables-delete` (as for tables and on the API), not only `dine-tables-access`, and the Areas page hides the buttons the server refuses. `#624`.

## [v3.0.3] - 2026-09-27

### Security

- **API token expiry fixed**: `config/sanctum.php` declared `expiration` twice, so the `null` value silently won and API tokens never expired. Tokens now honor `SANCTUM_TOKEN_EXPIRATION` (default 1440 minutes).
- **API authorization**: `/api/v1/pos/*` now requires the `pos-access` ability. Newly registered API tokens (which only carry `user:read`) can no longer reach POS endpoints. Existing mobile tokens must re-login to receive `pos-access`.
- **Privilege guards**: users can no longer delete their own account or remove the last super-admin, and the built-in `super-admin` role can no longer be edited or deleted.
- **Webhook verification**: Midtrans signature is now compared with `hash_equals` (constant-time).
- **Public endpoints**: portal routes are rate-limited and portal/invoice responses send `Cache-Control: no-store`; the WhatsApp service now requires `X-Service-Token` and binds to `127.0.0.1` by default.
- **Headers**: added production-only HSTS and a `Content-Security-Policy-Report-Only` baseline. `SECURITY.md` corrected to reflect actual header behavior (CSP is report-only, not enforced).
- **Configurable outlet fallback**: the legacy single-outlet authorization bypass is now gated behind `SECURITY_LEGACY_SINGLE_OUTLET_BYPASS` (default `true` to preserve behavior).

### Fixed

- **Two cashiers on one table no longer deadlock**: split, part payment, cancel, pay together, move, the kitchen taps and the shift close now lock an add-on group newest first, as accept and add-on payment already did. Amounts and the order bills are paid in are unchanged. `#638`.
- **API writes now ask the same permission as their web twins**: opening/closing a shift, creating a goods receiving, a purchase order, a stock opname (and its items), a stock transfer or a supplier return each need the web route's `-create`/`-open`/`-close` ability on top of the group's `-access`; a token without it gets 403. `ApiAbilityAlignmentTest` walks the routes and fails CI when a new API write misses its twin's permission. `routes/api.php`, `#627`.
- **The API can no longer confirm a bank transfer without the confirm permission**: `POST /api/v1/transactions/{transaction}/confirm-payment` now requires the `transactions-confirm-payment` token ability before the step-up, the same rule as the web route; a token with `transactions-access` only gets 403 and the sale is unchanged. `routes/api.php`, `#622`.

## [v3.0.2] - 2026-09-18

### Changed

- Refactor: `PosApiController::checkout()` now reuses `CheckoutService` instead of duplicating ~250 LOC of transaction creation, pricing preview, stock decrement, FEFO batch consumption, and receivable creation logic. API checkout behavior is unchanged; web and API flows now share the same code path through the `CheckoutContext` DTO.

## [v3.0.1] - 2026-09-18

### Added

- CI workflow now runs `php artisan test --compact` on every push and PR, so broken tests block merges before they reach `main`.
- `sentry/sentry-laravel` SDK installed; environment-ready for Sentry DSN. SDK stays inactive when `SENTRY_LARAVEL_DSN` is empty.
- `tests/Feature/Transactions/CheckoutServiceTest.php` covers cash-below-total rejection, exact-cash success, split-tender creation, and empty-cart 422.

### Changed

- Refactored: extracted the ~250 LOC `DB::transaction` closure from `TransactionController::store()` into a dedicated `App\Services\CheckoutService`. Controller now builds a `CheckoutContext` DTO, calls the service, and handles only post-commit side effects (discount approval, gateway tenders, redirect). Reduces controller complexity and makes the checkout core directly unit-testable.
- `docs/architecture-overview.md` updated with current counts (194 routes, 59 models, 97 migrations, 5 layouts) and middleware table including `abilities`, `setup.notinstalled`, `SetLocale`, `SecureHeaders`, `EnforceAbsoluteSessionLifetime`, and `HandleInertiaRequests`.
- `.env.example` now includes all environment variables actually consumed by `config/*.php`: `MIDTRANS_SERVER_KEY`, `MIDTRANS_IS_PRODUCTION`, `XENDIT_SECRET_KEY`, `XENDIT_IS_PRODUCTION`, full `INERTIA_SSR_*` block, `SECURITY_BOT_GUARD_*` group, `SECURITY_SESSION_ABSOLUTE_LIFETIME_SECONDS`, `AUTH_PASSWORD_TIMEOUT`, optional mail/log keys, and `SENTRY_LARAVEL_DSN`.

### Performance

- Composite index `transactions (warehouse_id, created_at)` added to support dashboard revenue-trend queries at scale.

### Hygiene

- Deleted local `feature/split-payment` branch (already merged into development).
- Confirmed `bun.lock` already excluded from git tracking (per AGENTS.md).

### Notes

- No new migrations required; one added: `2026_09_18_000001_add_warehouse_created_at_index_to_transactions.php`.
- Sentry integration is installed but disabled until a DSN is provided; no production behavior change.

## [v3.0.0] - 2026-09-18

### Breaking

- Outlet context is now a first-class security and operational boundary. Existing installs must run `php artisan outlet:audit --strict` after upgrade; multi-outlet data isolation is enforced and arbitrary warehouse/outlet IDs are rejected where they were previously global.
- `warehouses.outlet_id` is required for new operational records. Records with `outlet_id IS NULL` are treated as legacy and remain readable only while a single active outlet exists.
- The cashier shift now requires a sales-enabled warehouse; `PUSAT` can no longer open a sales shift.

### Added

- Multi-outlet architecture: `outlets`, `user_outlets` assignments, `OutletAccessService` (`canUseWarehouse`, `canSellAtWarehouse`, `salesWarehousesFor`, `warehousesFor`, `defaultOutlet`, `accessibleOutlets`, `activeOutlet`), outlet switcher in the navbar, session-based active outlet with shift locking.
- Per-outlet settings with global fallback: store profile, printer/auto-print, payment settings, bank accounts, WhatsApp, sales target, pricing rules, price lists, dine-in areas/tables, customer vouchers, customer campaigns.
- Operational scoping for transactions, carts, returns, stock mutations, stock opname, stock transfers, purchase orders, goods receiving, supplier returns, API POS endpoints, and DineOrder table-vs-shift outlet validation.
- Reporting and dashboard scoped by accessible warehouses with single-outlet legacy fallback.
- Outlet lifecycle controls: create outlets, edit basic fields, deactivate, delete blocked when operational history exists; setup wizard creates the central `PUSAT` plus user-defined branch outlets.
- `php artisan outlet:audit` (read-only) and `--strict` (release gate) plus `php artisan outlet:legacy-audit` for warehouse-less record classification.
- Setup wizard now asks for branch outlets (code/name/warehouse code/name/optional address/phone) on a dedicated step.
- Demo seeding split: `php artisan migrate --seed` is production-safe and only provisions `PUSAT`; `php artisan db:seed --class=DemoSeeder --force` (or `seed:demo --force`) loads the canonical multi-outlet demo dataset.

### Changed

- `PUSAT` is central-only and not sales-enabled; cashier shifts and POS use sales-enabled branch warehouses.
- Per-receivable/per-payable access is derived from the source transaction/purchase-order warehouse/outlet; the ledger remains global.
- `docs/multi-outlet.md` documents the model and day-to-day operations; the rollout runbook is the second half of the same page.
- Demo data shifted to four outlets (`PUSAT`, `MAL`, `TKB`, `PUT`) with sales shifts/transactions only on branch warehouses.

### Notes

- Production rollout of an existing single-outlet install must follow `docs/multi-outlet.md` (Rollout section) including `php artisan outlet:audit --strict` before activating the second sales outlet.
- No new migrations are required for fresh installs beyond the outlet series shipped over recent releases; existing installs must run `php artisan migrate` before upgrading.

## [v2.11.0] - 2026-09-13

### Added

- Added split payments with up to two tenders per transaction.
- Added tender-level payment tracking, gateway webhooks, receipt output, and shift cash summaries.

### Improved

- Transaction exports now show individual tender methods for split payments.

### Notes

- Split payments are online-only in this release; split refunds remain cash refunds.

## [v2.10.6] - 2026-09-13

### Added

- Added `php artisan seed:demo` command for one-command full demo dataset regeneration (with `--force` to skip confirmation; truncates 19 tables).
- Demo accounts created by `UserSeeder` are now pre-verified, so seeded admin/cashier can log in without email verification.
- Added migration for `cashier_shifts.cash_in_total` / `cash_out_total` columns so fresh installs match the shift summary schema.

## [v2.10.5] - 2026-09-12

### Fixed

- Fixed cashier shift closing to persist only columns present in the shift schema.
- Added a full demo seeder that runs the required seeders in dependency order.
- Ensured demo products are linked to the primary warehouse before stock transfers.

### Improved

- Improved transaction customer selection responsiveness and desktop overflow handling.
- Reorganized order details and cash payment controls for faster checkout.
- Added dynamic quick cash amounts, exact-payment action, and clearer change feedback.

## [v2.10.4] - 2026-09-12

### Fixed

- Reused the seeded primary warehouse during first-install setup instead of attempting to create a duplicate `PUSAT` warehouse.
- Fixed setup wizard submission when transforming form data before posting.
- Added setup warehouse coverage for reuse, rename, duplicate validation, and versioned setup state.

## [v2.10.3] - 2026-09-12

### Fixed

- Stabilized the first-install setup wizard, localization, root redirect, and migration rollback behavior.

## [v2.10.2] - 2026-09-12

### Fixed

- Fixed guided-tour behavior and replay handling.

## [v2.10.1] - 2026-09-12

### Fixed

- Fixed walk-in checkout behavior and stabilized the related documentation.

## [v2.10.0] - 2026-09-12

### Added

- Added automatic receipt printing and ESC/POS WebUSB support.

## [v2.9.0] - 2026-09-12

### Added

- Added cashier shift cash movements, X/Z reports, and order types.

## [v2.8.0] - 2026-09-12

### Added

- Added offline transaction synchronization and dynamic QRIS support.

## [v2.7.0] - 2026-09-12

### Added

- Added tour replay and the setup checklist.

## [v2.6.0] - 2026-09-12

### Added

- Added guided tours for onboarding.

## [v2.5.0] - 2026-09-12

### Added

- Added the first-install setup wizard and unified local development command.

## [v2.4.0] - 2026-09-12

### Added

- Added dine-in QR menu and customer self-order workflow.
