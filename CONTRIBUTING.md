# Contributing

The rules every change follows are in [`AGENTS.md`](AGENTS.md), kept to about a page so agents
follow them reliably. This file holds the detail behind them: who owns what, how Standards changes
work, the full parallel-work rules, and why some rules exist.

## Why the issue questions

The five *What good looks like* questions (AGENTS.md → Issues) exist because the usual cause of
rework is not bad code but a requirement nobody pinned down: a button that looks dead, a flow
rebuilt after someone shows the real process, an edge case found only in manual testing, two
similar domain terms mixed up in data. Asking first is cheaper than rebuilding. In this repo the
classic case is stock: whether a quantity is per warehouse (`product_warehouse.stock`) or global
(`products.stock`), and whether a recipe product deducts its own stock or its raw materials'.
Add this project's own examples (with issue links) as they happen.

## Requirements and backlog

Requirements come from **the backlog/ folder in this repo: one file per requirement, backlog/REQ-<n>-<slug>.md, with AC-<n> acceptance criteria**. It may change, so read it fresh each time and
name the date you read it.

1. **Read the item.** Take its ID, user story, notes and acceptance criteria (`AC-nn`).
2. **Check what exists.** Compare the item with the default branch (and the design, if any): Built,
   Partial, Differs or Missing. Only the gap becomes work; a difference between the code and the
   design is a question for the requester, not an automatic fix.
3. **Ask, don't guess.** Interview the requester (`/grill-with-docs`) for whatever the item leaves
   open. Unclear or empty criteria mean `needs-info` until answered.
4. **File the issue** (`/to-spec`). Put the ID(s) on the `Backlog:` line and tag each
   item under `## Business acceptance criteria` with the criterion it covers (`- [ ] [AC-01] ...`). Only IDs, numbers and short
   names go into the tracker: no copied confidential text, no personal data.
5. **Split** (`/to-tickets`) into thin end-to-end slices (all layers plus tests for one behavior)
   that merge independently, not into a backend ticket and a frontend ticket. Mark order with a
   native blocked-by link plus a `Blocked by #<n>` line ([`docs/agents/issue-tracker.md`](docs/agents/issue-tracker.md) → Blocking).
