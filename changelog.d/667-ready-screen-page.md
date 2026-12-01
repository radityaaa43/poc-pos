### Added

- **Order-ready screen page** (#667): the link of a screen opens, with no login, a page with the outlet's name and the columns **Sedang dibuat** and **Siap diambil** in the screen's language; it asks every 5 seconds, goes off within 10 seconds when the link is revoked or replaced, and says so while the display is off or the outlet is closed. A wrong link gets no data, is not cached or indexed, and guessing is limited. The queue numbers follow. `ReadyScreenPublicController`, `REQ-012 AC-03, AC-26, AC-27, AC-30`.
