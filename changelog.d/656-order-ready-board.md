### Added

- **Queue numbers on the order-ready screen** (#656): **Sedang dibuat** lists the numbers still being made, oldest first, and **Siap diambil** those whose items are all ready, newest first, within 10 seconds of a kitchen step. A number leaves when it is handed over, returned or marked not collected, after the outlet's ready minutes, or after 2 hours of making. The screen and its answers hold numbers only. A screen now stops asking only for a dead link, and works on TV browsers without request timeouts. `ReadyBoardService`, `REQ-012 AC-13 to AC-22, AC-29 to AC-31`.
