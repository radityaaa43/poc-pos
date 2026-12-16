### Fixed

- **No in-page link leads to an Akses Ditolak page for a role that may not open it** (#760): **Transaksi Baru** on the dashboard needs `transactions-access`, **Daftarkan Member** on the member list needs `customers-create`; the PO number on Penerimaan Barang (`purchase-orders-access`) and the payable rows on the aging page (`payables-access`) stay as plain text without it. A user with the permission keeps the link. `Dashboard/Index`, `Members/Index`, `GoodsReceivings/Index`, `Aging/Index`.
