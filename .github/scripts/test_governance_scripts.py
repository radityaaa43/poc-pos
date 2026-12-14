"""Tests for the governance scripts. Run: python3 -m unittest discover -s .github/scripts -p 'test_*.py'"""
from __future__ import annotations

import copy
import os
import sys
import unittest
from unittest import mock

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import ai_used  # noqa: E402
import backlog  # noqa: E402
import check_glossary  # noqa: E402
import check_issue_body  # noqa: E402
import check_new_dependencies as deps  # noqa: E402
import check_pr_body  # noqa: E402
import check_standards_approval as standards  # noqa: E402
import governance_config as gc  # noqa: E402
import pr_size  # noqa: E402


def cfg(**overrides):
    out = copy.deepcopy(gc.DEFAULTS)
    for dotted, value in overrides.items():
        node = out
        *parents, last = dotted.split("__")
        for key in parents:
            node = node[key]
        node[last] = value
    return out


GOOD_PR = """Closes #12

## Manual test
Logged in as admin, opened the page, saw the new column.

## Checklist
- **AI used:** Claude Code, claude-opus-5-5, effort high
- **Docs:** README.md
"""


class Config(unittest.TestCase):
    def test_match(self):
        self.assertTrue(gc.match("a/b/key.pem", "*.pem"))
        self.assertTrue(gc.match("db/migrations/001.sql", "db/migrations/"))
        self.assertFalse(gc.match("x/db/migrations/001.sql", "db/migrations/"))
        self.assertTrue(gc.match("x/fixtures/a.csv", "**/fixtures/"))
        self.assertTrue(gc.match("vendor/x.go", "**/vendor/**"))
        self.assertTrue(gc.match("./.env", ".env"))

    def test_secrets(self):
        c = cfg()
        for path in (".env", "be/.env.local", "certs/server.pem", "config/secrets/db.yml", "id_rsa"):
            self.assertTrue(gc.is_secret(path, c), path)
        for path in (".env.example", "be/.env.be.example", "README.md", "src/env.ts"):
            self.assertFalse(gc.is_secret(path, c), path)

    def test_merge_keeps_defaults(self):
        merged = gc._merge(gc.DEFAULTS, {"pr_size": {"warn": 500}})
        self.assertEqual(merged["pr_size"]["warn"], 500)
        self.assertEqual(merged["pr_size"]["fail"], 3000)

    def test_attribution(self):
        self.assertTrue(gc.has_attribution("x\n\nCo-Authored-By: Claude <noreply@anthropic.com>"))
        self.assertTrue(gc.has_attribution("🤖 Generated with [Claude Code](https://claude.com)"))
        self.assertFalse(gc.has_attribution("Co-Authored-By: Jane <jane@example.com>"))


class AiUsed(unittest.TestCase):
    def test_parse(self):
        self.assertEqual(ai_used.parse("AI used: none"), [])
        self.assertEqual(ai_used.parse("- **AI used:** Codex, gpt-x, effort low; Claude Code, m, effort max"),
                         [("Codex", "gpt-x", "low"), ("Claude Code", "m", "max")])
        self.assertIsNone(ai_used.parse("AI used: Claude"))
        self.assertIsNone(ai_used.parse("<!-- AI used: none -->"))


