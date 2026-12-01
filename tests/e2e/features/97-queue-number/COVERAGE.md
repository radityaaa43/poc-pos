# 97-queue-number

| Steps | Roles |
|---|---|
| `01-settings` (REQ-012 AC-01, AC-31): an outlet that never saved is off with the defaults; the owner sets the format, reset, timeout and chime, the preview follows, the values stay and the change is audited with old and new; a prefix with a digit is refused and nothing is saved | super-admin |
| `02-no-permission` (AC-02): a role with `outlets-access` but not `outlets-update` sees no edit button and the server answers 403 | a role created by the step |
