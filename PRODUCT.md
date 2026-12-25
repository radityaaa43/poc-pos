# Product

<!-- impeccable:product-schema 1 -->

What the product is, who it is for and what future work must preserve. How it looks is in `DESIGN.md`,
terms are in `GLOSSARY.md`, and requirements are in `backlog/`.

Users, positioning, name status and accessibility were confirmed by the product owner on 2026-12-23.
The rest is taken from the repo.

## Platform

web

## Users

**Market:** food and drink businesses first (coffee shops, restaurants), with one or more outlets. Retail
shops can use the product too; when the two conflict, food and drink wins.

**Primary user: the owner or manager.** They run one or more outlets and need control and a true view of
stock, cash and profit. They work mostly on a laptop or desktop. When users' needs conflict, theirs come
first, even if the till takes an extra step.

**Other users:**

- **Cashier:** takes orders and payment at the till, opens and closes a shift.
- **Server and kitchen staff:** see what to make, mark it started, ready and handed over.
- **Finance:** handles receivables and payables.
- **Guest:** orders from a table QR code, follows the order and pays, without an account.

## Product Purpose

A point of sale that also runs what sits behind the sale: kitchen, recipe stock, purchasing, credit,
shifts and reports. It exists so an owner can see what each outlet sold, what it cost and where the money
is, from records made during normal work.

**Undecided:** how the product's overall success is measured. Individual requirements in `backlog/` have
their own metrics.

## Positioning

1. **One flow, from sale to profit.** One order drives the kitchen, takes recipe ingredients from stock,
   freezes its cost of goods (HPP) at the moment of sale and ends in profit after waste, per outlet.
2. **Money is always accounted for.** Late, short, double and offline payments are flagged and audited,
   never silently booked.
3. **Each shop sets its own rules.** Roles, kitchen steps, pay later and approval limits are settings of
   the shop or outlet, not fixed by the software.
4. **Open source and self-hosted.** A business can run it on its own server, own its data and read the
   code (AGPL-3.0).

## Operating Context

- **Surfaces:** the cashier POS, the admin dashboard, the kitchen display, and the guest pages (table QR
  menu, order status, order-ready screen).
- **A shift frames the day.** A cashier works in one open shift at one outlet. The shift cannot close while
  items are not handed over or non-credit bills are unpaid, unless someone with permission forces it.
- **Stock is held per warehouse.** The central warehouse (`PUSAT`) supplies outlets and does not sell.
- **Around the screen:** barcode scanner or camera, thermal printers for receipts and kitchen tickets,
  Excel sheets for import and stock counts, WhatsApp for customer messages.
- **Payments:** cash, bank transfer, QRIS, Midtrans, Xendit, and pay later where the outlet allows it.

## Capabilities and Constraints

- **Offline is partial.** A sale already in the cart can be completed offline and syncs later. Adding new
  products offline is limited. Table orders, the kitchen display and staff attendance need a connection.
  Never promise a full offline POS.
- **Direct thermal printing needs a Chromium browser** (WebUSB). Other browsers use the normal print dialog.
- **The server decides** prices, totals and stock; the client's figures are never final.
- **Permissions, not role names, control each step.** A screen must work for any mix of permissions a shop
  sets up.
- **Money is whole rupiah.** Tax and service charge follow Indonesian practice (PPN, PB1).
- **Two languages:** Indonesian and English. Every UI text exists in both, one language per screen.
- **Terms** follow `GLOSSARY.md` exactly.
- **One business per installation today,** with many outlets. Many businesses in one installation is a
  draft requirement (REQ-017), not a feature.

## Brand Commitments

- **The product has no name yet.** "Point of Sales" is a neutral fallback, not a brand. Do not invent a
  name or a logo.
- **The shop is the brand people see.** Screens and receipts use the shop's own name and logo.
- **Akar is only an example tenant.** Never use it as the product name, a title or an ID prefix.
- **The current look stays,** the same for every tenant, as `DESIGN.md` states.

## Evidence on Hand

- 33 product screenshots in `public/screenshots/`, indexed in `docs/screenshots.md`.
- A demo dataset with three sales outlets (`docs/demo-data.md`). Its figures are invented: never present
  them as customer results.
- Requirements with acceptance criteria in `backlog/`, feature documentation in `docs/features/`.

**Not available, so never state or imply:** customers, testimonials, case studies, usage numbers,
benchmarks or pricing. The README's "200+ GitHub stars" does not match this repository, which had 0 stars
on 2026-12-23: do not reuse it.

## Product Principles

1. **The owner's true picture beats a saved tap.** Do not drop a step that keeps stock, cash or profit
   correct; make the step fast instead.
2. **Never hide a money problem.** Show what is wrong, how much it is and what to do next.
3. **Follow the order.** Design each screen as part of the path from order to kitchen to payment to profit,
   not as a separate module.
4. **Ask the shop, do not assume.** Where shops work differently, use a setting or a permission with a safe
   default.
5. **Food and drink first, without blocking retail.** A shop with no kitchen or tables can ignore those
   parts.

## Accessibility & Inclusion

WCAG 2.2 AA on every surface: POS, admin dashboard, kitchen display and guest pages. This covers contrast,
keyboard use, visible focus, labels and target size. The POS, kitchen display and guest pages also keep
the larger 44px touch target from `DESIGN.md`.

This is the standard for new and changed work. Today's screens do not fully meet it: the review of
2026-12-24 still found white text on some coloured buttons under 4.5:1 and fields without a name.
