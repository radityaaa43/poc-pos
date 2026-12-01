# 68-menu-sold-out

| Steps | Roles |
|---|---|
| `01-mark-and-unmark` (REQ-014 AC-01, AC-04, AC-14): **Tandai habis hari ini** greys the card with **Habis hari ini**; **Tersedia lagi** sells it again; the audit log lists both with the cashier, the time and the outlet | cashier, super-admin |
| `02-permission` (AC-05): without `menu-sold-out-manage` there is no action, and a direct mark or unmark is 403 | cashier |
| `03-checkout-refused` (AC-07, AC-08): a marked card adds nothing; a cart holding a menu marked later is refused at checkout until the line is removed. Transfer, gateway, split, pay later, credit approval, offline sync and the API are PHPUnit only | cashier |
| `04-table-order-refused` (AC-08): a pay-later table order is refused the same way and the cart stays | cashier |
| `05-next-day-and-outlets` (AC-02): yesterday's mark is gone, a recipe short of ingredients still reads **Habis**, another outlet sells the menu | cashier |
| `06-english` (BR-8, AC-03): action, badge, filter, toasts and the POS and QR refusals in English | cashier, guest |
| `07-pos-filter` (AC-03): **Habis hari ini (2)** lists only the marked menus; with none marked there is no filter | cashier |
| `08-offline-display` (AC-09): the mark loaded while online stays on the card offline | cashier |
| `09-qr-menu` (AC-11): the table's QR menu shows a marked menu as **Habis** with no add button; another outlet's table sells it | guest |
| `10-qr-submit-refused` (AC-12): a menu marked after the page opened refuses the order, which stays on the page until the line is removed | guest |
| `11-qr-accept-refused` (AC-13): staff cannot accept a pending QR order holding a marked menu; after the mark is cleared they can. The API and the unchanged stock are PHPUnit | cashier |
