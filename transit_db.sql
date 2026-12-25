-- =====================================================================
--  PUBLIC TRANSPORTATION COMPANY DATABASE  (MySQL 8.0+)
--  Modes: bus, tram, metro, train, ferry, cable car, ...
--  Modules: network, timetables, fleet, staff, customers, ticketing,
--           payments, smart cards, subscriptions, alerts, support
-- =====================================================================

DROP DATABASE IF EXISTS transit_db;
CREATE DATABASE transit_db
  CHARACTER SET utf8mb4
  COLLATE utf8mb4_unicode_ci;
USE transit_db;

SET FOREIGN_KEY_CHECKS = 0;

-- =====================================================================
-- 1. NETWORK
-- =====================================================================

CREATE TABLE transport_modes (
  mode_id      TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code         VARCHAR(20)  NOT NULL UNIQUE,      -- BUS, TRAM, METRO...
  name         VARCHAR(60)  NOT NULL,
  icon         VARCHAR(100) NULL,
  is_active    BOOLEAN      NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE zones (
  zone_id      SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name         VARCHAR(80) NOT NULL UNIQUE,
  description  VARCHAR(255) NULL
) ENGINE=InnoDB;

CREATE TABLE stops (
  stop_id        INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(20)  NOT NULL UNIQUE,
  name           VARCHAR(120) NOT NULL,
  stop_type      ENUM('stop','station','terminal','port') NOT NULL DEFAULT 'stop',
  parent_stop_id INT UNSIGNED NULL,               -- platform -> station
  zone_id        SMALLINT UNSIGNED NULL,
  latitude       DECIMAL(9,6) NOT NULL,
  longitude      DECIMAL(9,6) NOT NULL,
  address        VARCHAR(255) NULL,
  wheelchair_accessible BOOLEAN NOT NULL DEFAULT FALSE,
  has_shelter    BOOLEAN NOT NULL DEFAULT FALSE,
  has_ticket_machine BOOLEAN NOT NULL DEFAULT FALSE,
  is_active      BOOLEAN NOT NULL DEFAULT TRUE,
  CONSTRAINT fk_stops_parent FOREIGN KEY (parent_stop_id) REFERENCES stops(stop_id) ON DELETE SET NULL,
  CONSTRAINT fk_stops_zone   FOREIGN KEY (zone_id) REFERENCES zones(zone_id) ON DELETE SET NULL,
  INDEX idx_stops_name (name),
  INDEX idx_stops_geo (latitude, longitude)
) ENGINE=InnoDB;

CREATE TABLE routes (
  route_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mode_id      TINYINT UNSIGNED NOT NULL,
  short_name   VARCHAR(20)  NOT NULL,             -- "12", "M1", "T3"
  long_name    VARCHAR(160) NOT NULL,
  color        CHAR(7) NOT NULL DEFAULT '#0055AA',
  text_color   CHAR(7) NOT NULL DEFAULT '#FFFFFF',
  description  VARCHAR(255) NULL,
  is_active    BOOLEAN NOT NULL DEFAULT TRUE,
  CONSTRAINT fk_routes_mode FOREIGN KEY (mode_id) REFERENCES transport_modes(mode_id),
  UNIQUE KEY uq_route (mode_id, short_name)
) ENGINE=InnoDB;

-- Ordered stops of a route, per direction (0 = outbound, 1 = inbound)
CREATE TABLE route_stops (
  route_id      INT UNSIGNED NOT NULL,
  direction_id  TINYINT UNSIGNED NOT NULL DEFAULT 0,
  stop_sequence SMALLINT UNSIGNED NOT NULL,
  stop_id       INT UNSIGNED NOT NULL,
  distance_from_start_km DECIMAL(7,3) NULL,
  PRIMARY KEY (route_id, direction_id, stop_sequence),
  CONSTRAINT fk_rs_route FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE CASCADE,
  CONSTRAINT fk_rs_stop  FOREIGN KEY (stop_id)  REFERENCES stops(stop_id),
  INDEX idx_rs_stop (stop_id)
) ENGINE=InnoDB;

-- =====================================================================
-- 2. SCHEDULES
-- =====================================================================

CREATE TABLE service_calendars (
  service_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(80) NOT NULL,               -- "Weekdays", "Weekend"
  monday      BOOLEAN NOT NULL DEFAULT FALSE,
  tuesday     BOOLEAN NOT NULL DEFAULT FALSE,
  wednesday   BOOLEAN NOT NULL DEFAULT FALSE,
  thursday    BOOLEAN NOT NULL DEFAULT FALSE,
  friday      BOOLEAN NOT NULL DEFAULT FALSE,
  saturday    BOOLEAN NOT NULL DEFAULT FALSE,
  sunday      BOOLEAN NOT NULL DEFAULT FALSE,
  start_date  DATE NOT NULL,
  end_date    DATE NOT NULL,
  CHECK (end_date >= start_date)
) ENGINE=InnoDB;

CREATE TABLE service_exceptions (                 -- holidays, special days
  service_id     INT UNSIGNED NOT NULL,
  exception_date DATE NOT NULL,
  exception_type ENUM('added','removed') NOT NULL,
  PRIMARY KEY (service_id, exception_date),
  CONSTRAINT fk_se_service FOREIGN KEY (service_id) REFERENCES service_calendars(service_id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- =====================================================================
-- 3. STAFF
-- =====================================================================

CREATE TABLE roles (
  role_id     TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name        VARCHAR(50) NOT NULL UNIQUE,
  description VARCHAR(255) NULL
) ENGINE=InnoDB;

CREATE TABLE employees (
  employee_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  role_id         TINYINT UNSIGNED NOT NULL,
  employee_number VARCHAR(20) NOT NULL UNIQUE,
  first_name      VARCHAR(80) NOT NULL,
  last_name       VARCHAR(80) NOT NULL,
  email           VARCHAR(190) NOT NULL UNIQUE,
  phone           VARCHAR(30) NULL,
  password_hash   VARCHAR(255) NULL,              -- only for back-office users
  license_number  VARCHAR(50) NULL,               -- drivers
  license_expiry  DATE NULL,
  hire_date       DATE NOT NULL,
  status          ENUM('active','on_leave','suspended','terminated') NOT NULL DEFAULT 'active',
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_emp_role FOREIGN KEY (role_id) REFERENCES roles(role_id)
) ENGINE=InnoDB;

-- =====================================================================
-- 4. FLEET
-- =====================================================================

CREATE TABLE vehicle_types (
  type_id          SMALLINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mode_id          TINYINT UNSIGNED NOT NULL,
  name             VARCHAR(80) NOT NULL,          -- "Articulated bus 18m"
  manufacturer     VARCHAR(80) NULL,
  model            VARCHAR(80) NULL,
  seats            SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  standing_places  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  energy           ENUM('diesel','electric','hybrid','gas','hydrogen','other') NOT NULL DEFAULT 'diesel',
  CONSTRAINT fk_vt_mode FOREIGN KEY (mode_id) REFERENCES transport_modes(mode_id)
) ENGINE=InnoDB;

CREATE TABLE vehicles (
  vehicle_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  type_id        SMALLINT UNSIGNED NOT NULL,
  fleet_number   VARCHAR(20) NOT NULL UNIQUE,
  plate_number   VARCHAR(20) NULL UNIQUE,
  acquisition_date DATE NULL,
  wheelchair_accessible BOOLEAN NOT NULL DEFAULT FALSE,
  has_wifi       BOOLEAN NOT NULL DEFAULT FALSE,
  has_air_conditioning BOOLEAN NOT NULL DEFAULT FALSE,
  status         ENUM('in_service','maintenance','out_of_service','retired') NOT NULL DEFAULT 'in_service',
  odometer_km    INT UNSIGNED NOT NULL DEFAULT 0,
  CONSTRAINT fk_veh_type FOREIGN KEY (type_id) REFERENCES vehicle_types(type_id)
) ENGINE=InnoDB;

CREATE TABLE maintenance_records (
  maintenance_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vehicle_id     INT UNSIGNED NOT NULL,
  performed_by   INT UNSIGNED NULL,
  maintenance_type ENUM('preventive','corrective','inspection','cleaning') NOT NULL,
  description    TEXT NULL,
  cost           DECIMAL(12,2) NOT NULL DEFAULT 0,
  started_at     DATETIME NOT NULL,
  finished_at    DATETIME NULL,
  next_due_date  DATE NULL,
  CONSTRAINT fk_mr_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE CASCADE,
  CONSTRAINT fk_mr_emp     FOREIGN KEY (performed_by) REFERENCES employees(employee_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- 5. TRIPS & REAL TIME
-- =====================================================================

CREATE TABLE trips (
  trip_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  route_id     INT UNSIGNED NOT NULL,
  service_id   INT UNSIGNED NOT NULL,
  direction_id TINYINT UNSIGNED NOT NULL DEFAULT 0,
  headsign     VARCHAR(120) NULL,
  vehicle_id   INT UNSIGNED NULL,
  driver_id    INT UNSIGNED NULL,
  wheelchair_accessible BOOLEAN NOT NULL DEFAULT FALSE,
  bikes_allowed BOOLEAN NOT NULL DEFAULT FALSE,
  is_reservable BOOLEAN NOT NULL DEFAULT FALSE,   -- long-distance / train seats
  CONSTRAINT fk_trip_route   FOREIGN KEY (route_id)   REFERENCES routes(route_id) ON DELETE CASCADE,
  CONSTRAINT fk_trip_service FOREIGN KEY (service_id) REFERENCES service_calendars(service_id),
  CONSTRAINT fk_trip_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE SET NULL,
  CONSTRAINT fk_trip_driver  FOREIGN KEY (driver_id)  REFERENCES employees(employee_id) ON DELETE SET NULL,
  INDEX idx_trip_route (route_id, direction_id)
) ENGINE=InnoDB;

-- TIME type allows values above 24:00:00 for trips running past midnight
CREATE TABLE stop_times (
  trip_id        INT UNSIGNED NOT NULL,
  stop_sequence  SMALLINT UNSIGNED NOT NULL,
  stop_id        INT UNSIGNED NOT NULL,
  arrival_time   TIME NOT NULL,
  departure_time TIME NOT NULL,
  platform       VARCHAR(10) NULL,
  PRIMARY KEY (trip_id, stop_sequence),
  CONSTRAINT fk_st_trip FOREIGN KEY (trip_id) REFERENCES trips(trip_id) ON DELETE CASCADE,
  CONSTRAINT fk_st_stop FOREIGN KEY (stop_id) REFERENCES stops(stop_id),
  INDEX idx_st_stop_time (stop_id, departure_time)
) ENGINE=InnoDB;

CREATE TABLE vehicle_positions (
  position_id  BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  vehicle_id   INT UNSIGNED NOT NULL,
  trip_id      INT UNSIGNED NULL,
  latitude     DECIMAL(9,6) NOT NULL,
  longitude    DECIMAL(9,6) NOT NULL,
  speed_kmh    DECIMAL(5,1) NULL,
  occupancy    ENUM('empty','many_seats','few_seats','standing_only','full') NULL,
  delay_seconds INT NOT NULL DEFAULT 0,
  recorded_at  DATETIME(3) NOT NULL DEFAULT CURRENT_TIMESTAMP(3),
  CONSTRAINT fk_vp_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE CASCADE,
  CONSTRAINT fk_vp_trip    FOREIGN KEY (trip_id)    REFERENCES trips(trip_id) ON DELETE SET NULL,
  INDEX idx_vp_vehicle_time (vehicle_id, recorded_at)
) ENGINE=InnoDB;

-- =====================================================================
-- 6. CUSTOMERS
-- =====================================================================

CREATE TABLE customer_categories (                -- adult, student, senior...
  category_id      TINYINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  name             VARCHAR(60) NOT NULL UNIQUE,
  discount_percent DECIMAL(5,2) NOT NULL DEFAULT 0,
  requires_proof   BOOLEAN NOT NULL DEFAULT FALSE,
  CHECK (discount_percent BETWEEN 0 AND 100)
) ENGINE=InnoDB;

CREATE TABLE customers (
  customer_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  category_id    TINYINT UNSIGNED NOT NULL DEFAULT 1,
  email          VARCHAR(190) NOT NULL UNIQUE,
  password_hash  VARCHAR(255) NOT NULL,
  first_name     VARCHAR(80) NOT NULL,
  last_name      VARCHAR(80) NOT NULL,
  phone          VARCHAR(30) NULL,
  birth_date     DATE NULL,
  preferred_language CHAR(2) NOT NULL DEFAULT 'en',
  accepts_marketing BOOLEAN NOT NULL DEFAULT FALSE,
  status         ENUM('pending','active','suspended','closed') NOT NULL DEFAULT 'pending',
  email_verified_at DATETIME NULL,
  category_verified_at DATETIME NULL,             -- proof of student/senior status checked
  last_login_at  DATETIME NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  CONSTRAINT fk_cust_cat FOREIGN KEY (category_id) REFERENCES customer_categories(category_id),
  INDEX idx_cust_name (last_name, first_name)
) ENGINE=InnoDB;

CREATE TABLE customer_addresses (
  address_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NOT NULL,
  label        VARCHAR(40) NULL,
  street       VARCHAR(200) NOT NULL,
  city         VARCHAR(100) NOT NULL,
  postal_code  VARCHAR(20) NULL,
  country      VARCHAR(80) NOT NULL,
  is_default   BOOLEAN NOT NULL DEFAULT FALSE,
  CONSTRAINT fk_ca_cust FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE payment_methods (                    -- NEVER store full card numbers
  method_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NOT NULL,
  method_type  ENUM('card','bank_transfer','mobile_wallet','cash') NOT NULL,
  provider     VARCHAR(60) NULL,
  provider_token VARCHAR(255) NULL,               -- token from payment gateway
  last4        CHAR(4) NULL,
  expiry_month TINYINT UNSIGNED NULL,
  expiry_year  SMALLINT UNSIGNED NULL,
  is_default   BOOLEAN NOT NULL DEFAULT FALSE,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pm_cust FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE
) ENGINE=InnoDB;

CREATE TABLE favorites (
  favorite_id  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NOT NULL,
  route_id     INT UNSIGNED NULL,
  stop_id      INT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_fav_cust  FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
  CONSTRAINT fk_fav_route FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE CASCADE,
  CONSTRAINT fk_fav_stop  FOREIGN KEY (stop_id)  REFERENCES stops(stop_id) ON DELETE CASCADE,
  CHECK ((route_id IS NOT NULL) <> (stop_id IS NOT NULL))
) ENGINE=InnoDB;

CREATE TABLE notifications (
  notification_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NOT NULL,
  type         ENUM('alert','ticket','payment','promo','account','support') NOT NULL,
  title        VARCHAR(150) NOT NULL,
  message      TEXT NOT NULL,
  is_read      BOOLEAN NOT NULL DEFAULT FALSE,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_notif_cust FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
  INDEX idx_notif_unread (customer_id, is_read)
) ENGINE=InnoDB;

-- =====================================================================
-- 7. FARES, PROMOTIONS, SMART CARDS
-- =====================================================================

CREATE TABLE fare_products (
  product_id     INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(30) NOT NULL UNIQUE,
  name           VARCHAR(100) NOT NULL,
  product_type   ENUM('single','return','multi_ride','day_pass','week_pass','month_pass','year_pass') NOT NULL,
  mode_id        TINYINT UNSIGNED NULL,           -- NULL = all modes
  validity_minutes INT UNSIGNED NULL,             -- single tickets
  validity_days  SMALLINT UNSIGNED NULL,          -- passes
  max_rides      SMALLINT UNSIGNED NULL,          -- multi-ride bundles
  base_price     DECIMAL(10,2) NOT NULL,
  is_zone_based  BOOLEAN NOT NULL DEFAULT FALSE,
  is_active      BOOLEAN NOT NULL DEFAULT TRUE,
  CONSTRAINT fk_fp_mode FOREIGN KEY (mode_id) REFERENCES transport_modes(mode_id),
  CHECK (base_price >= 0)
) ENGINE=InnoDB;

CREATE TABLE zone_fares (                         -- price override per zone pair
  product_id          INT UNSIGNED NOT NULL,
  origin_zone_id      SMALLINT UNSIGNED NOT NULL,
  destination_zone_id SMALLINT UNSIGNED NOT NULL,
  price               DECIMAL(10,2) NOT NULL,
  PRIMARY KEY (product_id, origin_zone_id, destination_zone_id),
  CONSTRAINT fk_zf_prod FOREIGN KEY (product_id) REFERENCES fare_products(product_id) ON DELETE CASCADE,
  CONSTRAINT fk_zf_o    FOREIGN KEY (origin_zone_id) REFERENCES zones(zone_id),
  CONSTRAINT fk_zf_d    FOREIGN KEY (destination_zone_id) REFERENCES zones(zone_id)
) ENGINE=InnoDB;

CREATE TABLE promotions (
  promo_id       INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  code           VARCHAR(30) NOT NULL UNIQUE,
  description    VARCHAR(255) NULL,
  discount_type  ENUM('percent','fixed') NOT NULL,
  discount_value DECIMAL(10,2) NOT NULL,
  valid_from     DATETIME NOT NULL,
  valid_until    DATETIME NOT NULL,
  max_uses       INT UNSIGNED NULL,
  used_count     INT UNSIGNED NOT NULL DEFAULT 0,
  is_active      BOOLEAN NOT NULL DEFAULT TRUE
) ENGINE=InnoDB;

CREATE TABLE smart_cards (                        -- rechargeable transit card / wallet
  card_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NULL,
  card_number  VARCHAR(30) NOT NULL UNIQUE,
  balance      DECIMAL(10,2) NOT NULL DEFAULT 0,
  status       ENUM('inactive','active','blocked','lost','expired') NOT NULL DEFAULT 'inactive',
  issued_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at   DATE NULL,
  CONSTRAINT fk_sc_cust FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL,
  CHECK (balance >= 0)
) ENGINE=InnoDB;

CREATE TABLE card_transactions (
  transaction_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  card_id        INT UNSIGNED NOT NULL,
  tx_type        ENUM('topup','fare','refund','adjustment') NOT NULL,
  amount         DECIMAL(10,2) NOT NULL,          -- signed: negative for fares
  balance_after  DECIMAL(10,2) NOT NULL,
  reference      VARCHAR(100) NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ct_card FOREIGN KEY (card_id) REFERENCES smart_cards(card_id) ON DELETE CASCADE,
  INDEX idx_ct_card_date (card_id, created_at)
) ENGINE=InnoDB;

-- =====================================================================
-- 8. ORDERS, TICKETS, PAYMENTS
-- =====================================================================

CREATE TABLE orders (
  order_id      BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_number  VARCHAR(30) NOT NULL UNIQUE,
  customer_id   INT UNSIGNED NULL,                -- NULL = guest checkout
  guest_email   VARCHAR(190) NULL,
  promo_id      INT UNSIGNED NULL,
  currency_code CHAR(3) NOT NULL,
  subtotal      DECIMAL(12,2) NOT NULL,
  discount_total DECIMAL(12,2) NOT NULL DEFAULT 0,
  total         DECIMAL(12,2) NOT NULL,
  status        ENUM('pending','paid','cancelled','refunded','partially_refunded','failed') NOT NULL DEFAULT 'pending',
  channel       ENUM('web','mobile_app','kiosk','counter','agent') NOT NULL DEFAULT 'web',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ord_cust  FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL,
  CONSTRAINT fk_ord_promo FOREIGN KEY (promo_id) REFERENCES promotions(promo_id) ON DELETE SET NULL,
  INDEX idx_ord_cust (customer_id, created_at),
  CHECK (customer_id IS NOT NULL OR guest_email IS NOT NULL)
) ENGINE=InnoDB;

CREATE TABLE tickets (
  ticket_id     BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  product_id    INT UNSIGNED NOT NULL,
  customer_id   INT UNSIGNED NULL,
  card_id       INT UNSIGNED NULL,                -- ticket loaded on a smart card
  qr_code       CHAR(36) NOT NULL UNIQUE,         -- UUID
  origin_stop_id INT UNSIGNED NULL,
  destination_stop_id INT UNSIGNED NULL,
  trip_id       INT UNSIGNED NULL,                -- reserved trip
  seat_number   VARCHAR(10) NULL,
  travel_date   DATE NULL,
  valid_from    DATETIME NULL,
  valid_until   DATETIME NULL,
  rides_remaining SMALLINT UNSIGNED NULL,
  price_paid    DECIMAL(10,2) NOT NULL,
  status        ENUM('issued','active','used','expired','cancelled','refunded') NOT NULL DEFAULT 'issued',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_tk_order   FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
  CONSTRAINT fk_tk_prod    FOREIGN KEY (product_id) REFERENCES fare_products(product_id),
  CONSTRAINT fk_tk_cust    FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL,
  CONSTRAINT fk_tk_card    FOREIGN KEY (card_id) REFERENCES smart_cards(card_id) ON DELETE SET NULL,
  CONSTRAINT fk_tk_origin  FOREIGN KEY (origin_stop_id) REFERENCES stops(stop_id),
  CONSTRAINT fk_tk_dest    FOREIGN KEY (destination_stop_id) REFERENCES stops(stop_id),
  CONSTRAINT fk_tk_trip    FOREIGN KEY (trip_id) REFERENCES trips(trip_id) ON DELETE SET NULL,
  UNIQUE KEY uq_seat (trip_id, travel_date, seat_number),
  INDEX idx_tk_cust (customer_id, status)
) ENGINE=InnoDB;

CREATE TABLE validations (                        -- tap-in / scans / inspections
  validation_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  ticket_id     BIGINT UNSIGNED NOT NULL,
  stop_id       INT UNSIGNED NULL,
  vehicle_id    INT UNSIGNED NULL,
  validation_type ENUM('entry','exit','inspection') NOT NULL DEFAULT 'entry',
  result        ENUM('accepted','rejected') NOT NULL DEFAULT 'accepted',
  reject_reason VARCHAR(100) NULL,
  validated_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_val_ticket  FOREIGN KEY (ticket_id)  REFERENCES tickets(ticket_id) ON DELETE CASCADE,
  CONSTRAINT fk_val_stop    FOREIGN KEY (stop_id)    REFERENCES stops(stop_id) ON DELETE SET NULL,
  CONSTRAINT fk_val_vehicle FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE SET NULL,
  INDEX idx_val_time (validated_at)
) ENGINE=InnoDB;

CREATE TABLE payments (
  payment_id    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  order_id      BIGINT UNSIGNED NOT NULL,
  method_id     INT UNSIGNED NULL,
  payment_type  ENUM('card','bank_transfer','mobile_wallet','cash','smart_card_balance') NOT NULL,
  amount        DECIMAL(12,2) NOT NULL,
  currency_code CHAR(3) NOT NULL,
  status        ENUM('pending','succeeded','failed','cancelled') NOT NULL DEFAULT 'pending',
  gateway_reference VARCHAR(120) NULL,
  paid_at       DATETIME NULL,
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_pay_order  FOREIGN KEY (order_id)  REFERENCES orders(order_id),
  CONSTRAINT fk_pay_method FOREIGN KEY (method_id) REFERENCES payment_methods(method_id) ON DELETE SET NULL,
  INDEX idx_pay_ref (gateway_reference)
) ENGINE=InnoDB;

CREATE TABLE refunds (
  refund_id    BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  payment_id   BIGINT UNSIGNED NOT NULL,
  ticket_id    BIGINT UNSIGNED NULL,
  amount       DECIMAL(12,2) NOT NULL,
  reason       VARCHAR(255) NULL,
  status       ENUM('requested','approved','rejected','processed') NOT NULL DEFAULT 'requested',
  processed_by INT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_ref_pay    FOREIGN KEY (payment_id) REFERENCES payments(payment_id),
  CONSTRAINT fk_ref_ticket FOREIGN KEY (ticket_id)  REFERENCES tickets(ticket_id) ON DELETE SET NULL,
  CONSTRAINT fk_ref_emp    FOREIGN KEY (processed_by) REFERENCES employees(employee_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE subscriptions (                      -- auto-renewing passes
  subscription_id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id   INT UNSIGNED NOT NULL,
  product_id    INT UNSIGNED NOT NULL,
  method_id     INT UNSIGNED NULL,
  start_date    DATE NOT NULL,
  next_renewal_date DATE NULL,
  status        ENUM('active','paused','cancelled','expired') NOT NULL DEFAULT 'active',
  created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_sub_cust   FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE CASCADE,
  CONSTRAINT fk_sub_prod   FOREIGN KEY (product_id)  REFERENCES fare_products(product_id),
  CONSTRAINT fk_sub_method FOREIGN KEY (method_id)   REFERENCES payment_methods(method_id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- =====================================================================
-- 9. SERVICE ALERTS, SUPPORT, LOST & FOUND, AUDIT
-- =====================================================================

CREATE TABLE service_alerts (
  alert_id    INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  mode_id     TINYINT UNSIGNED NULL,
  route_id    INT UNSIGNED NULL,
  stop_id     INT UNSIGNED NULL,
  severity    ENUM('info','minor','major','critical') NOT NULL DEFAULT 'info',
  cause       ENUM('maintenance','accident','weather','strike','technical','event','other') NOT NULL DEFAULT 'other',
  title       VARCHAR(160) NOT NULL,
  description TEXT NULL,
  starts_at   DATETIME NOT NULL,
  ends_at     DATETIME NULL,
  created_by  INT UNSIGNED NULL,
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_al_mode  FOREIGN KEY (mode_id)  REFERENCES transport_modes(mode_id) ON DELETE SET NULL,
  CONSTRAINT fk_al_route FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE CASCADE,
  CONSTRAINT fk_al_stop  FOREIGN KEY (stop_id)  REFERENCES stops(stop_id) ON DELETE CASCADE,
  CONSTRAINT fk_al_emp   FOREIGN KEY (created_by) REFERENCES employees(employee_id) ON DELETE SET NULL,
  INDEX idx_al_active (starts_at, ends_at)
) ENGINE=InnoDB;

CREATE TABLE support_tickets (
  support_id   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  customer_id  INT UNSIGNED NULL,
  contact_email VARCHAR(190) NULL,
  category     ENUM('complaint','suggestion','refund','technical','account','other') NOT NULL,
  subject      VARCHAR(200) NOT NULL,
  route_id     INT UNSIGNED NULL,
  related_ticket_id BIGINT UNSIGNED NULL,
  priority     ENUM('low','normal','high','urgent') NOT NULL DEFAULT 'normal',
  status       ENUM('open','in_progress','waiting_customer','resolved','closed') NOT NULL DEFAULT 'open',
  assigned_to  INT UNSIGNED NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  closed_at    DATETIME NULL,
  CONSTRAINT fk_sp_cust   FOREIGN KEY (customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL,
  CONSTRAINT fk_sp_route  FOREIGN KEY (route_id) REFERENCES routes(route_id) ON DELETE SET NULL,
  CONSTRAINT fk_sp_ticket FOREIGN KEY (related_ticket_id) REFERENCES tickets(ticket_id) ON DELETE SET NULL,
  CONSTRAINT fk_sp_emp    FOREIGN KEY (assigned_to) REFERENCES employees(employee_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE support_messages (
  message_id   BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  support_id   INT UNSIGNED NOT NULL,
  sender_type  ENUM('customer','employee') NOT NULL,
  employee_id  INT UNSIGNED NULL,
  body         TEXT NOT NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  CONSTRAINT fk_sm_support FOREIGN KEY (support_id) REFERENCES support_tickets(support_id) ON DELETE CASCADE,
  CONSTRAINT fk_sm_emp     FOREIGN KEY (employee_id) REFERENCES employees(employee_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE lost_items (
  item_id      INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  description  VARCHAR(255) NOT NULL,
  found_vehicle_id INT UNSIGNED NULL,
  found_stop_id INT UNSIGNED NULL,
  found_at     DATETIME NOT NULL,
  stored_location VARCHAR(120) NULL,
  status       ENUM('found','claimed','disposed') NOT NULL DEFAULT 'found',
  claimed_by_customer_id INT UNSIGNED NULL,
  claimed_at   DATETIME NULL,
  CONSTRAINT fk_li_vehicle FOREIGN KEY (found_vehicle_id) REFERENCES vehicles(vehicle_id) ON DELETE SET NULL,
  CONSTRAINT fk_li_stop    FOREIGN KEY (found_stop_id) REFERENCES stops(stop_id) ON DELETE SET NULL,
  CONSTRAINT fk_li_cust    FOREIGN KEY (claimed_by_customer_id) REFERENCES customers(customer_id) ON DELETE SET NULL
) ENGINE=InnoDB;

CREATE TABLE audit_log (
  log_id       BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
  actor_type   ENUM('customer','employee','system') NOT NULL,
  actor_id     INT UNSIGNED NULL,
  action       VARCHAR(100) NOT NULL,
  entity       VARCHAR(60) NULL,
  entity_id    VARCHAR(40) NULL,
  details      JSON NULL,
  ip_address   VARCHAR(45) NULL,
  created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_audit_entity (entity, entity_id),
  INDEX idx_audit_time (created_at)
) ENGINE=InnoDB;

SET FOREIGN_KEY_CHECKS = 1;

-- =====================================================================
-- 10. VIEWS
-- =====================================================================

CREATE VIEW v_active_tickets AS
SELECT t.ticket_id, t.customer_id, c.email, p.name AS product,
       t.valid_from, t.valid_until, t.rides_remaining, t.qr_code
FROM tickets t
JOIN fare_products p ON p.product_id = t.product_id
LEFT JOIN customers c ON c.customer_id = t.customer_id
WHERE t.status IN ('issued','active')
  AND (t.valid_until IS NULL OR t.valid_until > NOW());

CREATE VIEW v_daily_revenue AS
SELECT DATE(paid_at) AS day, currency_code,
       COUNT(*) AS payments, SUM(amount) AS revenue
FROM payments
WHERE status = 'succeeded'
GROUP BY DATE(paid_at), currency_code;

CREATE VIEW v_stop_departures AS
SELECT st.stop_id, s.name AS stop_name, r.short_name AS route, m.code AS mode,
       t.headsign, st.departure_time, sc.service_id
FROM stop_times st
JOIN stops s   ON s.stop_id = st.stop_id
JOIN trips t   ON t.trip_id = st.trip_id
JOIN routes r  ON r.route_id = t.route_id
JOIN transport_modes m ON m.mode_id = r.mode_id
JOIN service_calendars sc ON sc.service_id = t.service_id;

-- =====================================================================
-- 11. TRIGGERS
-- =====================================================================

DELIMITER $$

-- Consume one ride on a multi-ride ticket when an entry is accepted
CREATE TRIGGER trg_validation_consume_ride
AFTER INSERT ON validations
FOR EACH ROW
BEGIN
  IF NEW.validation_type = 'entry' AND NEW.result = 'accepted' THEN
    UPDATE tickets
       SET rides_remaining = rides_remaining - 1,
           status = CASE WHEN rides_remaining - 1 <= 0 THEN 'used' ELSE 'active' END
     WHERE ticket_id = NEW.ticket_id
       AND rides_remaining IS NOT NULL
       AND rides_remaining > 0;
  END IF;
END$$

-- Keep promo usage counter in sync
CREATE TRIGGER trg_order_promo_used
AFTER UPDATE ON orders
FOR EACH ROW
BEGIN
  IF NEW.status = 'paid' AND OLD.status <> 'paid' AND NEW.promo_id IS NOT NULL THEN
    UPDATE promotions SET used_count = used_count + 1 WHERE promo_id = NEW.promo_id;
  END IF;
END$$

DELIMITER ;

-- =====================================================================
-- 12. REFERENCE DATA
-- =====================================================================

INSERT INTO transport_modes (code, name) VALUES
 ('BUS','Bus'), ('TRAM','Tramway'), ('METRO','Metro'),
 ('TRAIN','Train'), ('FERRY','Ferry'), ('CABLE','Cable car');

INSERT INTO roles (name, description) VALUES
 ('admin','Full back-office access'),
 ('driver','Vehicle driver'),
 ('controller','Ticket inspector'),
 ('dispatcher','Traffic control'),
 ('support_agent','Customer service'),
 ('mechanic','Fleet maintenance');

INSERT INTO customer_categories (name, discount_percent, requires_proof) VALUES
 ('Adult',0,FALSE), ('Student',30,TRUE), ('Senior',40,TRUE),
 ('Child',50,FALSE), ('Disabled',50,TRUE);

INSERT INTO fare_products (code, name, product_type, validity_minutes, validity_days, max_rides, base_price, is_zone_based) VALUES
 ('SINGLE',   'Single ticket',   'single',     90,   NULL, NULL, 1.50,  TRUE),
 ('RETURN',   'Return ticket',   'return',     NULL, 1,    2,    2.80,  TRUE),
 ('MULTI10',  '10-ride bundle',  'multi_ride', NULL, 365,  10,   13.00, TRUE),
 ('DAY',      'Day pass',        'day_pass',   NULL, 1,    NULL, 4.50,  FALSE),
 ('WEEK',     'Weekly pass',     'week_pass',  NULL, 7,    NULL, 15.00, FALSE),
 ('MONTH',    'Monthly pass',    'month_pass', NULL, 30,   NULL, 45.00, FALSE),
 ('YEAR',     'Annual pass',     'year_pass',  NULL, 365,  NULL, 420.00,FALSE);
