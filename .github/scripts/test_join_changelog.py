"""Tests for join_changelog.py (#682). Run: python3 -m unittest discover -s .github/scripts -p 'test_*.py'"""
from __future__ import annotations

import os
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))

import join_changelog  # noqa: E402

# The shape CHANGELOG.md has today: two "### Added" in one block, and "### Changed" with no blank line above.
CHANGELOG = """# Changelog

## [Unreleased]

### Added

- old added one

### Added

- old added two
### Changed

- old changed

## [v1.0.0] - 2026-09-27

### Added

- released
"""


class Join(unittest.TestCase):
    def setUp(self):
        folder = tempfile.TemporaryDirectory()
        self.addCleanup(folder.cleanup)
        self.root = Path(folder.name)
        self.changelog = self.root / "CHANGELOG.md"
        self.write("CHANGELOG.md", CHANGELOG)
        self.fragments = self.root / "changelog.d"
        self.fragments.mkdir()
        self.write("changelog.d/README.md", "# not a fragment\n")

    def write(self, name, text):
        with (self.root / name).open("w", encoding="utf-8", newline="") as handle:
            handle.write(text)

    def join(self):
        return join_changelog.join(self.changelog, self.fragments)

    def text(self):
        return self.changelog.read_bytes().decode("utf-8")

    def names(self):
        return sorted(path.name for path in self.fragments.iterdir())

    def assert_refused(self, expected):
        before = self.names()
        with self.assertRaises(ValueError) as refused:
            self.join()
        self.assertIn(expected, str(refused.exception))
        self.assertEqual(self.text(), CHANGELOG)
        self.assertEqual(self.names(), before)

    def test_two_branches_with_own_fragments_merge_cleanly(self):
        # A repository of its own, isolated from the machine's git configuration.
        env = {**os.environ, "GIT_CONFIG_GLOBAL": os.devnull, "GIT_CONFIG_NOSYSTEM": "1",
               "GIT_AUTHOR_NAME": "t", "GIT_AUTHOR_EMAIL": "t@example.test",
               "GIT_COMMITTER_NAME": "t", "GIT_COMMITTER_EMAIL": "t@example.test"}

        def git(*args):
            return subprocess.run(["git", *args], cwd=self.root, env=env, check=True, capture_output=True)

        git("init", "-q")
        git("checkout", "-q", "-b", "main")
        git("add", ".")
        git("commit", "-qm", "base")
        for issue in (1, 2):
            git("checkout", "-q", "-b", f"pr{issue}", "main")
            self.write(f"changelog.d/{issue}-entry.md", f"### Added\n\n- entry {issue}\n")
            git("add", ".")
            git("commit", "-qm", f"pr {issue}")
        git("checkout", "-q", "main")
        git("merge", "-q", "--no-ff", "-m", "first", "pr1")
        git("merge", "-q", "--no-ff", "-m", "second", "pr2")  # check=True: a conflict fails the test
        self.assertEqual(self.names(), ["1-entry.md", "2-entry.md", "README.md"])

    def test_bad_header_changes_nothing(self):
        self.write("changelog.d/1-good.md", "### Added\n\n- good\n")
        self.write("changelog.d/2-bad.md", "### Fixes\n\n- bad\n")
        self.assert_refused("2-bad.md")

    def test_bad_filename_changes_nothing(self):
        self.write("changelog.d/no-issue.md", "### Added\n\n- entry\n")
        self.assert_refused("no-issue.md")

    def test_empty_body_is_an_error(self):
        self.write("changelog.d/1-empty.md", "### Added\n\n")
        self.assert_refused("1-empty.md")

    def test_every_problem_is_listed(self):
        self.write("changelog.d/1-empty.md", "### Added\n")
        self.write("changelog.d/two.md", "### Added\n\n- entry\n")
        with self.assertRaises(ValueError) as refused:
            self.join()
        self.assertIn("1-empty.md", str(refused.exception))
        self.assertIn("two.md", str(refused.exception))
        self.assertEqual(join_changelog.main([str(self.changelog), str(self.fragments)]), 1)

    def test_no_fragments_is_a_noop(self):
        self.assertEqual(self.join(), [])
        self.assertEqual(self.text(), CHANGELOG)
        self.assertEqual(join_changelog.main([str(self.changelog), str(self.fragments)]), 0)

    def test_second_run_is_a_noop(self):
        self.write("changelog.d/1-entry.md", "### Added\n\n- entry\n")
        self.assertEqual(self.join(), ["#1 -> ### Added"])
        joined = self.text()
        self.assertEqual(self.join(), [])
        self.assertEqual(self.text(), joined)
        self.assertEqual(self.names(), ["README.md"])

    def test_missing_section_is_added(self):
        self.write("changelog.d/1-fix.md", "### Fixed\n\n- a fix\n")
        self.join()
        self.assertEqual(self.text(), CHANGELOG.replace("- old changed\n", "- old changed\n\n### Fixed\n\n- a fix\n"))

    def test_duplicate_section_uses_the_first(self):
        self.write("changelog.d/1-entry.md", "### Added\n\n- new entry\n  second line\n")
        self.join()
        self.assertEqual(self.text(), CHANGELOG.replace("- old added one", "- new entry\n  second line\n- old added one"))

    def test_missing_unreleased_is_an_error(self):
        self.write("CHANGELOG.md", "# Changelog\n")
        self.write("changelog.d/1-entry.md", "### Added\n\n- entry\n")
        with self.assertRaises(ValueError):
            self.join()
        self.assertEqual(self.names(), ["1-entry.md", "README.md"])

    def test_sorted_newest_first(self):
        for name in ("9-old.md", "100-newest.md", "10-b.md", "10-a.md"):
            self.write(f"changelog.d/{name}", f"### Changed\n\n- {name}\n")
        self.join()
        self.assertIn("### Changed\n\n- 100-newest.md\n- 10-a.md\n- 10-b.md\n- 9-old.md\n- old changed\n", self.text())

    def test_utf8_and_lf(self):
        self.write("changelog.d/1-entry.md", "﻿### Added\r\n\r\n- café — “quoted”\r\n")
        self.join()
        self.assertIn("- café — “quoted”\n- old added one", self.text())
        self.assertNotIn(b"\r", self.changelog.read_bytes())


if __name__ == "__main__":
    unittest.main()
