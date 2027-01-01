# REVIEW.md

How PRs are reviewed, by bots, `/code-review`, other agents and humans alike. The point is the same
first-pass review on every PR, so the human reviewer can spend their time on judgment calls.

## Review against

1. **The issue**: does the diff do what *What good looks like* and Done-when ask, no more and no
   less? Something requested but missing is a finding. So is unrequested scope.
2. **The backlog**, when the PR's `Backlog:` line names IDs: re-read those items in
   the backlog/ folder in this repo: one file per requirement, backlog/REQ-<n>-<slug>.md, with AC-<n> acceptance criteria and name the date you read them. A criterion listed but not met is 🔴. A
   criterion that disagrees with the issue, the code or the design is not fixed in review: ask the
   requester to clarify. Each criterion's `@REQ-<n>-AC-<n>` e2e test must really prove it (CI only
   sees the tag); a per-criterion `E2E: ... none` exception names the PHPUnit or Vitest test that does.
   E2E is only for critical flows (`tests/e2e/critical.json`, AGENTS.md): a new spec outside them is a
   finding, and so is a critical flow changed without one.
3. [`CODING_STANDARDS.md`](CODING_STANDARDS.md) and the skills it links.
4. [`AGENTS.md`](AGENTS.md): tests for changed behavior, docs in the same PR, Never rules.
5. [`GLOSSARY.md`](GLOSSARY.md) for names. Decisions already in `docs/adr/` or settled in the issue
   are not re-litigated in review.

6. **Acceptance and evidence**: the PR's `## Evidence` table has a row with proof for every Done-when line and
   every `Backlog:` criterion, naming its tagged e2e test, or the PHPUnit or Vitest test its exception names
   (no manual test). A missing row, a row without proof, or UI text that differs from the REQ wording is 🔴.

Also check:

- **Size:** over 3000 counted lines, ask for a split instead of reviewing it, unless the
  Owner agreed to review it whole and added `large-pr`.
- **New dependencies** (CI's *Dependency check* lists them): each is real, maintained, the intended
  package (not a look-alike name) and needed by the issue.
- **Access:** a list and its detail pages use the same access rule (a row a role can see, it can
  open), and an in-page link or button shows only when the role passes the target route's
  permission. Missing either is 🔴 (#759, #760).
- **Status guards:** a status check that gates a write (draft, open, pending, ...) runs on the row
  locked with `lockForUpdate()` inside the write's `DB::transaction`. A check before the
  transaction, or on an unlocked copy, lets a concurrent request slip past it; that is 🔴 (#785).
- **Design:** a UI change follows [`DESIGN.md`](DESIGN.md): colour roles, house components, the
  feedback pattern and touch targets.

## Severity

Rank findings most severe first. Each finding gives `file:line`, a concrete failure scenario
(input or state → wrong result), and a suggested fix.

| Level | Meaning | Examples |
|---|---|---|
| 🔴 **Important** | Must be fixed before merge | Bug or crash on a realistic path; security issue; secret or personal data in code, logs, fixtures; data loss; an edited applied migration or one without a rollback; missing permission check; Done-when not met; changed behavior without a test; a bug fix that edits its own failing test; stale docs |
| 🟡 **Nit** | Optional; the author decides | Naming, a clearer structure, a simpler expression, a missing *why* comment |
| 🟣 **Pre-existing** | Not caused by this PR; not blocking | A bug the diff sits next to. Suggest an issue rather than widening the PR |

- **At most 5 nits per review.** Pick the most useful and say how many more you skipped.
- When unsure whether something is Important, explain the scenario and let the human decide.
  Don't inflate a nit.

## Skip

- Lockfiles and generated files.
- Anything CI already enforces: lint/format, type and build errors, test results, the PR checklist
  fields, Standards approval.
- Style preferences that aren't in `CODING_STANDARDS.md`.
- Secret files and real personal data never appear in a diff. If one does, that's Important.

## Recurring findings

A finding that keeps coming back across PRs belongs in the rules, not in another comment. Propose
the rule for `CODING_STANDARDS.md`, `AGENTS.md` or this file in an issue (AGENTS.md →
Documentation).