6. **Plan, then build.** Exactly one `module:*` label per ticket. Business / PM moves a ticket that
   meets the Definition of Ready to Planning; the Tech Lead plans it, sets Effort and a `Builder:`,
   and sets `ready-for-agent`; the developer runs `/ship-issue <n>` (roles and board:
   [`docs/agents/issue-tracker.md` → Board and roles](docs/agents/issue-tracker.md#board-and-roles)).

**The backlog disagrees with the code, the design or the issue?** The backlog is the source of
truth and only its owner changes it. Whoever finds the mismatch stops and tells the requester the
ID, the criterion and what differs, with evidence. The issue carries `needs-info` until then.

**CI checks the format only**: an issue or PR without a `Backlog:` line is told the expected
format. Work not from the backlog writes `Backlog: none — <reason>`. Whether the criteria are met is
the reviewer's check (`REVIEW.md`).

## Getting started

Host setup ([`README.md`](README.md) → Local setup), the first-install `/setup` wizard and demo data:
[`docs/agents/project-guide.md`](docs/agents/project-guide.md) → Quick start. Before a PR, run the
commands in [`AGENTS.md` → Verify](AGENTS.md#verify-run-the-checks-test-by-hand).

## Branches

`main` is the only long-lived branch, so nothing is pushed to it directly. Branch from `main` as `<type>/<issue>-<slug>` and open the PR back into `main`. The
upstream Git Flow (`development`, `release/*`) is not used here (ADR 0001). Releases are tags on
`main`: [`docs/agents/project-guide.md` → Release process](docs/agents/project-guide.md#release-process).

## Ownership

Every area of the product has an Owner and backups. The Owner decides scope questions in their
module, through Business / PM. The Tech Lead reviews developer PRs in full in every module, and GitHub auto-merge merges them (maintainer, 2026-11-30). When the
Owner is away, ask the Backup.

| Label | Module | Scope | Paths | Owner | Backup |
|---|---|---|---|---|---|
| `module:platform` | Platform | Auth, users/roles/permissions, outlets, settings, setup wizard, audit log, reports, API, layouts, shared components, migrations and config | `app/`, `resources/`, `routes/`, `database/`, `tests/`, `config/`, `bootstrap/`, `lang/`, `public/`, `docker/`, `docs/`, `backlog/` | `@radityaaa43` | — |
| `module:sales` | Sales / POS | Cashier POS, cart, checkout, transactions, sales returns, cashier shifts, tenders/payments, receipts, receivables | `**/*Checkout*`, `**/*Transaction*`, `**/*Sale*`, `**/*CashierShift*`, `**/*Cart*`, `**/*ThermalPrint*`, `**/*Tender*`, `**/*Payments*`, `**/*PaymentSetting*`, `**/*BankAccount*`, `**/*Receivable*`, `**/*Aging*`, `**/*Pos*`, `**/*POS*`, `**/*Receipt*` | `@radityaaa43` | — |
| `module:dine-in` | Dine-in | Dine menu, table orders, dine areas and tables | `**/*Dine*` | `@radityaaa43` | — |
| `module:inventory` | Inventory | Products, recipes/composite products, units and conversions, categories, warehouses, stock mutations/opname/transfers, batches, reorder | `**/*Product*`, `**/*Stock*`, `**/*Batch*`, `**/*UnitConversion*`, `**/*UnitController*`, `**/Units/`, `**/*Categor*`, `**/*Warehouse*`, `**/*Recipe*`, `**/*Reorder*`, `**/*Barcode*` | `@radityaaa43` | — |
| `module:purchasing` | Purchasing | Suppliers, purchase orders, goods receiving, supplier returns, payables | `**/*Supplier*`, `**/*PurchaseOrder*`, `**/*GoodsReceiving*`, `**/*Payable*` | `@radityaaa43` | — |
| `module:pricing-crm` | Pricing & CRM | Price lists, pricing rules, discounts and approvals, tax, customers, members, vouchers, loyalty, CRM campaigns/reminders/segments | `**/*Pric*`, `**/*Crm*`, `**/*Customer*`, `**/*Loyalty*`, `**/*Member*`, `**/*Voucher*`, `**/*Discount*`, `**/*Tax*` | `@radityaaa43` | — |
| `module:whatsapp-service` | WhatsApp service | Node WhatsApp gateway and the Laravel WhatsApp integration | `whatsapp-service/`, `**/*WhatsApp*` | `@radityaaa43` | — |

- **Every issue gets exactly one `module:*` label** at triage: the module whose behavior its
  acceptance criteria change. Work that spans modules takes the main one and names the others in Background.
- **Ask for review**: move the card to Review and wake the Tech Lead
  (`docs/agents/handoff.md` → 2b); it reviews, and the developer arms auto-merge on VERIFIED. While every session shares
  one GitHub login (its checklist as a PR comment is the approval), otherwise `gh pr edit <n> --add-reviewer
  <handle>`. A change that also
  touches another module's code mentions that module's Owner in the PR.
- Anyone may work on any module; claiming an issue still applies. Ownership is about who decides
  and reviews, not who is allowed to code.
- Changes to this table are Standards changes (below).

### Standards

The repo's basic standards are owned by `@radityaaa43`:

- **Standards files**: `AGENTS.md`, `CLAUDE.md`, `CODING_STANDARDS.md`, `REVIEW.md`,
  `CONTRIBUTING.md`, `.agents/skills/`, everything under `.claude/` and everything under `.github/`
  (templates, `CODEOWNERS`, `governance.json`, workflows and their scripts).
- A PR that changes any of them needs a Standards owner's approval on its latest commit before it
  merges, even when the module Owner has reviewed it. A Standards owner's own Standards PRs need no
  second approval.
- CI's *Standards approval* check fails such a PR until then. After approving, re-run the failed
  check. Never merge over it.
- To change a standard, open an issue and a PR like any other change. Don't weaken a rule inside an
  unrelated PR.

### Single maintainer

While `@radityaaa43` is the only maintainer, the "another reviewer's approval" for `feat`, `fix` and
`refactor` PRs is an agent review: for a ticket with Expected size L or larger run `/code-review`
(and optionally `ponytail-review`) on the final diff, resolve or answer every finding, and paste the
result in the PR; the Tech Lead's review covers XS, S and M. Add a human reviewer as soon as a second person joins.

**A PR between 2000 and 3000 counted lines merges like any other** (maintainer, 2026-11-29: "bypass
lines over 2000, do merge"). The PR size check warns, and auto-merge merges it once every other gate
passed; the Claude Code guard hook refuses `gh pr merge` only above 3000, where CI fails too. Over 3000,
a module Owner adds `large-pr` after agreeing to review it whole. Prefer splitting the work so a large
PR stays the exception: PRs over 1500 lines were sent back twice as often (2026-11-29).

### Enforcement on GitHub

The repository is public on GitHub Free and `main` is protected by the ruleset
"governance: default branch": changes only through a pull request, no force-push, no deletion, and
these checks must pass: **PR checklist**, **Standards approval**, **PR size**, **File length**,
**Backend**, **Frontend**, **E2E** and **Tech Lead review**. No approving review is required, so the maintainer can merge their own PR once the
checks are green.

**Tech Lead review** is a commit status, not a workflow (ruleset 27731300). A scheduled script
(`dev-tools/review-status.py --auto-approve`, run every 5 minutes by the quota job) posts it only when a
`VERIFIED` checklist comment names the PR's head commit and CI is green on that head; the Tech Lead (for a
Tech Lead PR, the developer who reviews it) writes that comment
([`docs/agents/handoff.md` → 3](docs/agents/handoff.md#3-review-tech-lead-review-then-auto-merge)).
The `verifier` and `verifier2` sessions are retired (maintainer, 2026-11-30), and the check, once named "Verifier", is now "Tech Lead review".
A push after the status needs the Tech Lead's re-check and a new status.

*Migration order*, *Glossary terms* and *Script and hook tests* are not required checks because they
only run when migrations, the glossary or governance scripts change; a required check that never runs
would block every other PR. All three still run and still count in review. The three draft checks of
`tests.yml` (see [CI](#ci)) are not required either: they run only on draft PRs. On a draft, **Backend**,
**Frontend** and **E2E** show as skipped until the PR is marked ready.

The guard hook is a second layer for agents only; for example it does not catch
`git push origin HEAD:main`, which the ruleset rejects on the server.

## Working in parallel

Several people and agents work at the same time. These rules prevent duplicate work and painful
merges:

- **Check what's assigned to you first** (`gh issue list --assignee @me`) and finish or hand those
  back before claiming more. Agents check the assignee of the human they work for.
- **Claim before you start** (`gh issue edit <n> --add-assignee @me`). Never start on an issue
  someone else is assigned to; pick another or ask.
- **Prefer small, short-lived PRs**, merged within days. A large redesign PR is fine when
  splitting it would be artificial; say so in the PR.
- **Sync daily and right before opening the PR**: `git fetch && git rebase origin/main`.
  `git push --force-with-lease` is fine on your *own* unreviewed branch; after review, merge the
  default branch in instead. A resolved conflict is a code change: let CI re-run.
- **Don't mix in unrelated changes**: no drive-by refactors, renames or reformatting outside the
  issue. Do them as their own issue.
- **Hotspot files** (`routes/web.php`, `routes/web/*.php`, `routes/api.php`, `resources/js/Utils/Menu.jsx`, `database/seeders/PermissionSeeder.php`, `database/seeders/RoleSeeder.php`, `resources/js/i18n/locales/en.json`, `resources/js/i18n/locales/id.json`, `lang/`, `ARCHITECTURE.md`): prefer appending over reordering, and mention the edit in the
  PR so reviewers merge in a sensible order.
- **Dashboard routes** live in one file per module, `routes/web/<module>.php`, required by the
  `/dashboard` group of `routes/web.php`. Append to your module's file; the order of the `require`
  lines is the route registration order. Two PRs that append to the same file still conflict.
- **Union merge** (`.gitattributes`): `GLOSSARY.md` and `tests/e2e/features/*/COVERAGE.md` keep both
  sides instead of conflicting. Add rows; a row two branches edit comes back twice (CI's *Glossary
  terms* check catches it in the glossary, review catches it elsewhere). Git reads the attribute from
  the branch you are on, so a branch cut before it commits `main`'s `.gitattributes` before merging
  `main`. GitHub ignores the attribute, so a PR may still show a conflict there; merging `main`
  locally resolves it. Locale JSON is not union-merged: the result can be invalid JSON.
- **Migrations** (`database/migrations/`): when the default branch has a newer migration than yours,
  rename yours to a fresh timestamp before merging, so files sort in apply order. CI's *Migration
  order* check turns red when you need to. Never rename or edit a migration after it has merged.
- **Lockfiles**: never hand-edit conflict markers. Take the default branch's version, re-run the
  package manager and commit the result.
- **Dependent work**: if your issue needs another unmerged PR, write `Blocked by #<n>` in the issue
  and branch after it merges. Don't stack on someone's branch.

### PR size and file length

Reviews find fewer defects past a few hundred lines at a time, and long files cost agents context
on every turn.

- **PR size**, counted changed lines (tests count): aim under 1500, with one PR delivering one
  issue end to end. Above 2000 the PR gets
  a warning comment and still merges without a second approval (maintainer, 2026-11-29); above
  3000 the check fails unless a module Owner adds `large-pr` after
  agreeing to review it whole. In Claude Code, the guard hook refuses `gh pr merge` only above 3000.
- **Not counted:** lockfiles, generated and vendored files, migrations (`.github/governance.json` → `pr_size.exclude`).
- **File length:** a hand-written code file may not grow past 1000 lines; files
  already over it may shrink. Tests and generated files are exempt.
- **Start small:** an issue expected over ~2000 lines is split into tickets before anyone builds.

## CI

| Check | Blocks? | What it checks |
|---|---|---|
| Tests → Changes (`tests.yml`) | no | Whether the PR changes anything besides Markdown and `docs/`; if not, Backend and E2E are skipped (a skipped job counts as passed). Pushes to `main` always run them |
| Tests → Frontend (`tests.yml`) | yes | Vitest coverage, the e2e scaffold test and the production build (`npm run build`), with a coverage summary and the `frontend-coverage` artifact |
| Tests → Backend (`tests.yml`) | yes | `composer validate`, Pint on changed PHP files (`--diff=origin/main`), PHPUnit on MySQL 8.4 with pcov line coverage, summary and `backend-coverage` artifact |
| Tests → E2E (shard i/N) (`tests.yml`) | no (informational; `E2E` is the gate) | Playwright features against the real app on MySQL, one job per shard (`tests/e2e/README.md`) |
| Tests → E2E (`tests.yml`) | yes | Merges the shard reports into the `playwright-report` artifact and fails if any shard failed |
| Tests → Backend (draft) (`tests.yml`) | no (drafts only) | The pull request steps of Backend: `composer validate`, Larastan, Pint on changed PHP files, PHPUnit on MySQL 8.4 |
| Tests → Pick draft e2e specs (`tests.yml`) | no (drafts only) | Tests the picker, then lists the changed specs and the folders `tests/e2e/draft-map.json` maps to changed paths |
| Tests → E2E (draft) (`tests.yml`) | no (drafts only) | Playwright on the picked specs in one job; skipped when nothing was picked |
| PR checklist | yes | `Closes #`, Docs, AI used, Backlog lines; no AI attribution; a `feat` PR changes a file under `tests/e2e/features/` or says `E2E: none — <reason>`; each Backlog criterion has a tagged e2e test or a per-criterion exception (see below) |
| Issue checklist | comments | Required sections and lines on new issues |
| PR size / File length | above the fail limit | Counted changed lines; code files growing past the limit |
| Standards approval | yes | A Standards owner approved the latest commit when Standards files changed |
| Dependency check | no (warns) | Lists new direct dependencies for the reviewer |
| Migration order | yes | New migrations sort after the default branch's |
| Script and hook tests | yes | The governance scripts and the guard hook still work |
| Glossary terms | yes | No `GLOSSARY.md` term appears twice, which its union merge can cause (also runs on `main`) |

**Feature PRs bring their e2e.** A PR whose title starts with `feat` (`feat(pos): ...`) must change at
least one file under `tests/e2e/features/` (scaffold a folder with `npm run e2e:new -- <NN-feature>`:
one folder per feature, one file per step, see `tests/e2e/README.md`), or carry an `E2E: none — <reason>`
line in the checklist. The *PR checklist* check enforces it from the PR's changed files; other PR types
may leave the `E2E:` line out, and PRs opened before the rule's start date (`e2e_rule.rule_start`) are
not failed.

**Each acceptance criterion has its e2e test.** Any PR (whatever its type) whose `Backlog:` line names
criteria needs, per criterion, a test under `tests/e2e/features/` tagged `@<ID>-AC-<n>`
(`{ tag: '@REQ-002-AC-05' }`; it may come from an earlier PR, `fixme`/`skip` tests do not count) or an
exception with a reason on the `E2E:` line (`E2E: AC-07 none — data migration`). The *PR checklist*
reads the tags from the PR's checkout (`e2e_rule.ac_tags`); the `E2E` check runs them; the reviewer
judges whether the test really proves the criterion. CI does not deploy; Coolify deploys every push to `main` (ADR 0003, `docs/deployment.md`).

All limits and lists live in `.github/governance.json` (a Standards file).

## Development tips

- Set `tax_rate=0` on `Product::create` in tests so tax doesn't change `grand_total`.
- Run `php artisan migrate` when a newer module has no tables yet.
- More gotchas and test conventions: [`docs/agents/project-guide.md`](docs/agents/project-guide.md).

## Reporting bugs and requesting features

Open an issue with the **Bug** or **Feature** template. Features start from a requirement file in
`backlog/` ([`backlog/README.md`](backlog/README.md)).
