# 93-split-bill

| Steps | Roles |
|---|---|
| `01-equal-split-and-cancel` (REQ-009 AC-06, AC-08, AC-09, AC-10, AC-11): a table with a QR bill and a POS add-on lists both and their total; **Bagi rata** 3 previews 6.666 / 6.666 / 6.668 (remainder on the last); part 1 is paid in cash and gets its own "Bagian 1 dari 3" receipt; cancelling keeps the paid part and leaves the rest owed; paying the rest in full makes the shift recap count each rupiah once (20.000 cash, expected 120.000, 2 transactions). The DB rows behind the refusal and the cancel are read back with `dine.split-state` | cashier |
| `02-split-refused-while-guest-pays` (AC-12): a bill with a pending guest online payment refuses the split with the message and writes nothing (0 splits, 0 parts) | cashier |
| `03-english` (AC-22): the table bill page, its preview and the split's labels read in English | cashier |
| `04-item-split` (AC-07, AC-22): the cashier assigns Rujak 1 + Air to part 1 and Rujak 1 to part 2; a unit left unassigned blocks **Buat split** with its reason; the preview shows both parts; the created split pays part 1 in cash and its receipt lists the items (not "Porsi"); the same panel reads in English | cashier |
