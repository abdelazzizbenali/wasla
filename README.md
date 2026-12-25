# TransitOps — back-office for the `transit_db` network

A complete, working back-office for the public-transportation database in
[`transit_db.sql`](transit_db.sql): **PHP 8.3 backend** (no framework, no build
step) + a **single-page front-end** written in plain ES modules.

Everything is driven by the live schema — 37 tables, 316 columns, 3 views and
2 triggers are read straight from the database, so every module gets a list,
search, filters, sorting, pagination, validation, foreign-key pickers and a
record drawer without writing per-table code.

---

## Quick start

```bash
npm install          # only needed once (downloads the PHP-WASM runtime)
npm start            # → http://localhost:8080
```

`npm start` boots the real PHP application on top of PHP 8.3 compiled to
WebAssembly, behind a small Node HTTP front-end. **No system PHP, no MySQL, no
web server** is required: the first request auto-provisions a SQLite copy of the
schema (`var/transit.sqlite`) and seeds it with 15 000+ demo rows.

| Command | What it does |
| --- | --- |
| `npm start` | Serve the app on `:8080` (`PORT` to change) |
| `npm run migrate` | Recreate the SQLite database and reseed it |
| `npm run seed` | Reseed the existing database only |
| `npm run reset` | Drop the database, rebuild, reseed, clear caches |
| `npm run php -- db/migrate.php` | Run any PHP script headlessly |

### Demo accounts

Password for every account: **`transit2024`**

| Email | Role | What they see |
| --- | --- | --- |
| `admin@transitops.dz` | admin | Everything, read + write |
| `dispatch@transitops.dz` | dispatcher | Network, scheduling, fleet, operations |
| `support@transitops.dz` | support_agent | Customers, ticketing, support (read-mostly) |
| `fleet@transitops.dz` | mechanic | Fleet, maintenance |
| `inspect@transitops.dz` | controller | Ticketing, validations |

Roles are enforced server-side (`Registry::can`) *and* reflected in the
navigation the API returns, so the sidebar, buttons and drawers adapt to the
signed-in user.

---

## What's in the app

**Operations**

- **Dashboard** — revenue, tickets, fleet availability, alerts, support queue,
  ridership by mode, live-fleet map, maintenance watchlist.
- **Network map** — all 7 lines drawn over Leaflet with per-mode colouring,
  line list, stop inventory.
- **Live vehicles** — GPS positions refreshed every 20 s, filters by mode/line,
  delay and speed per vehicle.
- **Route detail** — KPI row, direction switcher, stop-by-stop alignment with
  distances, 14-day ridership chart, timetable sample.
- **Stop board** — next departures in real time ("in 4 min" / "tomorrow"),
  location map, serving lines, tap activity.
- **Departure board** — full pivot timetable matrix (stops × departures) for any
  line / direction / service calendar.

**Revenue & service**

- **Ticket inspector** — validate a QR payload, records the tap in
  `validations`, decrements rides on multi-ride products, shows accept/reject
  with reason, live "last scans" feed.
- **Reports** — 7 / 30 / 90 / 365-day KPIs, revenue trend, payment mix,
  revenue by mode, busiest lines, passenger categories, hourly taps, fleet
  costs and CSV export.
- **Support desk** — conversation list, thread, replies, status transitions,
  auto-assignment.

**Data management**

- 34 schema-driven CRUD screens (network, scheduling, fleet, staff, customers,
  fares, ticketing, payments, operations, audit log) with:
  - server-side validation (`422` + per-field messages),
  - typed widgets (selects from enums, date/time pickers, colour pickers,
    switches, money/number inputs, FK comboboxes with search),
  - contextual actions: pay an order, top up a smart card, approve/process a
    refund, open a support thread, show a ticket QR code.
- Global search (`⌘K` / `Ctrl-K` palette), alert badge, dark/light theme,
  mobile off-canvas navigation.

---

## Architecture

