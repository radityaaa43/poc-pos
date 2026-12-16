### Fixed

- **A POS table order keeps its options and note** (#728): a line sent to a table from the POS now saves the chosen options (name and price), `modifier_total` and the note, takes the options' recipe ingredients from stock and shows both in the kitchen and in the per-option sales report, as a QR table order does. `PosTableOrderService`.
