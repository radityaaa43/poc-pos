### Fixed

- **A store can open and receive a stock transfer it is part of**: a user of either warehouse opens the transfer; only a user of the source warehouse sees Kirim Barang and Batalkan, only a user of the destination warehouse sees Terima Barang. Other users still get 404, on the page, on every action and in the API. `#759`.
