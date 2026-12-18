# 45-stock-opname

| Steps | Roles |
|---|---|
| `01-count-and-finalize`: count, reason for a difference, finalize, stock and adjustment line, read-only after close | stock-opname, manager |
| `02-template-download`: the counting sheet (REQ-016): products of the warehouse, one category, locked columns, no system stock, text that looks like a formula, English headings | own user with `stock-opnames-create` |
| `03-template-upload`: upload a counted sheet: summary, highlight, same file twice, a bad row refused whole, a file that is not `.xlsx` | own user with `stock-opnames-create` |
| `04-template-access`: buttons hidden and 403 without the permission; hidden and refused on a finalized session | own user (view only, create) |