class PrBody(unittest.TestCase):
    def test_good(self):
        self.assertEqual(check_pr_body.problems(GOOD_PR, cfg=cfg()), [])

    def test_missing_everything(self):
        found = check_pr_body.problems("## Manual test\n<!-- hint -->\n", cfg=cfg())
        self.assertEqual(len(found), 4)

    def test_repo_config_drops_manual_test(self):
        # The maintainer dropped manual tests on 2026-11-29; the repo config overrides the default.
        repo = gc.load(os.path.join(os.path.dirname(__file__), "..", ".."))
        self.assertFalse(repo["pr"]["require_manual_test"])
        body = GOOD_PR.split("## Manual test")[0] + "## Checklist" + GOOD_PR.split("## Checklist")[1]
        self.assertNotIn("Manual test", body)
        found = check_pr_body.problems(body, cfg=repo)
        self.assertEqual([p for p in found if "Manual test" in p], [])

    def test_refs_does_not_close(self):
        self.assertTrue(check_pr_body.problems(GOOD_PR.replace("Closes", "Refs"), cfg=cfg()))

    def test_docs_line_may_name_a_fragment(self):
        body = GOOD_PR.replace("README.md", "changelog.d/12-new-column.md")
        self.assertEqual(check_pr_body.problems(body, cfg=cfg()), [])

    def test_missing_docs_line_still_fails(self):
        found = check_pr_body.problems(GOOD_PR.replace("- **Docs:** README.md\n", ""), cfg=cfg())
        self.assertEqual(len(found), 1)
        self.assertIn("Docs", found[0])

    def test_attribution_fails(self):
        body = GOOD_PR + "\n🤖 Generated with [Claude Code](https://claude.com/claude-code)\n"
        self.assertTrue(any("attribution" in p for p in check_pr_body.problems(body, cfg=cfg())))

    def test_ai_used_rule_start(self):
        body = GOOD_PR.replace("Claude Code, claude-opus-5-5, effort high", "x")
        c = cfg(ai_used__rule_start="2030-01-01")
        self.assertEqual(check_pr_body.problems(body, "2029-12-31T00:00:00Z", cfg=c), [])
        self.assertTrue(check_pr_body.problems(body, "2030-01-02T00:00:00Z", cfg=c))

    def test_backlog(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True)
        self.assertTrue(check_pr_body.problems(GOOD_PR, cfg=c))
        self.assertEqual(check_pr_body.problems(GOOD_PR + "- Backlog: PROJ-12 AC-01\n", cfg=c), [])
        self.assertEqual(check_pr_body.problems(GOOD_PR + "- Backlog: none — CI fix\n", cfg=c), [])
        self.assertIsNone(backlog.pr_problem("Backlog: PROJ-1", cfg(backlog__enabled=True)))

    def test_backlog_id_without_ac_says_how_to_fix(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True)
        found = check_pr_body.problems(GOOD_PR + "- Backlog: PROJ-12 success metric\n", cfg=c)
        self.assertEqual(len(found), 1)
        self.assertIn("but no acceptance criterion", found[0])
        self.assertIn("`Backlog: none — <reason>`", found[0])
        fixed = GOOD_PR + "- Backlog: none — builds PROJ-12 success metric\n"
        self.assertEqual(check_pr_body.problems(fixed, cfg=c), [])

    def test_e2e_rule(self):
        c = cfg(e2e_rule__enabled=True, e2e_rule__paths=["tests/e2e/features/"])
        feat, spec = "feat(pos): hold orders", "tests/e2e/features/03-hold/01-hold.spec.js"
        self.assertEqual(check_pr_body.problems(GOOD_PR, cfg=c, title=feat, files=[spec]), [])
        self.assertEqual(check_pr_body.problems(GOOD_PR + "- **E2E:** none — API only\n", cfg=c, title=feat), [])
        found = check_pr_body.problems(GOOD_PR, cfg=c, title=feat, files=["app/Foo.php"])
        self.assertEqual(len(found), 1)
        self.assertIn("npm run e2e:new", found[0])
        self.assertTrue(check_pr_body.problems(GOOD_PR, cfg=c, title="feat!: x"))
        self.assertTrue(check_pr_body.problems(GOOD_PR + "- **E2E:** none\n", cfg=c, title=feat))
        for title in ("fix(pos): x", "chore: x", "feature: x", ""):
            self.assertEqual(check_pr_body.problems(GOOD_PR, cfg=c, title=title), [], title)

    def test_e2e_rule_start_and_off(self):
        on = cfg(e2e_rule__enabled=True, e2e_rule__rule_start="2030-01-01")
        self.assertEqual(check_pr_body.problems(GOOD_PR, "2029-12-31T00:00:00Z", on, title="feat: x"), [])
        self.assertTrue(check_pr_body.problems(GOOD_PR, "2030-01-02T00:00:00Z", on, title="feat: x"))
        self.assertEqual(check_pr_body.problems(GOOD_PR, cfg=cfg(), title="feat: x"), [])

    def test_ac_tags_count_only_in_critical_folders(self):
        import json
        import tempfile
        from pathlib import Path
        with tempfile.TemporaryDirectory() as tmp:
            root = Path(tmp)
            (root / "tests/e2e").mkdir(parents=True)
            (root / "tests/e2e/critical.json").write_text(json.dumps(["21-pos-checkout-cash"]))
            for folder in ("21-pos-checkout-cash", "70-sales-report"):
                (root / "tests/e2e/features" / folder).mkdir(parents=True)
                (root / "tests/e2e/features" / folder / "01-x.spec.js").write_text(folder)
            specs = check_pr_body.critical_specs(root, ["tests/e2e/features/"])
        self.assertEqual(list(specs.values()), ["21-pos-checkout-cash"])

    def test_ac_tags(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True, backlog__id_regex=r"\bREQ-\d+\b",
                e2e_rule__enabled=True, e2e_rule__ac_tags=True)
        body = GOOD_PR + "- **Backlog:** REQ-002 AC-5, AC-07\n"
        tagged = {"a.spec.js": "test('receive 2 kg', { tag: ['@REQ-002-AC-05', '@REQ-002-AC-07'] }, async () => {});"}
        self.assertEqual(check_pr_body.problems(body, cfg=c, specs=tagged), [])
        in_title = {"a.spec.js": "test.describe('po @REQ-002-AC-05', () => { test(`x @REQ-002-AC-7`, f); });"}
        self.assertEqual(check_pr_body.problems(body, cfg=c, specs=in_title), [])
        excepted = body + "- **E2E:** AC-07 none — data migration; REQ-002 AC-05 none — API only\n"
        self.assertEqual(check_pr_body.problems(excepted, cfg=c, specs={}), [])
        found = check_pr_body.problems(body, cfg=c, specs={"a.spec.js": "test('x', { tag: '@REQ-002-AC-05' }, f);"})
        self.assertEqual(len(found), 1)
        self.assertIn("No e2e test proves REQ-002 AC-07: tag a test", found[0])
        parked = {"a.spec.js": "test.fixme('x', { tag: '@REQ-002-AC-05' }, f); test.skip('y @REQ-002-AC-07', f);"}
        self.assertTrue(check_pr_body.problems(body, cfg=c, specs=parked))
        other_req = {"a.spec.js": "test('x', { tag: ['@REQ-003-AC-05', '@REQ-003-AC-07'] }, f);"}
        self.assertTrue(check_pr_body.problems(body, cfg=c, specs=other_req))
        self.assertTrue(check_pr_body.problems(body + "- **E2E:** none — later\n", cfg=c, specs={}))
        none = GOOD_PR + "- **Backlog:** none — CI fix\n"
        self.assertEqual(check_pr_body.problems(none, cfg=c, specs={}), [])
        dated = cfg(backlog__enabled=True, e2e_rule__ac_tags=True, e2e_rule__rule_start="2030-01-01")
        self.assertEqual(check_pr_body.problems(body, "2029-12-31", dated, specs={}), [])
        self.assertEqual(check_pr_body.problems(body, cfg=cfg(backlog__enabled=True), specs={}), [])

    def test_feat_pr_with_per_ac_exception_needs_no_e2e_change(self):
        c = cfg(e2e_rule__enabled=True, e2e_rule__paths=["tests/e2e/features/"])
        body = GOOD_PR + "- **E2E:** AC-07 none — data migration\n"
        self.assertEqual(check_pr_body.problems(body, cfg=c, title="feat: x", files=["app/A.php"]), [])


