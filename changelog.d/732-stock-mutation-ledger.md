### Fixed

- **Cancelling a transfer in transit now shows in the stock history** (#732): the stock returning to the source warehouse is recorded as an incoming mutation, so the history adds up to the warehouse's stock. `StockTransferService`.
- **Receipts and transfers in show the warehouse's own stock before and after** (#733): the stock history no longer jumps at every receipt because it used the stock of all warehouses together. `GoodsReceivingService`, `StockTransferService`.
