### Fixed

- **Muted text is readable** (#816): small grey text that was 2.6:1 on white now uses the muted pair from DESIGN.md, the white text on the primary button reaches 4.5:1, and Edit on the user cards is darker. Lint rejects new light-only `text-slate-400` text. The per-page number no longer overlaps the arrow of its select.
- **Every filter has a name** (#816): the filters of the audit log, stock mutation and pricing rule lists and the shared search field are named for screen readers.
- **The bell counts due dates in whole days** (#816): a receivable or payable reads "due today", "due in N days" or "N days overdue" instead of hours ago, here and on the Aging page.
