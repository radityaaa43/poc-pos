# 01-role-matrix

| Steps | Roles |
|---|---|
| `01-super-admin` … `05-dine-orders` (one per role; `06-orphan-create-routes`, #97): every menu page opens (200) or is refused (403, no redirect) as `role-matrix.expected.json` says; the sidebar shows exactly that role's menu | super-admin, manager, cashier, stock-opname, dine-orders |

Each role also has a nightly-only step (#766), skipped on `push` and `pull_request` runs (`EVENT`): it opens every page the role may open, collects the `/dashboard` links in the page content (not the sidebar) and requests each one with no redirects followed; none answers 403 or 5xx, and it reports how many links it checked. It arranges one stock transfer so a transfer detail link is listed. Links to downloads, PDFs and the kitchen printer feed are skipped (`skippedLinks` in `support/role-matrix.js`); a known 403 goes in `knownForbidden` with its issue number.