class IssueBody(unittest.TestCase):
    def test_sections_and_ai_used(self):
        body = "AI used: none\n\n## Done when\n- [ ] the export button downloads a CSV\n"
        self.assertEqual(check_issue_body.problems(body, cfg=cfg()), [])
        empty = "AI used: none\n\n## Done when\n- [ ]\n"
        self.assertEqual(len(check_issue_body.problems(empty, cfg=cfg())), 1)

    def test_backlog_ac_tags(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True)
        body = "AI used: none\nBacklog: PROJ-7\n\n## Done when\n- [ ] works\n"
        self.assertEqual(len(check_issue_body.problems(body, cfg=c)), 1)
        self.assertEqual(check_issue_body.problems(body.replace("- [ ] works", "- [ ] [AC-01] works"), cfg=c), [])

    SECTIONS = dict(issue__required_sections=[["Business acceptance criteria", "Done when"]])

    def test_business_acceptance_heading_satisfies_required_section(self):
        body = "AI used: none\n\n## Business acceptance criteria\n- [ ] [AC-01] x\n"
        self.assertEqual(check_issue_body.problems(body, cfg=cfg(**self.SECTIONS)), [])

    def test_done_when_still_satisfies_required_section(self):
        body = "AI used: none\n\n## Done when\n- [ ] works\n"
        self.assertEqual(check_issue_body.problems(body, cfg=cfg(**self.SECTIONS)), [])

    def test_missing_both_sections_is_flagged(self):
        found = check_issue_body.problems("AI used: none\n", cfg=cfg(**self.SECTIONS))
        self.assertEqual(len(found), 1)
        self.assertIn("## Business acceptance criteria", found[0])
        self.assertIn("## Done when", found[0])

    def test_hyphenated_heading_still_fails_and_the_message_says_why(self):
        # 2026-11-28: AGENTS.md said "Done-when" and tickets used `## Done-when`; the rule stays.
        found = check_issue_body.problems("AI used: none\n\n## Done-when\n- [ ] works\n", cfg=cfg(**self.SECTIONS))
        self.assertEqual(len(found), 1)
        self.assertIn("heading written exactly so", found[0])

    def test_backlog_message_names_the_section_and_the_none_route(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True, **self.SECTIONS)
        body = "AI used: none\nBacklog: PROJ-7 success metric\n\n## Business acceptance criteria\n- [ ] [BR-1] x\n"
        found = check_issue_body.problems(body, cfg=c)
        self.assertEqual(len(found), 1)
        self.assertIn("`## Business acceptance criteria`", found[0])
        self.assertIn("`Backlog: none — <reason>`", found[0])
        self.assertEqual(check_issue_body.problems(body.replace("PROJ-7 success", "none — builds PROJ-7 success"), cfg=c), [])

    def test_backlog_ac_tags_read_from_business_section(self):
        c = cfg(backlog__enabled=True, backlog__require_ac=True, **self.SECTIONS)
        body = "AI used: none\nBacklog: PROJ-7\n\n## Business acceptance criteria\n- [ ] [AC-01] x\n"
        self.assertEqual(check_issue_body.problems(body, cfg=c), [])

    TITLE_CFG = dict(issue__title_types=["feat", "fix", "chore"], issue__title_rule_start="2026-11-25")
    TITLE_BODY = "AI used: none\n\n## Done when\n- [ ] works\n"

    def title_problems(self, title, created_at="2026-11-26"):
        return check_issue_body.problems(self.TITLE_BODY, created_at, cfg(**self.TITLE_CFG), title)

    def test_title_without_type_is_flagged(self):
        found = self.title_problems("Product import shows no result message")
        self.assertEqual(len(found), 1)
        self.assertIn("<type>(<scope>): <summary>", found[0])

    def test_typed_title_passes(self):
        self.assertEqual(self.title_problems("fix(products): product import shows no result message"), [])
        self.assertEqual(self.title_problems("feat(pos)!: x"), [])

    def test_title_rule_skips_older_issues(self):
        self.assertEqual(self.title_problems("Product import shows no result message", "2026-11-24"), [])

    def test_title_unknown_type_or_scope_flagged(self):
        self.assertEqual(len(self.title_problems("bug(pos): x")), 1)
        self.assertEqual(len(self.title_problems("fix(POS): x")), 1)


