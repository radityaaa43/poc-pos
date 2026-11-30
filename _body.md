Closes #615

## In plain words

The role matrix visits every page in `pages` as each role and expects allowed or forbidden. Two report pages, `Laporan Kecepatan Dapur` and `Tiket Dapur Tidak Tercetak`, were in the sidebar but not in `pages`, so nobody was ever checking who may open them.

## Summary

```
tests/e2e/role-matrix.expected.json   +2 lines per role
  /dashboard/reports/kitchen-speed       allowed  (super-admin, manager)
                                         forbidden (cashier, stock-opname, dine-orders)
  /dashboard/reports/kitchen-unprinted   same
```

Both pages are behind `permission:reports-access`, which only super-admin and manager hold in `RoleSeeder`, so the expectations mirror `/dashboard/reports/sales`.

The modifier sales report is added too: `/dashboard/reports/modifiers` gets `allowed` for super-admin and manager and `forbidden` for the other three, appended after the kitchen pages. Its route and sidebar entry arrive with #485, which is still armed, so this PR stays a draft until #485 lands — the first non-draft run is what exercises the new entries.

After that, a re-read of `Menu.jsx` on main leaves no `/dashboard/reports/*` path without an entry for every role (TC-1).

## Manual test

none — owner rule 2026-11-29: e2e per criterion runs in CI.

## Checklist

- **AI used:** Claude Code, deepseek-flash, effort unknown
- **Backlog:** none — test-health follow-up from #485's peer review (dev4, 2026-12-01)
- **Docs:** n/a — test data only, no behaviour change
- **Tests added/updated:** `tests/e2e/role-matrix.expected.json` (+15/−5)
- **E2E:** none — the existing `tests/e2e/support/role-matrix.js` steps visit every `pages` entry for every role; the issue has no AC or BR to tag
- **Hotspot files touched:** none
- **CI run:** pending
