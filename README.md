# Wasla — passenger site and TransitFlow staff console

Run `python3 demo.py` and open http://localhost:8080 for the browser demo. Try Place des Martyrs → Hamma, 08:00 tomorrow. Network, rider accounts, counter simulation and support messages are fictional and stored in the browser. Use only test data. The demo staff console is independent.

## PHP 8.2+ / MySQL 8

1. Back up the database. Use the existing schema; **transit_db.sql drops the entire database** and should only be run on a disposable fresh installation. Apply `mysql -u USER -p < passenger.sql` once to add the reservation/product link. Optional: import `sample-network.sql` only into a fresh test database to try the planner. Otherwise populate stops, routes, service calendars, trips and stop times with operator data. Review base prices and configure `FARE_CURRENCY` (default DZD). Use Algiers local times on the database server.
2. Set environment variables as below and serve only public/. Visit `/` for the passenger site. Registration uses PHP sessions. Scheduled searches allow direct or one same-stop transfer with a minimum of three minutes. They don't include walking, overnight services, or real-time predictions. Leaflet renders schematic stop connections over [OpenStreetMap](https://www.openstreetmap.org/copyright); respect the [tile policy](https://operations.osmfoundation.org/policies/tiles/), and arrange hosted tiles for commercial traffic. No key is required for the demo.
3. Reserve a base-fare product. At `/admin.html` search Orders by reference, open the pending order, verify the amount and use the cash collection button **only after receiving payment**. It creates a payment and a ticket in one transaction. The passenger can refresh My tickets for a QR code. Guests need the same PHP session. No email delivery, online payment processor, boarding scanner, zone pricing, or automatic renewals are integrated.
4. Before public deployment, test on a staging database, restrict the admin endpoints to a private network, separate DB grants for staff and rider processes, require HTTPS, add abuse controls, account verification/recovery and operational monitoring. Sample data and the Python server are not for production.

## Staff console at /admin.html

Internal single-administrator console for the supplied MySQL 8 schema. For an isolated browser-only sample run `python3 demo.py` on port 8080. It uses local storage, illustrative routes and sample counts, not database constraints, triggers or GPS. Do not enter real information in the demo.

## Connect PHP

1. Use your existing transit_db database. **Do not reimport transit_db.sql over existing data: it drops the database.** Only on an empty development server, initialize with `mysql -u root -p < transit_db.sql`.
2. Install PHP 8.2+ with pdo_mysql. Provide DB_HOST, DB_USER, DB_PASSWORD and ADMIN_PASSWORD as environment variables in the PHP process. Use a dedicated database account with SELECT and only necessary INSERT, UPDATE and DELETE permissions, no DDL. Never commit passwords.
3. Run `php -S 127.0.0.1:8000 -t public` locally. Open http://127.0.0.1:8000/admin.html and sign in as `admin` with ADMIN_PASSWORD. For private hosting serve only public/ via HTTPS and forward the Authorization header to PHP. Close the browser session to clear Basic auth.
4. Choose Database for all tables and views. Click rows to edit, including composite keys. Enter existing IDs for relationships. Dates use YYYY-MM-DD, timestamps YYYY-MM-DD HH:MM:SS. Blank optional fields on creation use database defaults. Audit log and views are read-only. Passwords are write-only; payment provider tokens are excluded.

This is a record editor, not a payment processor or dispatch engine. Database cascades and triggers apply. Test on a copy first. The API loads the full dataset into the administrator session; use only small trusted installations until server-side pagination, granular permissions, access logging and deployment testing are added. Live mode shows stop coordinates instead of the illustrative map. Schema metadata in public/schema.json must be updated if columns change.
