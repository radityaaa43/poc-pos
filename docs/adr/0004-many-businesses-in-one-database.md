# 0004. Keep many businesses in one database, separated by business_id

- **Status:** accepted
- **Date:** 2026-12-20
- **Issue:** #805

## Context

One installation serves one business today. REQ-017 lets many businesses sign up in the same application. Two options were
weighed:

- **A database per business.** The strongest separation, and almost no change to existing queries. It needs a MySQL
  server that may create databases, a way to pick the database per request, and migrations run once per business.
- **One database with a `business_id` column.** One deployment, one migration run and cheaper hosting. Every query,
  unique index, validation rule, setting and role must be limited to one business, and a query that is missed shows
  another business's data.

The Tech Lead recommended the first for its separation. The owner chose the second (2026-12-20).

On `7cc82334` the migrations create 102 tables, and 34 of them carry an `outlet_id` or `warehouse_id`. The app has 90
`DB::table()` calls in 26 files, which no Eloquent scope reaches.

## Decision

All businesses share one database. Every table that holds a business's data carries `business_id`, child tables included,
and every read and write is limited to the current business.

- **Where the business comes from:** the signed-in user on the web, the token's user on the API, the record behind the
  token on public pages, the paid order on payment webhooks, and an explicit loop over businesses in scheduled commands.
  It is never taken from request input.
- **Eloquent** models get the limit from one shared global scope, which also fills `business_id` on create. Code that
  runs without a current business fails instead of returning every business's rows.
- **`DB::table()` and raw queries** add the condition themselves, and so do `exists` and `unique` validation rules.
- **Roles** use the teams feature of `spatie/laravel-permission` with `business_id` as the team key. Permissions stay
  global. The team is set before route model binding.
- **Unique indexes** on business data start with `business_id`. User emails, access tokens and sales invoice numbers
  stay unique across the platform.
- **Global tables** (framework tables such as jobs and cache, permissions, regions) are named in one list. CI fails when a
  table is neither on that list nor has `business_id`.

## Consequences

- One deployment, backup and migration run serve every business. A restore or a heavy query affects all of them.
- A missed condition is a data leak, so each module has a test that a second business gets 404 on the first one's
  records, on the web, the API and public pages.
- Sign-up stays closed until every module passes those tests.
- `super-admin` now means the owner of one business. Checks such as `isSuperAdmin()` that return every outlet must
  return only that business's outlets.
- Moving one business to its own database later means exporting its rows by `business_id`.
