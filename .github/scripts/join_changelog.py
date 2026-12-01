#!/usr/bin/env python3
"""Join the changelog.d/ fragments into CHANGELOG.md at release time (format: changelog.d/README.md).

From the repository root: python3 .github/scripts/join_changelog.py [CHANGELOG.md [changelog.d]]
"""
from __future__ import annotations

import re
import sys
from pathlib import Path

SECTIONS = ("Added", "Changed", "Deprecated", "Removed", "Fixed", "Security")
NAME = re.compile(r"(\d+)-[a-z0-9-]+\.md")
UNRELEASED = "## [Unreleased]"

# shortcut: an entry is only checked to be non-empty, old duplicate section headings stay, and there is no
# --check mode for pull requests, so a bad fragment shows at release. Add one if that happens twice.


def join(changelog: Path, fragments: Path) -> list[str]:
    """Insert every fragment under [Unreleased] and delete it. Raises ValueError, changing nothing, on any problem."""
    problems = []
    found = []  # (section, issue, path, entry lines)
    for path in sorted(fragments.glob("*.md")):
        if path.name == "README.md":
            continue
        name = NAME.fullmatch(path.name)
        if not name:
            problems.append(f"{path.name}: the file name is not <issue>-<slug>.md")
            continue
        header, _, body = path.read_text(encoding="utf-8-sig").strip().partition("\n")
        section = header.strip().removeprefix("### ")
        if not header.startswith("### ") or section not in SECTIONS:
            problems.append(f"{path.name}: the first line is not '### ' and one of {', '.join(SECTIONS)}")
        elif not body.strip():
            problems.append(f"{path.name}: no entry under '{header}'")
        else:
            found.append((section, int(name[1]), path, body.strip("\n").split("\n")))

    lines = changelog.read_text(encoding="utf-8").split("\n")
    start = next((i for i, line in enumerate(lines) if line.strip() == UNRELEASED), None)
    if found and start is None:
        problems.append(f"{changelog.name}: no '{UNRELEASED}' heading")
    if problems:
        raise ValueError("\n".join(problems))
    if not found:
        return []

    end = next((i for i in range(start + 1, len(lines)) if lines[i].startswith("## [")), len(lines))
    done = []
    for section in SECTIONS:
        # Newest issue first, as the file reads today.
        own = sorted((f for f in found if f[0] == section), key=lambda f: (-f[1], f[2].name))
        if not own:
            continue
        entries = [line for f in own for line in f[3]]
        at = next((i for i in range(start + 1, end) if lines[i].strip() == f"### {section}"), None)
        if at is None:
            at = end
            while at - 1 > start and not lines[at - 1].strip():
                at -= 1
            added = ["", f"### {section}", "", *entries, ""]
            lines[at:end] = added
            end = at + len(added)
        else:
            at += 2 if at + 1 < end and not lines[at + 1].strip() else 1
            if at < end and lines[at].startswith("#"):  # an empty section: keep a blank line before the next one
                entries.append("")
            lines[at:at] = entries
            end += len(entries)
        done += [f"#{issue} -> ### {section}" for _, issue, _, _ in own]

    with changelog.open("w", encoding="utf-8", newline="\n") as handle:
        handle.write("\n".join(lines))
    for _, _, path, _ in found:
        path.unlink()
    return done


def main(argv: list[str]) -> int:
    changelog = Path(argv[0] if argv else "CHANGELOG.md")
    fragments = Path(argv[1] if len(argv) > 1 else "changelog.d")
    try:
        done = join(changelog, fragments)
    except ValueError as problem:
        print(problem, file=sys.stderr)
        return 1
    print("\n".join(done) or "nothing to join")
    return 0


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
