# Changelog fragments

One file per pull request, so open pull requests don't conflict on `CHANGELOG.md`: GitHub ignores its
`merge=union` driver when it decides whether a pull request can merge.

## Add one

A user-visible change (a feature, a fix, a change in behaviour) adds one file here and names it on the
pull request's **Docs** line. A change nobody sees adds none. A feature pull request does not edit
`CHANGELOG.md`.

- **File name:** `<issue>-<slug>.md`, the issue the pull request closes, then lower-case letters, digits
  and dashes: `599-short-transfer-note.md`.
- **First line:** `### ` and one of `Added`, `Changed`, `Deprecated`, `Removed`, `Fixed`, `Security`.
- **Then** the bullet or bullets exactly as they should read in `CHANGELOG.md`. One section per file.
- No customer or personal data (`AGENTS.md` → Never).

```markdown
### Fixed

- **A short transfer no longer loses its note** (#599): the note is kept when the transfer is rejected. `StockTransferController`.
```

If two pull requests pick the same file name, the second renames its slug.

## Release

In the release pull request, from the repository root, before renaming `## [Unreleased]`:

```bash
python3 .github/scripts/join_changelog.py
```

It inserts every fragment under its section of `## [Unreleased]`, newest issue first, and deletes the
files. A bad file name or first line stops it with the list of problems and changes nothing.
