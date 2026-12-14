# Issue tracker: GitHub

Issues and specs for this repo live as GitHub issues in `radityaaa43/poc-pos`. Use the `gh` CLI for all
operations. Every change starts from an issue (`AGENTS.md`).

## Conventions

- **Create an issue**: `gh issue create --title "..." --body-file <file>` (use the templates in
  `.github/ISSUE_TEMPLATE/`; a heredoc or file for multi-line bodies). `feature.md` has *Business
  acceptance criteria* and *Technical acceptance criteria*; `bug.md` stays on *Done when*, since bugs
  carry no REQ criteria. The Issue checklist accepts either `## Business acceptance criteria` or
  `## Done when`.
- **Read an issue**: `gh issue view <number> --json number,title,body,labels,assignees,comments`.
- **List issues**: `gh issue list --state open --label <label> --json number,title,labels,assignees`.
- **Sub-issues**: `gh issue create --parent <parent> ...`, or `gh issue edit <parent> --add-sub-issue <child>`
  (newer `gh`). Without sub-issues, put `Part of #<parent>` at the top of the child body.
- **Blocking**: GitHub's native issue dependencies are the canonical edge: `gh issue create
  --blocked-by <n>,<n> ...` or `gh issue edit <child> --add-blocked-by <blocker>` (`gh` 2.94+). Also
  keep a `Blocked by #<n>` line at the top of the waiting issue's body: the board tooling reads that
  line. A ticket is unblocked when every blocker is closed.
- **Count open blockers**: `gh api repos/{owner}/{repo}/issues/<n> --jq .issue_dependencies_summary.blocked_by`
  (open blockers only; 0 means startable).
- **Comment**: `gh issue comment <number> --body "..."`
- **Labels**: `gh issue edit <number> --add-label "..."` / `--remove-label "..."`
- **Claim**: `gh issue edit <number> --add-assignee @me`
- **Close**: through the PR (`Closes #<n>`), or post the reason with `gh issue comment`, then
  `gh issue close <number>` (on an already-closed issue, `--comment` is dropped silently).

Infer the repo from `git remote -v`; `gh` does this automatically inside a clone. File issues only
into this repo, never into `mattpocock/skills`.

When a skill says "publish to the issue tracker", create a GitHub issue; when it says "fetch the
relevant ticket", read it as in **Read an issue**.

### Titles

Every issue title follows one standard, matching commits and PR titles. CI's *Issue checklist*
comments on an issue created on or after the rule's start date (`issue.title_rule_start` in
`.github/governance.json`) whose title doesn't match; older issues are skipped.

1. **Format:** `<type>(<scope>): <summary>`, the same shape as commits and PR titles.
2. **Type:** one of the branch types in `AGENTS.md`: `feat`, `fix`, `refactor`, `docs`, `test`,
   `chore`, plus `ci` for workflow changes (already used in commits). Add `!` after the scope for a
   breaking change. The issue's type becomes the branch type (`<type>/<issue>-<slug>`) and the PR
   title's type.
3. **Scope:** lowercase kebab-case, naming the area the change is about:
   - preferably the module from `CONTRIBUTING.md` → Ownership (`sales`, `dine-in`, `inventory`,
     `purchasing`, `pricing-crm`, `platform`, `whatsapp-service`)
   - otherwise a narrower area already used in the history (`pos`, `products`, `e2e`, `backlog`,
     `standards`, `governance`, `i18n`, ...)
   - Never a tenant or shop name.
4. **Summary:** plain English, lowercase first word, no full stop, under ~80 characters for the whole
   title.
   - `feat`, `refactor`, `docs`, `test`, `chore`, `ci`: what the change does, in the imperative.
     Example: `feat(sales): kitchen display for the outlet's kitchen items`.
   - `fix`: the wrong behaviour the user sees, so the title describes the bug before a fix is
     designed. Example: `fix(products): product import shows no result message`.
5. **Unusual cases:**
   - A question or decision issue uses the type of the change it will lead to. Example:
     `chore(pos): decide whether to delete the unused POS components`.
   - A PRD or umbrella issue uses `feat(<module>)`.
   - Existing **open** issues are retitled to the standard. Closed issues stay as they are.

The issue templates pre-fill the type (`feat(<scope>): ` / `fix(<scope>): `). The checker does not
enforce the lowercase first word, because acronyms such as `POS` or `QR` can start a summary.

## Pull requests as a triage surface

**PRs as a request surface: no.** _(Set to `yes` if this repo treats external PRs as feature requests; `/triage` reads this flag.)_

## Wayfinding operations

Used by `/wayfinder`. The **map** is one issue labelled `wayfinder:map` (Notes / Decisions so far /
Fog); its tickets are sub-issues labelled `wayfinder:<type>` (`research`, `prototype`, `grilling`,
`task`), linked by the blocking edges above.

- **Frontier**: the map's open sub-issues with no assignee and no open blocker, in map order; the
  first wins: `gh api --paginate repos/{owner}/{repo}/issues/<map>/sub_issues --jq '.[] | select(.state
  == "open" and (.assignees | length) == 0 and .issue_dependencies_summary.blocked_by == 0) | "#\(.number) \(.title)"'`.
- **Claim**: `gh issue edit <n> --add-assignee @me`, the session's first write.
- **Resolve**: `gh issue comment <n> --body "<answer>"`, `gh issue close <n>`, then add a gist and
  link under the map's `## Decisions so far`.

## Board and roles

