### Added

- **Menu sold out for today** (#695): a user with `menu-sold-out-manage` marks a menu **Habis hari ini** / "Sold out today" on the POS for their outlet. Until it is made available again or the date changes, the web POS, table orders and the mobile API refuse it before any payment is saved; offline sales still sync. Every role with `pos-access` gets the permission. `MenuSoldOutService`.
