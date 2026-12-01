# Order-ready display (Layar Pesanan Siap)

Back to the docs index: `docs/README.md`

## Purpose

A screen for guests that shows, per outlet, which queue numbers are being made (**Sedang dibuat**) and which are ready for pickup (**Siap diambil**). It needs no login: the screen opens a secret link. Requirement: `backlog/REQ-012-layar-pesanan-siap.md`.

## Managing screens

On the outlet's row, **Layar Pesanan Siap** (`outlets-update`, own outlets only; every change asks for the password again). The display must be on for the outlet (the queue settings). A screen has a name, unique among the outlet's active screens, and a language; at most ten are active per outlet. Its link is shown once, only the sha256 hash of its token is stored, **Buat ulang tautan** replaces the link and **Cabut** ends the screen for good. Creating, replacing and revoking are audited without the token. `ReadyScreenService`, `ReadyScreenController`.

## The screen

| Route | What it does |
|---|---|
| `GET /layar/{token}` (`routes/web.php`) | The page, once per load |
| `GET /layar/{token}/state` (`routes/ready-screen.php`) | JSON the page asks for 5 seconds after each answer |

| State | When | Answer |
|---|---|---|
| `active` | the link is live and the display is on | 200 `{state, outlet, clock, preparing, ready, preparing_more, ready_more}` |
| `disabled` | the display is off, or the outlet is inactive or not selling | 200, the same keys, both lists empty |
| `inactive` | unknown, wrong or revoked link | 404 `{state}` and nothing else |

- The poll body has those keys and no others: queue numbers only, never a name, an invoice or an amount.
- The poll is registered **outside the `web` group** (`bootstrap/app.php`, `then:`): no session, no cookie, no session write per poll.
- Page and poll carry `Cache-Control: no-store` and `X-Robots-Tag: noindex` (`ReadyScreenHeaders`).
- Failed lookups are limited to 10 a minute per link and 60 a minute per address, then 429 with `Retry-After`. A working link is never counted. A screen that gets the dead-link answer (`{state: "inactive"}`) stops asking; any other failure, a bare 404 included, keeps the last answer and tries again.
- `last_seen_at` ("Terakhir terhubung") is written at most once a calendar minute.
- The token is part of the URL path, so web-server and proxy access logs hold it until the link is revoked.

## The two columns

`ReadyBoardService` derives them on every poll from the outlet's open kitchen items joined to the sale's `queue_number`: one read, no write, no lock, nothing stored. An order is its printed number, which an add-on copies, so two open orders sharing a text show once. Kitchen stations are ignored.

| Column | A number is in it while | It leaves | Order |
|---|---|---|---|
| **Sedang dibuat** | any item is accepted or preparing | 2 hours after the oldest such item entered the kitchen | oldest first |
| **Siap diambil** | every open item is ready | the outlet's ready minutes (default 15) after the last **Siap** | newest first |

- Served, cancelled (returned) and not collected items never hold a number back or keep it up. A number with no open item is gone.
- A hidden number changes nothing on the order: it stays on the kitchen display and can be handed over. An add-on brings it back.
- Sales without a queue number never show.
- Each list holds at most 30 numbers; `preparing_more` and `ready_more` count the rest.

## Screens connected

The screens page shows **Layar terhubung (7 hari terakhir): p% dari jam buka** (#721, a REQ-012 success metric).

- The write of `last_seen_at` also records the outlet's minute in `ready_screen_minutes` (one row per outlet per minute; no screen, viewer, device or IP). Rows older than 8 days are pruned daily at 03:00 (`model:prune`, so the scheduler must run), except the oldest row, which says since when minutes have been recorded.
- Opening hours = the minutes with a cashier shift open on one of the outlet's warehouses; outlets have no opening-hours setting. Overlapping shifts count once.
- p = opening minutes with a recorded screen ÷ opening minutes, over the last 7 days, starting no earlier than the outlet's first screen (revoked ones too) and the first minute any outlet recorded.
- With no opening minute the line ends in `-`; an outlet that never had a screen shows no line. `ReadyScreenUptimeService`.
