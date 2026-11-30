**Requirement & AC checklist** (dev2, 2026-12-01, head `56e38681`)

One row per criterion of #615; the issue has no AC or BR, only TC-1.

| Id | Wording as the requirement says it | Proof | ✓ |
|---|---|---|---|
| TC-1 | "Every `/dashboard/reports/*` page in `Menu.jsx` has an allowed or forbidden entry for every role in `role-matrix.expected.json`, matching `RoleSeeder`." | `tests/e2e/role-matrix.expected.json`: `/dashboard/reports/kitchen-speed` and `/dashboard/reports/kitchen-unprinted` added for all five roles — `allowed` for super-admin and manager (the roles holding `reports-access`), `forbidden` for cashier, stock-opname and dine-orders, mirroring `/dashboard/reports/sales`; `tests/e2e/support/role-matrix.js` visits every entry | ✅ |

Scope note: `/dashboard/reports/modifiers`, named in the issue, is not added — its page and sidebar entry arrive with #485 (armed, not merged). The other six `/dashboard/reports/*` pages already had entries for all roles.