class PrSize(unittest.TestCase):
    def test_counted_lines_skips_lockfiles_and_migrations(self):
        c = cfg(protected__migrations=["db/migrations/"])
        files = [{"filename": "src/a.ts", "additions": 10, "deletions": 5},
                 {"filename": "yarn.lock", "additions": 900, "deletions": 0},
                 {"path": "db/migrations/001.sql", "additions": 50, "deletions": 0}]
        self.assertEqual(pr_size.counted_lines(files, c), 15)

    def test_verdict(self):
        c = cfg()
        self.assertEqual(pr_size.verdict(100, [], c)[0], "ok")
        self.assertEqual(pr_size.verdict(2500, [], c)[0], "warn")
        self.assertEqual(pr_size.verdict(3500, [], c)[0], "fail")
        self.assertEqual(pr_size.verdict(3500, ["large-pr"], c)[0], "warn")


class Standards(unittest.TestCase):
    def test_touched(self):
        paths = gc.DEFAULTS["standards"]["paths"]
        self.assertEqual(standards.touched(["AGENTS.md", "src/x.ts", ".github/workflows/ci.yml"], paths),
                         ["AGENTS.md", ".github/workflows/ci.yml"])

    def test_latest_review_must_approve_head(self):
        reviews = [{"user": {"login": "ken"}, "state": "APPROVED", "commit_id": "old"},
                   {"user": {"login": "ken"}, "state": "COMMENTED", "commit_id": "new"}]
        self.assertIsNone(standards.approved(reviews, ["ken"], "new"))
        reviews.append({"user": {"login": "Ken"}, "state": "APPROVED", "commit_id": "new"})
        self.assertEqual(standards.approved(reviews, ["ken"], "new"), "Ken")
        reviews.append({"user": {"login": "Ken"}, "state": "CHANGES_REQUESTED", "commit_id": "new"})
        self.assertIsNone(standards.approved(reviews, ["ken"], "new"))


