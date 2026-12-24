### Fixed

- **Muted text is readable** (#816): small grey text that was 2.6:1 on white now uses the muted pair from DESIGN.md, in dark mode too, the page background is the lighter slate-50 so that grey reaches 4.5:1 on it, the white text on the primary button reaches 4.5:1, and Edit on the user cards and Edit and Delete on the customer cards are darker. Lint rejects light `text-slate-400` text and `text-slate-500` text with no dark colour. The per-page number no longer overlaps the arrow of its select.
- **Every filter has a name** (#816): the filters of the audit log, stock mutation and pricing rule lists and the shared search field are named for screen readers.
- **The bell counts due dates in whole days** (#816): a receivable or payable reads "due today", "due in N days" or "N days overdue" instead of hours ago, here and on the Aging page, and follows a language switch.