```
public/index.php          front controller (routes /api/*, renders the shell)
public/shell.html         app shell (mount points + vendored Leaflet/QRCode)
public/assets/app.css     design system (dark + light, responsive)
public/assets/js/         core.js · ui.js · views/*  (no build step, ES modules)

src/App.php               bootstrap, error handling, request lifecycle
src/Http.php              Request/Response, JSON, cookies, CSRF
src/Auth.php              signed-cookie sessions, roles, audit trail
src/Db.php                PDO wrapper: dialect helpers, introspection, schema
src/Metadata.php          column → label/widget/options/ref metadata (cached)
src/Registry.php          module registry: groups, icons, role permissions
src/Repo.php              generic paginate / find / create / update / delete
src/Api.php               REST surface for tables, lookups, search, auth
src/ApiOps.php            dashboards, maps, network, operations, reports
src/Seed.php              deterministic demo dataset

bin/serve.mjs             Node front-end: static assets + PHP-WASM handler
bin/php.mjs               headless PHP runner (used by the npm scripts)
db/translate.php          MySQL dump → db/schema.sqlite.sql + db/schema.mysql.sql
```

Everything is **dialect-aware** (`Db::driver()`): the same code runs on SQLite
(the demo default) and on MySQL 8.

### API surface

| Endpoint | Purpose |
| --- | --- |
| `GET /api/session` | Current user, CSRF token, navigation, app config |
| `POST /api/auth/login` · `POST /api/auth/logout` | Session |
| `GET /api/tables/{table}` | Paginate: `page, per, q, sort, direction, f[col]=value` |
| `GET/POST /api/tables/{table}` · `GET/PATCH/DELETE /api/tables/{table}/{id}` | CRUD |
| `GET /api/tables/{table}/meta` | Labels, widgets, enums, refs, permissions |
| `GET /api/lookup/{table}` | FK options (`id → label`) |
| `GET /api/search?q=` | Cross-table global search |
| `GET /api/dashboard` · `GET /api/reports/overview?days=` | Aggregates |
| `GET /api/map/network` · `GET /api/map/live` | GeoJSON-ish payloads |
| `GET /api/network/routes/{id}` · `.../stops/{id}` · `.../departures` · `.../timetable` | Network views |
| `POST /api/operations/validate` | Ticket validation |
| `POST /api/operations/topup` | Smart-card top-up |
| `POST /api/operations/orders/{id}/pay` | Pay an order, issue tickets |
| `POST /api/operations/refunds/{id}/decision` | Approve / reject / process |
| `GET/POST /api/operations/support/{id}` · `PATCH ...` | Support thread |

Mutating requests need the `X-CSRF-Token` header (returned by `/api/session`);
a missing token answers `419`, validation failures answer `422` with a
`fields` map that the UI renders inline.

---

## Running on MySQL 8 instead of SQLite

```bash
node bin/php.mjs db/translate.php        # regenerate both .sql files
mysql -u root -p -e "CREATE DATABASE transit_db"
mysql -u root -p transit_db < db/schema.mysql.sql
cp config.local.php.example config.local.php   # then set your DSN
node bin/php.mjs db/migrate.php          # schema is already loaded → seed only
```

`config.php` describes the SQLite defaults; `config.local.php` (git-ignored)
overrides them without touching the committed configuration.

## Schema notes honoured by the app

- Money columns are signed (`card_transactions`), and top-ups/refunds write the
  matching transaction rows.
- `TIME` values may exceed 24 h (after-midnight services) — departures roll over
  to "tomorrow" instead of reading as negative.
- `orders` require either a customer **or** a guest e-mail (CHECK constraint).
- `favorites` are XOR between route and stop; seat numbers are unique per
  (trip, travel date).
- Card numbers are stored masked — the UI never shows or accepts a full PAN.
- `promotions.used_count` is incremented when an order using it is paid, and the
  `trg_validation_consume_ride` trigger decrements rides on validation.