All open issues live on the project board
[poc-pos](https://github.com/users/radityaaa43/projects/1), linked to this repo. Each card has a
**Status** and an **Effort**. Five roles move the cards, and a role can be a person or an agent
session. Until a role is staffed, the maintainer names who covers it.

### Delegation

Since 2026-11-25 the maintainer delegates day-to-day decisions by track:

- **Business / PM decides the business track**: scope, behaviour, edge cases, acceptance criteria,
  priorities and backlog item status. It acts as the requester for *What good looks like*, records
  each decision with its date and "Business/PM, delegated by the maintainer", and merges `docs` PRs
  that only touch `backlog/`.
- **The Tech Lead decides the technical track**: architecture, database, implementation, skills and
  tooling, and the review of every developer PR (maintainer, 2026-11-30).
- **The Tech Lead also decides whether a ticket is done, and runs the flow**: the only review of every
  PR, high risk included; keeps the board and its limits, and writes the flow report. The
  `verifier` and `verifier2` roles are retired, and developers arm GitHub auto-merge after a
  VERIFIED verdict (maintainer, 2026-11-30).
- **Still the maintainer's call**: irreversible or outward-facing actions outside the repo
  (production data, deploys, paid services, credentials, legal), and weakening a CI gate or a Never
  rule. The maintainer can overrule any decision.

When a question spans both tracks, Business / PM and the Tech Lead agree it between them and record
it on the issue.

| Role | Does |
|---|---|
| **Maintainer** (`@radityaaa43`) | Makes business decisions (through Business/PM), is the Standards owner, can overrule any role or card |
| **Business / PM** | Analyses requests and interviews the maintainer, writes `backlog/REQ-*`, the PRD issue and its tickets as sub-issues, answers business questions raised on PRs, fills in *Delivered by* ([`handoff.md` → 4](handoff.md#4-business-track-business--pm)) |
| **Tech Lead** | Writes the technical plan (architecture, database and migrations, backend, frontend, risks), sets Effort, picks the developer, keeps parallel work from colliding, reviews every developer PR in full (the only review) and posts the `Tech Lead review` status on VERIFIED, keeps the board and its limits, is the only session that polls GitHub, writes the daily flow report ([`handoff.md` → 5](handoff.md#5-flow-track-tech-lead)) |
| **Developer** | Builds a planned ticket test-first, does the business check on the PR, opens it as a draft, fixes review findings and arms auto-merge once VERIFIED |

| Status | Owner | A card moves on when | Moved by |
|---|---|---|---|
| **Backlog** | Business / PM | It meets the business Definition of Ready (below) | Business / PM → Planning |
| **Planning** | Tech Lead | The plan is a comment on the issue, Effort is set, the plan names the developer, and `ready-for-agent` (or `ready-for-human`) is set | Tech Lead → Todo |
| **Todo** | Developer | The developer starts on a branch | Developer → In progress |
| **In progress** | Developer | A draft PR with `Closes #<n>` is open, with its Evidence and the developer's business checklist | Developer → Review |
| **Review** | Tech Lead | The Tech Lead reviews in full in one Requirement & AC checklist, each criterion read against its tagged e2e test or the test its exception names; the `Tech Lead review` status is posted on the head commit and CI is green. On a failed check the card goes back to In progress | GitHub auto-merge, armed by the developer |
| **Done** | Tech Lead | — | The *Item closed* workflow; the Tech Lead checks it, once the review passed and the PR is merged ([`handoff.md`](handoff.md) → 3) |

New issues land in Backlog. Dependencies stay as native blocked-by links (with their `Blocked by
#<n>` line) and sub-issues; there is no Blocked column.

**Business Definition of Ready.** *What good looks like* holds the requester's answers with no `?`
left; exactly one `module:*` label; every item under `## Business acceptance criteria` is tagged with its criterion (or
`Backlog: none — <reason>`); the REQ item is on `main` with Status `ready`.

**Technical plan.** A comment on the issue before coding, sized to the ticket: what changes in the
database, backend and frontend, the files and hotspot files touched, migration order, risks, and the
tests per criterion, ending with `Builder: <developer>` (e.g. `Builder: dev1`). Large decisions also
get an ADR in `docs/adr/`. The exact formats for the plan and the assignment, the
developer's delivery with evidence and business check, and the Tech Lead's review checklist are in
[`handoff.md`](handoff.md).

**One GitHub login.** While every session uses the same account, the assignee can't tell developers
apart and GitHub refuses a self-requested review. So the `Builder:` line in the plan names who builds
it (the assignee still marks the issue as claimed), review is requested by moving the card to
Review, and the Tech Lead's checklist posted with `gh pr comment` is its approval (`CONTRIBUTING.md` → Single
maintainer). Drop this once each role has its own account.

**Worktrees.** A developer works in their own git worktree with its own `composer install` and
`npm ci`, and runs PHP in it. E2e for a second worktree: `tests/e2e/README.md` → *Several worktrees at
once*.

**Effort.** The Tech Lead sets the Effort field (`low`, `medium`, `high`, `xhigh`, `max`, the same
scale as the `AI used` line). A developer works on one ticket at a time, except that tickets whose
Effort is `low` may run in parallel, up to three at once, as long as they don't touch the same
files.

**Moving a card**: `gh project item-list 1 --owner radityaaa43 --format json` gives the item IDs, then
`gh project item-edit --project-id PVT_kwHOA9U6R84BtLzZ --id <item> --field-id
PVTSSF_lAHOA9U6R84BtLzZzhrWdvw --single-select-option-id <option>`. Status options: Backlog
`92c46c55`, Planning `a8b028cf`, Todo `bcf512e5`, In progress `beac7de7`, Review `d3a2e75a`,
Done `ba2a9002`. Effort is field `PVTSSF_lAHOA9U6R84BtLzZzhrWmx4`, options low `925e9424`, medium
`d05ec75c`, high `6ccd014c`, xhigh `1cfdc60d`, max `98931aeb`. `gh` needs the `project` scope
(`gh auth refresh -s project`).
