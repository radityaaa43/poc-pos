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

## Board

All open issues live on the project board
[poc-pos](https://github.com/users/radityaaa43/projects/1), linked to this repo. Each card has a
**Status** and an **Effort**, for overview only: no role owns a column. New issues land in Backlog, and the
*Item closed* workflow moves a card to Done. Dependencies stay as native blocked-by links (with their `Blocked by
#<n>` line) and sub-issues; there is no Blocked column.

**Ready to build.** *What good looks like* holds the requester's answers with no `?` left; exactly one
`module:*` label; every item under `## Business acceptance criteria` is tagged with its criterion (or
`Backlog: none — <reason>`); the REQ item is on `main` with Status `ready`.

**Worktrees.** Parallel work uses one git worktree per ticket, with its own `composer install` and
`npm ci`, and runs PHP in it. E2e for a second worktree: `tests/e2e/README.md` → *Several worktrees at
once*.

**Moving a card**: `gh project item-list 1 --owner radityaaa43 --format json` gives the item IDs, then
`gh project item-edit --project-id PVT_kwHOA9U6R84BtLzZ --id <item> --field-id
PVTSSF_lAHOA9U6R84BtLzZzhrWdvw --single-select-option-id <option>`. Status options: Backlog
`92c46c55`, Planning `a8b028cf`, Todo `bcf512e5`, In progress `beac7de7`, Review `d3a2e75a`,
Done `ba2a9002`. Effort is field `PVTSSF_lAHOA9U6R84BtLzZzhrWmx4`, options low `925e9424`, medium
`d05ec75c`, high `6ccd014c`, xhigh `1cfdc60d`, max `98931aeb`. `gh` needs the `project` scope
(`gh auth refresh -s project`).
