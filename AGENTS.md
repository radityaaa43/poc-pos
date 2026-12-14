# AGENTS.md

Rules for everyone changing this repo: developers and AI agents (Claude Code, Codex, Cursor, ...).
Where an agent's defaults conflict with this file, this file wins. Kept to about one page: the why,
the ownership table and the full parallel-work rules are in [`CONTRIBUTING.md`](CONTRIBUTING.md).

These gates are firm: issue → branch → PR, an end-to-end test per acceptance criterion, CI green, and
docs that match the code.
Everything else is a default. When a change redesigns a flow, rewrite or delete the tests, glossary
terms and docs it makes obsolete in the same PR.

- Run the app and set up the environment: [`README.md`](README.md) · project detail (inventory
  model, gotchas, test conventions, API abilities): [`docs/agents/project-guide.md`](docs/agents/project-guide.md)
- How code is written: [`CODING_STANDARDS.md`](CODING_STANDARDS.md) · how PRs are reviewed: [`REVIEW.md`](REVIEW.md)
- Domain vocabulary: [`GLOSSARY.md`](GLOSSARY.md) · decisions: [`docs/adr/`](docs/adr/)

## Workflow: issue → branch → test → review → PR

Nothing goes directly to `main`. Workflow skills come from
[mattpocock/skills](https://github.com/mattpocock/skills) (setup: `README.md` → Agent setup).

| Step | Do | Skill |
|---|---|---|
| 1. Align | Business / PM: get the requirement unambiguous before writing anything | `/grill-with-docs` |
| 2. Issue | Business / PM: publish the spec (PRD) as an issue; split it into tickets | `/to-spec`, `/to-tickets` |
| 2b. Plan | Tech Lead: technical plan on the issue, Effort, `Builder:`, then `ready-for-*` | `superpowers:writing-plans` |
| 3. Branch | `git switch main && git pull && git switch -c <type>/<issue>-<slug>` | — |
| 4. Build | Test-first, in thin vertical slices | `/implement` → `/tdd` |
| 5. Verify | Fast static checks locally; PHPUnit and e2e run **only on CI**; no manual test, no screenshots | — |
| 6. Review | Self code review of the diff against the issue, the standards and `REVIEW.md`; only on a ticket with Expected size L or larger | `/code-review` |
| 7. PR | A PR that closes the issue, with an e2e test per criterion, docs, and green CI | `/pr` |
| 8. Retro | After a build, above all one that went sideways: change the environment (checks, standards, steering files, tooling), not the code. A human types it, in the session it looks back on | `/retro` |

For a `ready-for-agent` issue, `/ship-issue <n>` runs steps 3–7 in order.

On-ramps onto this flow: `/triage` for issues someone else raised (never for tickets `/to-tickets`
made: they are already agent-ready), `/diagnosing-bugs` for a hard bug, and `/wayfinder` for an
effort too big for one session (it hands off at step 2, `/to-spec`, never straight to `/implement`).

Four roles carry an issue across the project board (Backlog → Planning → Todo → In progress →
Review → Done): **Business / PM** (steps 1–2), **Tech Lead** (step 2b, the only review of every
developer PR, high risk included, and the `Tech Lead review` status on VERIFIED; runs the board), **Developer**
(steps 3–7, including the business check on the PR and arming auto-merge) and the
**maintainer** (decides, owns the Standards, overrules). There is no verifier role since 2026-11-30. The board is the channel between them: a card move is the hand-off.
Columns, Definition of Ready and Effort: [`docs/agents/issue-tracker.md` → Board and roles](docs/agents/issue-tracker.md#board-and-roles).
Flow rules (developers pull their own work, column limits, finish before starting): [`docs/agents/handoff.md` → 0](docs/agents/handoff.md#0-flow-rules-pull-limits-priorities).

Optional helpers inside a step (they never replace one): `superpowers:brainstorming` in step 1 for
large features, `superpowers:writing-plans` in step 4 for multi-step issues, `ponytail-review` in
step 6 after `/code-review`. Default style is `ponytail`: the smallest change that solves the
issue, stdlib and native features before new libraries.

### Issues

- Title: `<type>(<scope>): <summary>`, the same shape as commits, `<type>` ∈ `feat fix refactor docs
  test chore ci` (no `perf`); the type becomes the branch type
  ([`docs/agents/issue-tracker.md`](docs/agents/issue-tracker.md) → Conventions).
- Sections: Background, **What good looks like**, Scope (checklist), and the checkable criteria
  (incl. the tests that must pass) under a heading written exactly `## Business acceptance criteria`
  (features) or `## Done when` (bugs); CI's *Issue checklist* accepts no other spelling, such as
  `Done-when`, and reruns on every edit. One issue = one independently reviewable change. Exactly one
  `module:*` label (modules and owners: [`CONTRIBUTING.md` → Ownership](CONTRIBUTING.md#ownership)).
- Requirements come from the backlog/ folder in this repo: one file per requirement, backlog/REQ-<n>-<slug>.md, with AC-<n> acceptance criteria. Issues and PRs carry a `Backlog:` line (IDs and
  acceptance-criteria tags, or `none — <reason>`; CI checks the format). A `Backlog:` line that names
  a REQ needs each criterion tagged with the AC it covers (`- [ ] [AC-01] ...`); work that builds no AC
  of the REQ (a success metric, a follow-up) says `Backlog: none — builds REQ-<n> <what>`. When the backlog
  disagrees with the code, the design or the issue, stop and ask the requester; never pick a side.
- New issues start `needs-triage`; developers only pick up `ready-for-agent`. Only the Tech Lead (when
  the plan is on the issue) or the maintainer sets `ready-for-*`; no other agent does it on its own.
- **Humans steer, agents ask.** An agent never fills in *What good looks like* itself: it interviews
  the requester (`/grill-with-docs`, one question at a time) and records the answers to: (1) who uses
  it, and when; (2) what they do and see when it works; (3) the source of truth and who agreed it;
  (4) unusual cases and errors, and what the user sees; (5) where the data comes from. Anything
  unanswered stays `?` and the issue gets `needs-info`. The acceptance criteria are derived from the answers.
  While the maintainer delegates ([`docs/agents/issue-tracker.md` → Delegation](docs/agents/issue-tracker.md#delegation)),
  Business / PM is the requester for business questions and the Tech Lead for technical ones.

### Branches, commits, PRs

- Branch `<type>/<issue>-<slug>`, `<type>` ∈ `feat fix refactor docs test chore`. One branch per issue.
- **Bugs**: reproduce first with a failing test (`/diagnosing-bugs`), then fix. The fix must not
  edit or weaken that test; if the test itself is wrong, say why in the PR.
- **UI work** (maintainer, 2026-11-29): no manual test and no screenshots. Each criterion a user can
  see has a Playwright test that asserts it on screen, its wording word for word, on its main path and
  its failure path. CI runs the whole suite on the PR.
- **Commits**: [Conventional Commits](https://www.conventionalcommits.org/) (`feat(scope): ...`),
  body explains *why*, ends with `Refs #<issue>`. No AI attribution: no `Co-Authored-By` trailer for
  an agent, no "Generated with ..." footer. Instead, issues and PRs say on their **AI used** line
  which agent, model and effort level did the work: `<agent>, <model>, effort <level>` per agent,
  joined by `;` (level `low`…`max`, or `unknown`), or `none`. CI checks the format.
- **PRs** follow `.github/pull_request_template.md`: `Closes #<n>` per finished issue, one per line
  (`Refs` closes nothing), the evidence per criterion, and the docs updated. CI's *PR checklist* enforces it.
  The developer posts the business check on the PR and moves the card to Review; the Tech Lead
  reviews it in full (maintainer, 2026-11-30). While every session shares one GitHub
  login, the Tech Lead's checklist posted as a PR comment is the approval. On VERIFIED the developer
  marks the PR ready and arms auto-merge (`gh pr merge <n> --auto --squash`); GitHub merges once
  every required check is green. An Owner may merge their own `chore`, `docs`, `ci`, `test` PR
  once CI is green; every other PR needs another reviewer's approval.
  Never push to `main` or force-push a reviewed branch. After any
  post-review change, wait for green CI again.
- **Draft first**: open every PR as a draft. A draft runs only a light set (backend tests and picked e2e specs,
  `tests/e2e/README.md` → In CI), so the Tech Lead's review and its fixes cost no full CI run. Mark the PR ready
  (`gh pr ready`) once the review is VERIFIED; Tests then runs in full once for that head.
- **E2E scope** (maintainer, 2026-11-30): the developer writes only the Playwright scenarios of the feature
  it builds (the rows of its plan's test plan) and never runs e2e locally, not one spec and not the suite;
  GitHub CI runs the whole suite. Other features' specs change only where the change breaks them, and the PR
  says so.
- **E2E**: a `feat` PR adds or updates its feature's e2e folder (`npm run e2e:new -- <NN-feature>`;
  one folder per feature, one file per step; see `tests/e2e/README.md`) or says
  `E2E: none — <reason>` (only for docs, governance and pure refactors; every feature or flow change,
  backend-only included, has e2e). Every PR whose `Backlog:` line names criteria has, per criterion, an e2e
  test tagged `@REQ-<n>-AC-<n>` (a ticket's own rules: `@BR-<n>`) or `E2E: AC-<n> none — <reason>`. CI's
  *PR checklist* enforces both. `none` is only for a criterion no screen shows (a migration, a job, a
  calculation behind the screen), and its reason names the PHPUnit or Vitest test that proves it; a
  role or data the e2e seed lacks is added to the seed, never a reason.
- **Standards files** (`AGENTS.md`, `CLAUDE.md`, `CODING_STANDARDS.md`, `REVIEW.md`,
  `CONTRIBUTING.md`, `.agents/skills/`, `.claude/`, `.github/`) need a Standards owner's
  (`@radityaaa43`) approval on the latest commit; CI's *Standards approval* enforces it.
  Change a standard in its own issue, never inside an unrelated PR.

### Working in parallel

- Finish or hand back your assigned issues before claiming more (`gh issue list --assignee @me`;
  agents check their human's). Exception: tickets the Tech Lead rated Effort `low` may run in
  parallel, up to three, when they touch different files. Claim before starting (`gh issue edit <n> --add-assignee @me`); never
  start on someone else's issue.
- One short-lived PR per issue: aim under 1500 counted lines (tests count). Over 2000 the PR size
  check warns, and the PR still merges without a second approval (maintainer, 2026-11-29); over 3000
  CI fails unless an Owner adds `large-pr`, and the guard hook refuses the merge. Code files stay under 1000 lines. No drive-by
  refactors, renames or reformatting outside the issue.
- Sync with `main` daily and before the PR: `git fetch && git rebase origin/main`
  on your own unreviewed branch (`--force-with-lease` is fine); after review, merge it in instead.
- Files in `file_length.ratchet` (`.github/governance.json`) may only shrink; CI fails a PR that grows them.
- Hotspot files (`routes/web.php`, `routes/web/*.php`, `routes/api.php`, `resources/js/Utils/Menu.jsx`, `database/seeders/PermissionSeeder.php`, `database/seeders/RoleSeeder.php`, `resources/js/i18n/locales/en.json`, `resources/js/i18n/locales/id.json`, `lang/`, `ARCHITECTURE.md`): append rather than reorder, and name them in the PR.
- Dashboard routes: append to your module's file in `routes/web/`, not to `routes/web.php` (a new
  module adds a file and its `require` there).
- `GLOSSARY.md` and e2e `COVERAGE.md` merge with `union` (`.gitattributes`): add rows, and never let
  two tickets edit the same row at once, because both versions are kept.
- Migrations: if `main` has a newer one than yours, rename yours to a fresh
  timestamp before merging. Never rename or edit a merged migration.
- Lockfiles: never hand-edit conflicts; take the default branch's, re-run the package manager.
- Needs an unmerged PR? Write `Blocked by #<n>` in the issue and branch after it merges.

## Verify: fast checks locally, the tests in CI

**PHPUnit and e2e are not run during development** (maintainer, 2026-11-26; e2e, not even a new spec,
2026-11-29). The developer writes the e2e scenarios the plan's test plan lists, one per acceptance
criterion, business rule and behavioural technical criterion, then pushes the branch and lets GitHub
CI run them. Every PR passes through the same full suites, which saves the local
machine's CPU and memory. Locally, run only the fast checks:

```bash
# laravel
vendor/bin/pint --test --diff=main
composer analyse
# frontend
npm test
npm run build
```

CI runs PHPUnit (SQLite and MySQL 8.4) and the full e2e regression suite (Playwright;
`tests/e2e/README.md`) on every PR. A red run is fixed and pushed again.

- **CI is the gate.** Merge only with CI green; GitHub auto-merge waits for it. The CI run is
  the evidence for PHPUnit and e2e.
- **No manual test** (maintainer, 2026-11-29). Neither the developer nor the Tech Lead walks the app by
  hand or takes screenshots: the e2e test per criterion is the proof, and the Tech Lead reads it next to
  CI's result.
- **Tests for what the change touches**, derived from the acceptance criteria: add tests for new behavior, update
  them for changed behavior, delete them for removed behavior. No behavior change → no new tests,
  and the PR says so.
- **Unrelated failure**: open the log, re-run once; if it fails again, check the default branch. If it
  fails there too, link or open an issue and note it in the PR. Never a quiet skip; every skip
  needs a reason.
- Stop any servers you started for testing.

## Documentation: leave the repo workable for the next person

Anyone must be able to pick up any area from the repo alone, without a chat log or agent memory.

- Update in the **same PR** every doc the change makes stale (`README.md`, `GLOSSARY.md`,
  `docs/adr/`, the Standards files, ...). The PR's **Docs** line names them, or `n/a — <reason>`.
- A user-visible change (feature, fix, behaviour change) adds `changelog.d/<issue>-<slug>.md` and names
  it on the Docs line; never edit `CHANGELOG.md` in a feature PR. Format: `changelog.d/README.md`.
- New env var, script, service or dependency → document setup where the next person looks
  (usually `README.md`) and add it to the `*.example` env file.
- Non-obvious code (a workaround, an external constraint) gets a short *why* comment.
- **Same mistake twice → write it down.** When an agent repeats a mistake or a review finding keeps
  coming back, add the rule here, to `CODING_STANDARDS.md`, or to `REVIEW.md` (a Standards change).
  `/retro` (step 8) finds these; a mechanical mistake gets an automated check, a judgement call a rule.

## Never

In Claude Code, `.claude/hooks/guard.py` enforces these (it blocks the edit or command, or asks
first) and `.claude/settings.json` denies reads of secret files. Other agents and humans aren't
covered by the hook; review and CI still apply.

- Commit secrets: `.env*` (except `*.example`), keys and certificates (`*.pem`, `*.key`; keep them outside the repo, `secrets/` is ignored), credentials files,
  database dumps (`*.sql`, `*.sql.gz`, `*.dump`).
- Edit `storage/`: Runtime logs and uploads; may hold customer data. Never edit or commit by hand.
- Edit `public/build/`: Vite build output; regenerate with npm run build, never edit.
- Edit a migration that is already on the default branch (add a new one instead): `database/migrations/`.
- Put secrets or personal data in issues, PRs, commits, logs, test fixtures, or prompts to
  external services.
- Run destructive operations (database resets, deleting volumes or cloud resources) anywhere but
  your own local environment.
- Add dependencies or change infrastructure outside the issue's scope without approval.

## Project rules

Detail and the reasons: [`docs/agents/project-guide.md`](docs/agents/project-guide.md).

- Local PHP and MySQL run on the host (Laragon, PHP 8.4, MySQL 8.4; setup: `README.md` → Local setup).
  Dev, checks, e2e and review apps use no containers.
- Stock: `product_warehouse.stock` is operational; update `products.stock` in the same
  `DB::transaction`, with `lockForUpdate()` on the affected rows.
- Never run the demo seeder (`DemoSeeder`, `seed:demo`) against production; it rebuilds demo data.
- npm only, with the committed `package-lock.json`; no other lockfiles.
- Tests run on in-memory SQLite: no MySQL-only features; set `tax_rate=0` on test products.
- Keep Sanctum abilities and Spatie permissions aligned when changing API authorization; API tests
  need explicit token abilities (`Sanctum::actingAs($user, ['*'])`).

## Language

Everything in the repo or on the issue tracker (code, comments, docs, issues, PRs, commits) is in
English, except requirement files in `backlog/`, which may be in Indonesian. Domain terms stay as
defined in `GLOSSARY.md`.

## Agent skills

### Issue tracker

GitHub Issues on `radityaaa43/poc-pos` via `gh`. See `docs/agents/issue-tracker.md`.

### Triage labels

`needs-triage`, `needs-info`, `ready-for-agent`, `ready-for-human`, `wontfix`. See `docs/agents/triage-labels.md`.

### Domain docs

Single context: `GLOSSARY.md` and `docs/adr/`. See `docs/agents/domain.md`.

### Repo skills

In-repo skills live in `.agents/skills/` (list: `.agents/skills/README.md`). They run inside a
workflow step and never replace one.