class Dependencies(unittest.TestCase):
    def test_parsers(self):
        self.assertEqual(deps.parse("package.json", '{"dependencies": {"a": "1"}, "devDependencies": {"b": "2"}}'),
                         {"a", "b"})
        gomod = "module x\nrequire (\n\tgithub.com/a/b v1.0.0\n\tgithub.com/c/d v1.0.0 // indirect\n)\n"
        self.assertEqual(deps.parse("go.mod", gomod), {"github.com/a/b"})
        self.assertEqual(deps.parse("requirements.txt", "Django>=4\n# c\n-r base.txt\nrequests_oauth==1\n"),
                         {"django", "requests-oauth"})
        self.assertEqual(deps.parse("composer.json", '{"require": {"php": ">=8", "laravel/framework": "^11"}}'),
                         {"laravel/framework"})
        self.assertEqual(deps.parse("Gemfile", "gem 'rails', '~> 7'\n"), {"rails"})


class Glossary(unittest.TestCase):
    TABLES = ("| Term | Meaning |\n|---|---|\n| Outlet | A branch |\n| Warehouse | A stock location |\n"
              "\n## Retired terms\n\n| Term | Use |\n| :--- | ---: |\n| racik \\| diracik | preparation |\n")

    def test_clean_tables_pass(self):
        self.assertEqual(check_glossary.problems(self.TABLES), [])

    def test_repeated_term_fails(self):
        out = check_glossary.problems(self.TABLES + "| outlet | The same row, edited on another branch |\n")
        self.assertEqual(len(out), 1)
        self.assertIn("line 11 repeats the term 'outlet' from line 3", out[0])


class Ratchet(unittest.TestCase):
    PAGE = "resources/js/Pages/Dashboard/Transactions/Index.jsx"

    def lengths(self, path, old, new):
        diff = mock.Mock(stdout=path + "\n")
        with mock.patch.object(pr_size.subprocess, "run", return_value=diff), \
                mock.patch.object(pr_size, "_lines_at", side_effect=lambda ref, _: new if ref is None else old):
            return pr_size.length_problems("base", cfg(file_length__ratchet=[self.PAGE]))

    def test_ratchet_file_may_not_grow(self):
        self.assertIn("may only shrink", self.lengths(self.PAGE, 2062, 2063)[0])
        self.assertEqual(self.lengths(self.PAGE, 2062, 2062), [])
        self.assertEqual(self.lengths(self.PAGE, 2062, 2000), [])

    def test_ratchet_does_not_change_other_files(self):
        self.assertEqual(self.lengths("resources/js/Other.jsx", 500, 900), [])
        self.assertIn("limit 1000", self.lengths("resources/js/Other.jsx", 900, 1001)[0])


if __name__ == "__main__":
    unittest.main()
