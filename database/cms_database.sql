-- =====================================================================================
-- PDP - Pigeon Delivery Parcel / Courier Management System (CMS)
-- Complete database: schema + sample data in ONE script (Sprint 2 deliverable).
--
-- How to use: phpMyAdmin -> Import -> choose this file -> Go   (or: mysql < cms_database.sql)
-- It drops and recreates the database `cms`, so it can be run again at any time to reset the demo.
--
-- The script is built in parts, in the order they depend on each other. Comments inside the parts
-- still use the names of the former separate files:
--   schema.sql = Part 1   wp1_payments.sql = Part 2   wp2_routes.sql = Part 3
--   demo_orders.sql = Part 4   wp4_reweighing.sql = Part 5   support_requests.sql = Part 6
-- Optional, NOT part of the setup: wp3_queries.sql (the WP3 dispatch queries to try by hand).
-- =====================================================================================


-- #####################################################################################
-- PART 1 - Core schema and sample data (users, couriers, vehicles, products, orders, dispatch)
-- (former schema.sql)
-- #####################################################################################

DROP DATABASE IF EXISTS cms;
CREATE DATABASE cms CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE cms;

CREATE TABLE user (
    user_id         INT AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    username        VARCHAR(20)  NOT NULL UNIQUE,
    email           VARCHAR(150) NOT NULL UNIQUE,
    phone           VARCHAR(15)  NOT NULL,
    nif             CHAR(9)      NOT NULL,
    citizen_card    CHAR(12)     NOT NULL UNIQUE,   -- Cartão de Cidadão, stored without spaces, e.g. 123456789ZZ4
    password_hash   VARCHAR(255) NOT NULL,
    role            ENUM('client','courier','staff','admin') NOT NULL,
    account_status  ENUM('active','pending','disabled') NOT NULL DEFAULT 'pending',
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ;

CREATE TABLE client (
    user_id         INT PRIMARY KEY,
    FOREIGN KEY (user_id) REFERENCES user(user_id) ON DELETE CASCADE
);

CREATE TABLE admin (
    user_id         INT PRIMARY KEY,
    FOREIGN KEY (user_id) REFERENCES user(user_id) ON DELETE CASCADE
) ;

CREATE TABLE staff (
    user_id         INT PRIMARY KEY,
    approved_by     INT NULL,
    FOREIGN KEY (user_id)     REFERENCES user(user_id) ON DELETE CASCADE,
    FOREIGN KEY (approved_by) REFERENCES admin(user_id) ON DELETE SET NULL
) ;

CREATE TABLE courier (
    user_id           INT PRIMARY KEY,
    approved_by       INT NULL,
    active_vehicle_id INT NULL,   -- WP2/WP3: the vehicle whose capacity counts (FK added after vehicle exists)
    FOREIGN KEY (user_id)     REFERENCES user(user_id) ON DELETE CASCADE,
    FOREIGN KEY (approved_by) REFERENCES staff(user_id) ON DELETE SET NULL
) ;

CREATE TABLE product (
    product_id      INT AUTO_INCREMENT PRIMARY KEY,
    client_id       INT NOT NULL,
    description     VARCHAR(150) NOT NULL,
    category        VARCHAR(30)  NOT NULL,
    weight_kg       DECIMAL(8,2) NOT NULL,
    volume_m3       DECIMAL(8,4) NOT NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (client_id) REFERENCES client(user_id) ON DELETE CASCADE
) ;

CREATE TABLE vehicle_type (
    type_id         INT AUTO_INCREMENT PRIMARY KEY,
    type_name       VARCHAR(30) NOT NULL UNIQUE
) ;

CREATE TABLE vehicle (
    vehicle_id      INT AUTO_INCREMENT PRIMARY KEY,
    license_plate   VARCHAR(10) NOT NULL UNIQUE,
    type_id         INT NOT NULL,
    courier_id      INT NOT NULL,
    reviewed_by     INT NULL,
    model           VARCHAR(80) NOT NULL,
    max_weight_kg   DECIMAL(8,2) NOT NULL,
    max_vol_m3      DECIMAL(6,2) NOT NULL,
    insurance_expiry_date   DATE NOT NULL,
    inspection_expiry_date  DATE NOT NULL,
    insurance_expiry_doc    VARCHAR(255) NULL,
    inspection_expiry_doc   VARCHAR(255) NULL,
    approval_status         ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
    created_at              TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (type_id)     REFERENCES vehicle_type(type_id),
    FOREIGN KEY (courier_id)  REFERENCES courier(user_id) ON DELETE CASCADE,
    FOREIGN KEY (reviewed_by) REFERENCES staff(user_id)   ON DELETE SET NULL
);

-- courier and vehicle point to each other, so this link is added once both tables exist
ALTER TABLE courier
    ADD FOREIGN KEY (active_vehicle_id) REFERENCES vehicle(vehicle_id) ON DELETE SET NULL;

-- Spec §5 Courier Order Pricing Model: the rates the admin can change (one row only).
--   Price = fee_base + distance_km × rate_km + MAX(actual kg, volume m³ × 200) × rate_kg
-- The price is calculated when an order is created and stored with the order,
-- so later rate changes do not change the price of existing orders.
CREATE TABLE pricing_config (
    config_id       TINYINT PRIMARY KEY DEFAULT 1,
    fee_base        DECIMAL(6,2) NOT NULL,
    rate_km         DECIMAL(6,2) NOT NULL,
    rate_kg         DECIMAL(6,2) NOT NULL,
    updated_by      INT NULL,                -- admin who last changed the prices
    updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (updated_by) REFERENCES admin(user_id) ON DELETE SET NULL,
    CHECK (config_id = 1),
    CHECK (fee_base >= 0 AND rate_km >= 0 AND rate_kg >= 0)
) ;

CREATE TABLE route (
    route_id        INT AUTO_INCREMENT PRIMARY KEY,
    courier_id      INT NOT NULL,
    vehicle_id      INT NOT NULL,
    status          VARCHAR(30) NOT NULL DEFAULT 'Planned',
    FOREIGN KEY (courier_id) REFERENCES courier(user_id),
    FOREIGN KEY (vehicle_id) REFERENCES vehicle(vehicle_id)
) ;

-- Order status flow (agreed for WP1/WP3):
--   Awaiting Payment -> Pending (paid, in the dispatch queue) -> Initiated (courier accepted)
--   -> In Progress (picked up) -> Completed
--   WP4: Initiated / In Progress -> RTO Hold -> In Progress (client paid) or Returned
CREATE TABLE orders (
    order_id        INT AUTO_INCREMENT PRIMARY KEY,
    client_id       INT NOT NULL,
    product_id      INT NOT NULL,
    route_id        INT NULL,
    courier_id      INT NULL,                -- WP3: courier who accepted the order
    origin_lat      DECIMAL(9,6) NOT NULL,
    origin_lon      DECIMAL(9,6) NOT NULL,
    dest_lat        DECIMAL(9,6) NOT NULL,
    dest_lon        DECIMAL(9,6) NOT NULL,
    status          VARCHAR(30) NOT NULL DEFAULT 'Awaiting Payment',   -- WP3: only paid ('Pending') orders are dispatched
    attempt         INT NOT NULL DEFAULT 1,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    accepted_at     DATETIME NULL,           -- WP3: courier accepted the offer
    picked_up_at    DATETIME NULL,
    completed_at    DATETIME NULL,           -- WP3: last drop-off = courier's location
    FOREIGN KEY (client_id)  REFERENCES client(user_id),
    FOREIGN KEY (product_id) REFERENCES product(product_id),
    FOREIGN KEY (route_id)   REFERENCES route(route_id) ON DELETE SET NULL,
    FOREIGN KEY (courier_id) REFERENCES courier(user_id) ON DELETE SET NULL,
    INDEX idx_orders_status (status),
    INDEX idx_orders_courier (courier_id, status, completed_at),
    CHECK (status IN ('Awaiting Payment','Pending','Initiated','In Progress',
                      'RTO Hold','Completed','Returned','Cancelled'))
) ;

-- WP3: one row per proposal sent to a courier. Each courier gets their own 60-second window
-- (expires_at = offered_at + 60 s). Declined / expired -> the next-nearest courier with capacity.
CREATE TABLE dispatch_offer (
    offer_id        INT AUTO_INCREMENT PRIMARY KEY,
    order_id        INT NOT NULL,
    courier_id      INT NOT NULL,
    distance_km     DECIMAL(8,2) NULL,       -- distance from the courier's last drop-off to the pickup
    offered_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at      DATETIME NOT NULL,
    responded_at    DATETIME NULL,
    status          ENUM('Offered','Accepted','Declined','Expired') NOT NULL DEFAULT 'Offered',
    FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (courier_id) REFERENCES courier(user_id) ON DELETE CASCADE,
    INDEX idx_offer_order (order_id, status),
    INDEX idx_offer_courier (courier_id, status),
    CHECK (expires_at > offered_at)
) ;

CREATE TABLE proof_of_delivery (
    pod_id          INT AUTO_INCREMENT PRIMARY KEY,
    order_id        INT NOT NULL UNIQUE,
    pod_type        ENUM('Signature','Photo') NOT NULL,
    file            VARCHAR(255) NULL,
    submitted_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (order_id) REFERENCES orders(order_id)
) ;

-- WP3: every courier's current location = the destination of their last completed delivery
CREATE VIEW courier_last_dropoff AS
SELECT o.courier_id, o.dest_lat AS lat, o.dest_lon AS lon, o.completed_at
FROM orders o
WHERE o.status = 'Completed'
  AND o.completed_at = (SELECT MAX(o2.completed_at)
                        FROM orders o2
                        WHERE o2.courier_id = o.courier_id AND o2.status = 'Completed');


-- =========================================================
-- SAMPLE DATA (same demo accounts as the frontend prototype)
-- Passwords are hashed with PHP password_hash():
--   client123, courier123, coraline123, confucius123, cleopatra123, staff123, admin123
-- =========================================================

-- Default prices from the specification (§5.2): €2.50 base, €0.40/km, €0.30/kg
INSERT INTO pricing_config (config_id, fee_base, rate_km, rate_kg) VALUES (1, 2.50, 0.40, 0.30);

INSERT INTO vehicle_type (type_id, type_name) VALUES
    (1, 'Bike'), (2, 'Moto'), (3, 'Van'), (4, 'Truck');

INSERT INTO user (user_id, name, username, email, phone, nif, citizen_card, password_hash, role, account_status) VALUES
 (1, 'Carla Cliente',       'client',    'client@pdp.pt',    '912000001', '500000001', '100000011ZZ1', '$2y$10$vlgzlKA3YoigqCnWNy65yebJl2bwduMEwDBDRnF1dcPt8JW5FSD/C', 'client',  'active'),
 (2, 'Constantino Courier', 'courier',   'courier@pdp.pt',   '912000002', '500000002', '100000022ZZ2', '$2y$10$vUGVS9.LkpRgULfrtvt7DO0xDFLmwGqxbRnNnrV7G6r8D8v8DSXeK', 'courier', 'active'),
 (3, 'Sofia Staff',         'staff',     'staff@pdp.pt',     '912000003', '500000003', '100000033ZZ3', '$2y$10$lqCFIEk7pRp.4YokSTOq9OXIZYk0f4oORiPIvKxdzpnDqwap1y2tO', 'staff',   'active'),
 (4, 'António Admin',       'admin',     'admin@pdp.pt',     '912000004', '500000004', '100000044ZZ4', '$2y$10$8.J2Kfw5SYO4iGskq5oxUexhN5LS3uGSw/Hwv9Rl3uD4CXAsZoGjO', 'admin',   'active'),
 (5, 'Coraline Cargo',      'coraline',  'coraline@pdp.pt',  '912000008', '500000008', '100000088ZZ8', '$2y$10$gMSaz33YUdeuJMYSwAu60O2vUqsfslD9sWvtN.mvwZcr61HH/i1q2', 'courier', 'active'),
 (6, 'Confucius Courier',   'confucius', 'confucius@pdp.pt', '912000009', '500000009', '100000099ZZ9', '$2y$10$8gxfwVXseCRIR8/KhN0u/u1fFGRW4Qfj5ChasMh.wRk7a3L4WmdjS', 'courier', 'active'),
 (7, 'Cleopatra Carrier',   'cleopatra', 'cleopatra@pdp.pt', '912000011', '500000011', '100000112ZZ2', '$2y$10$2K365GbY.eZlA5QTV9OYGeYRQKp99psDA9IR/LNsbU9ZE2sIxrxie', 'courier', 'active');

INSERT INTO client (user_id) VALUES (1);
INSERT INTO admin  (user_id) VALUES (4);
INSERT INTO staff  (user_id, approved_by) VALUES (3, 4);
INSERT INTO courier (user_id, approved_by) VALUES (2, 3), (5, 3), (6, 3), (7, 3);

-- Capacity per vehicle (same values as the frontend prototype)
INSERT INTO vehicle (vehicle_id, license_plate, type_id, courier_id, reviewed_by, model, max_weight_kg, max_vol_m3,
                     insurance_expiry_date, inspection_expiry_date, approval_status) VALUES
 (1, 'AA-12-BC', 3, 2, 3,    'Renault Kangoo',    650.00,  3.30, CURDATE() + INTERVAL 200 DAY, CURDATE() + INTERVAL 120 DAY, 'Approved'),
 (2, '45-XY-90', 2, 2, 3,    'Honda PCX 125',      25.00,  0.10, CURDATE() + INTERVAL 12 DAY,  CURDATE() + INTERVAL 90 DAY,  'Approved'),
 (3, 'BK-0007',  1, 2, NULL, 'Cargo bike',         40.00,  0.20, CURDATE() + INTERVAL 300 DAY, CURDATE() + INTERVAL 300 DAY, 'Pending'),
 (4, 'CR-01-AL', 3, 5, 3,    'Citroën Berlingo',  650.00,  3.30, CURDATE() + INTERVAL 180 DAY, CURDATE() + INTERVAL 150 DAY, 'Approved'),
 (5, 'CF-88-WU', 2, 6, 3,    'Yamaha NMAX 125',    25.00,  0.10, CURDATE() + INTERVAL 240 DAY, CURDATE() + INTERVAL 200 DAY, 'Approved'),
 (6, 'CL-30-PA', 4, 7, 3,    'Mercedes Sprinter', 3500.00, 20.00, CURDATE() + INTERVAL 90 DAY,  CURDATE() + INTERVAL 60 DAY,  'Approved');

UPDATE courier SET active_vehicle_id = 1 WHERE user_id = 2;   -- Constantino: van
UPDATE courier SET active_vehicle_id = 4 WHERE user_id = 5;   -- Coraline: van
UPDATE courier SET active_vehicle_id = 5 WHERE user_id = 6;   -- Confucius: moto (small!)
UPDATE courier SET active_vehicle_id = 6 WHERE user_id = 7;   -- Cleopatra: truck

INSERT INTO product (product_id, client_id, description, category, weight_kg, volume_m3) VALUES
 (1, 1, 'Books',            'Other',       5.00, 0.0200),
 (2, 1, 'Board games',      'Other',       3.00, 0.0150),
 (3, 1, 'Tea set',          'Fragile',     2.00, 0.0100),
 (4, 1, 'Garden chairs',    'Other',      18.00, 0.4000),
 (5, 1, 'Shoe box',         'Clothing',    2.50, 0.0120),
 (6, 1, 'Office supplies',  'Documents',   6.00, 0.0300),
 (7, 1, 'Washing machine',  'Other',      70.00, 0.3500),
 (8, 1, 'Laptop',           'Electronics', 3.00, 0.0150);

-- All orders start at the FEUP depot (41.1780, -8.5980)
INSERT INTO orders (order_id, client_id, product_id, courier_id, origin_lat, origin_lon, dest_lat, dest_lon,
                    status, created_at, accepted_at, picked_up_at, completed_at) VALUES
 -- Completed deliveries = each courier's last drop-off (their location for WP3)
 (1, 1, 1, 2, 41.178000, -8.598000, 41.147500, -8.611000, 'Completed',          -- Constantino: Aliados
     NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 2 DAY),
 (2, 1, 2, 5, 41.178000, -8.598000, 41.184400, -8.696300, 'Completed',          -- Coraline: Matosinhos
     NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 47 HOUR),
 (3, 1, 3, 6, 41.178000, -8.598000, 41.137000, -8.612000, 'Completed',          -- Confucius: Gaia
     NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 20 HOUR),
 (4, 1, 4, 7, 41.178000, -8.598000, 41.153000, -8.676000, 'Completed',          -- Cleopatra: Foz
     NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 70 HOUR),
 -- Constantino is on the road with one order: this already uses part of his van's capacity
 (5, 1, 5, 2, 41.178000, -8.598000, 41.148900, -8.606200, 'In Progress',
     NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 90 MINUTE, NOW() - INTERVAL 1 HOUR, NULL),
 -- Paid and waiting in the dispatch queue: small parcel, every courier fits it
 (6, 1, 6, NULL, 41.178000, -8.598000, 41.165500, -8.598500, 'Pending',
     NOW() - INTERVAL 10 MINUTE, NULL, NULL, NULL),
 -- Paid and waiting: 70 kg is too heavy for Confucius's moto (25 kg) -> he must be skipped
 (7, 1, 7, NULL, 41.178000, -8.598000, 41.158000, -8.640000, 'Pending',
     NOW() - INTERVAL 5 MINUTE, NULL, NULL, NULL),
 -- Not paid yet: must NOT be dispatched (WP1)
 (8, 1, 8, NULL, 41.178000, -8.598000, 41.152000, -8.619000, 'Awaiting Payment',
     NOW(), NULL, NULL, NULL);

INSERT INTO proof_of_delivery (order_id, pod_type, file) VALUES
 (1, 'Signature', NULL),
 (2, 'Signature', NULL),
 (3, 'Photo', 'pod_3.jpg'),
 (4, 'Photo', 'pod_4.jpg');


-- #####################################################################################
-- PART 2 - WP1 Virtual payments (prices, recipients, payment table)
-- (former wp1_payments.sql)
-- #####################################################################################

-- =========================================================
-- WP1 - Virtual payments (MockGateway)
--
-- Order status flow (team agreement):
--   'Awaiting Payment' -> (paid) -> 'Pending' -> 'Initiated' -> 'In Progress' -> 'Completed'
-- Couriers / dispatch (WP3) only ever look at 'Pending' or later, so unpaid orders stay invisible.
-- =========================================================

-- Price of the order in EUROS (e.g. 9.70). Calculated by the server when the order is created.
-- The gateway is sent cents: (int) round(price * 100).
-- Added here (not in schema.sql) so the WP1 tables and columns stay together in one script.
ALTER TABLE orders ADD COLUMN price DECIMAL(10,2) NULL AFTER dest_lon;

-- Who receives the parcel and where (the "New shipment" form on 2_client.html asks for both).
-- NULL is allowed so the older seed inserts in schema.sql / wp2_routes.sql still work;
-- demo_orders.sql fills them in for the sample orders, orders/create.php requires them.
-- Also added here, next to price, because the WP1 order form (orders/create.php) is what fills them.
ALTER TABLE orders
    ADD COLUMN recipient_name   VARCHAR(100) NULL AFTER product_id,
    ADD COLUMN delivery_address VARCHAR(200) NULL AFTER recipient_name;

-- One row per payment attempt. An order can have several (a failed try, then a successful one).
-- 'rto_adjustment' = extra fee paid by the client after re-weighting (WP4).
CREATE TABLE payment (
    payment_id          INT AUTO_INCREMENT PRIMARY KEY,
    order_id            INT NOT NULL,
    amount              DECIMAL(10,2) NOT NULL,                 -- euros, copied from the DB, never from the browser
    type                ENUM('order','rto_adjustment') NOT NULL DEFAULT 'order',
    gateway_reference   VARCHAR(64) NOT NULL UNIQUE,            -- MockGateway payment intent id (pi_...)
    status              ENUM('pending','paid','failed') NOT NULL DEFAULT 'pending',
    created_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    paid_at             DATETIME NULL,
    FOREIGN KEY (order_id) REFERENCES orders(order_id) ON DELETE CASCADE,
    INDEX idx_payment_order (order_id, status),
    CHECK (amount > 0)
) ENGINE=InnoDB;


-- =========================================================
-- SAMPLE DATA
-- =========================================================

-- Prices for the demo orders from schema.sql
UPDATE orders SET price = CASE order_id
    WHEN 1 THEN 4.86  WHEN 2 THEN 8.64  WHEN 3 THEN 5.20  WHEN 4 THEN 9.83
    WHEN 5 THEN 4.29  WHEN 6 THEN 4.15  WHEN 7 THEN 30.57 WHEN 8 THEN 6.30
END
WHERE order_id BETWEEN 1 AND 8;

-- Every order a courier can see (1-7) has a successful payment.
-- Order 8 (client 1, 'Awaiting Payment') has no payment: use it to test the payment flow.
INSERT INTO payment (order_id, amount, type, gateway_reference, status, created_at, paid_at)
SELECT order_id, price, 'order', CONCAT('pi_seed_', order_id), 'paid', created_at, created_at
FROM orders
WHERE status <> 'Awaiting Payment';


-- #####################################################################################
-- PART 3 - WP2 Route pooling (vehicle type limits, routes)
-- (former wp2_routes.sql)
-- #####################################################################################

-- =========================================================
-- WP2 - Route Pooling & Merging (1:N Route-Order)
--
-- A courier combines several orders into ONE route. The backend (RouteService.php)
-- checks that the total weight (kg) and volume (m³) of all orders in the route stay
-- within the limits of the courier's vehicle TYPE (vehicle_type table, as the spec says).
--
-- Route status flow:  Planned (courier is pooling orders) -> In Progress (started) -> Completed
-- Order status inside a route:  Initiated (pooled) -> In Progress (route started) -> Completed
-- =========================================================

-- ---------------------------------------------------------
-- 1. Capacity limits per vehicle type (the spec: "the vehicle's capacity limit (from Vehicle_Type)")
-- ---------------------------------------------------------
ALTER TABLE vehicle_type
    ADD COLUMN max_weight_kg DECIMAL(8,2) NOT NULL DEFAULT 0 AFTER type_name,
    ADD COLUMN max_vol_m3    DECIMAL(6,2) NOT NULL DEFAULT 0 AFTER max_weight_kg;

UPDATE vehicle_type SET max_weight_kg =   40.00, max_vol_m3 =  0.20 WHERE type_name = 'Bike';
UPDATE vehicle_type SET max_weight_kg =   25.00, max_vol_m3 =  0.10 WHERE type_name = 'Moto';
UPDATE vehicle_type SET max_weight_kg =  650.00, max_vol_m3 =  3.30 WHERE type_name = 'Van';
UPDATE vehicle_type SET max_weight_kg = 3500.00, max_vol_m3 = 20.00 WHERE type_name = 'Truck';

ALTER TABLE vehicle_type
    ADD CONSTRAINT chk_vehicle_type_capacity CHECK (max_weight_kg > 0 AND max_vol_m3 > 0);


-- ---------------------------------------------------------
-- 2. Route: timestamps, allowed statuses, and "one active route per courier"
-- ---------------------------------------------------------
ALTER TABLE route
    ADD COLUMN created_at   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    ADD COLUMN started_at   DATETIME NULL,
    ADD COLUMN completed_at DATETIME NULL,
    -- 1 while the route is Planned or In Progress, NULL afterwards.
    -- The UNIQUE key below then allows only ONE active route per courier (NULLs never clash).
    ADD COLUMN active_flag  TINYINT AS (IF(status IN ('Planned', 'In Progress'), 1, NULL)) STORED,
    ADD UNIQUE KEY uq_route_one_active (courier_id, active_flag),
    ADD CONSTRAINT chk_route_status CHECK (status IN ('Planned', 'In Progress', 'Completed'));


-- =========================================================
-- SAMPLE DATA
-- =========================================================

-- Every delivery belongs to a route (1:N). Routes for the deliveries already in schema.sql:
INSERT INTO route (route_id, courier_id, vehicle_id, status, created_at, started_at, completed_at)
SELECT o.order_id, o.courier_id, c.active_vehicle_id, 'Completed', o.accepted_at, o.picked_up_at, o.completed_at
FROM orders o
JOIN courier c ON c.user_id = o.courier_id
WHERE o.order_id BETWEEN 1 AND 4;
UPDATE orders SET route_id = order_id WHERE order_id BETWEEN 1 AND 4;

-- Constantino (courier 2) is on the road with order 5: his active route
INSERT INTO route (route_id, courier_id, vehicle_id, status, created_at, started_at)
SELECT 5, 2, 1, 'In Progress', accepted_at, picked_up_at FROM orders WHERE order_id = 5;
UPDATE orders SET route_id = 5 WHERE order_id = 5;

-- Four more paid orders that Constantino already ACCEPTED through WP3 (delivery proposals):
-- status 'Initiated', his courier_id, no route yet -> they wait under "Available orders" to be pooled.
-- (Orders 6 and 7 from schema.sql stay 'Pending' for the WP3 dispatch queue.)
-- Prices follow the spec's formula: 2.50 + km × 0.40 + MAX(weight, volume × 200) × 0.30
--
-- Try it (finish order 5 first, then switch to the Moto 45-XY-90 = 25 kg / 0.10 m³):
--   orders 9 + 10 fit (5.5 kg, 0.068 m³)
--   adding order 11 is REFUSED on volume (0.158 m³ > 0.10 m³) although the weight (13.5 kg) is fine
--   adding order 12 is REFUSED on weight (35.5 kg > 25 kg) although the volume is fine
-- With the Van AA-12-BC (650 kg / 3.30 m³) all four fit.
INSERT INTO product (product_id, client_id, description, category, weight_kg, volume_m3) VALUES
 (9,  1, 'Kitchen scale',      'Other',        1.50, 0.0080),
 (10, 1, 'Table lamp',         'Fragile',      4.00, 0.0600),
 (11, 1, 'Computer monitor',   'Electronics',  8.00, 0.0900),
 (12, 1, 'Box of floor tiles', 'Other',       30.00, 0.0300);

INSERT INTO orders (order_id, client_id, product_id, courier_id, origin_lat, origin_lon, dest_lat, dest_lon,
                    price, status, created_at, accepted_at) VALUES
 (9,  1, 9,  2, 41.178000, -8.598000, 41.149700, -8.605800,  4.66, 'Initiated', NOW() - INTERVAL 40 MINUTE, NOW() - INTERVAL 38 MINUTE),  -- Bolhão
 (10, 1, 10, 2, 41.178000, -8.598000, 41.153000, -8.634000,  8.22, 'Initiated', NOW() - INTERVAL 35 MINUTE, NOW() - INTERVAL 33 MINUTE),  -- Campo Alegre
 (11, 1, 11, 2, 41.178000, -8.598000, 41.158000, -8.629000,  9.66, 'Initiated', NOW() - INTERVAL 30 MINUTE, NOW() - INTERVAL 28 MINUTE),  -- Boavista
 (12, 1, 12, 2, 41.178000, -8.598000, 41.161800, -8.583200, 12.62, 'Initiated', NOW() - INTERVAL 25 MINUTE, NOW() - INTERVAL 23 MINUTE);  -- Antas

-- They are paid (WP1): couriers only ever see paid orders
INSERT INTO payment (order_id, amount, type, gateway_reference, status, created_at, paid_at)
SELECT order_id, price, 'order', CONCAT('pi_seed_', order_id), 'paid', created_at, created_at
FROM orders
WHERE order_id BETWEEN 9 AND 12;

-- ...and Constantino accepted each one within the 60-second window (WP3)
INSERT INTO dispatch_offer (order_id, courier_id, distance_km, offered_at, expires_at, responded_at, status)
SELECT order_id, 2, 3.41, accepted_at - INTERVAL 20 SECOND, accepted_at + INTERVAL 40 SECOND, accepted_at, 'Accepted'
FROM orders
WHERE order_id BETWEEN 9 AND 12;


-- =========================================================
-- QUERIES used by RouteRepository.php (try them here with @variables;
-- in PHP every @variable is a "?" / ":name" placeholder of a prepared statement)
-- =========================================================
SET @courier_id = 2;

-- Capacity of the courier's active vehicle, from its TYPE
SELECT v.license_plate, t.type_name, t.max_weight_kg, t.max_vol_m3
FROM courier c
JOIN vehicle v      ON v.vehicle_id = c.active_vehicle_id
JOIN vehicle_type t ON t.type_id = v.type_id
WHERE c.user_id = @courier_id;

-- Current load of the courier's active route (cumulative weight and volume of all pooled orders)
SELECT r.route_id, r.status, COUNT(o.order_id) AS orders,
       COALESCE(SUM(p.weight_kg), 0) AS load_kg,
       COALESCE(SUM(p.volume_m3), 0) AS load_m3
FROM route r
LEFT JOIN orders o  ON o.route_id = r.route_id AND o.status IN ('Initiated', 'In Progress')
LEFT JOIN product p ON p.product_id = o.product_id
WHERE r.courier_id = @courier_id AND r.status IN ('Planned', 'In Progress')
GROUP BY r.route_id, r.status;

-- Orders this courier may pool: accepted by this courier through WP3 but not in a route yet,
-- or paid and free (not offered to another courier right now)
SELECT o.order_id, p.description, p.weight_kg, p.volume_m3, o.status
FROM orders o
JOIN product p ON p.product_id = o.product_id
WHERE o.route_id IS NULL
  AND (   (o.status = 'Pending' AND o.courier_id IS NULL
           AND NOT EXISTS (SELECT 1 FROM dispatch_offer f
                           WHERE f.order_id = o.order_id AND f.status = 'Offered'
                             AND f.expires_at >= NOW() AND f.courier_id <> @courier_id))
       OR (o.status = 'Initiated' AND o.courier_id = @courier_id))
ORDER BY o.created_at;


-- #####################################################################################
-- PART 4 - Demo orders 13-16 and recipients/addresses of the sample orders
-- (former demo_orders.sql)
-- #####################################################################################

-- =========================================================
-- Demo orders from the Sprint 1 prototype (frontend/js/data.js), now in the database.
--
-- Orders 1-8 in schema.sql already ARE the prototype's demo orders (same products, couriers and
-- coordinates) - only the recipient and address were missing. This file:
--   1. adds recipient + address to every sample order (1-12),
--   2. adds the 4 prototype orders that were not in the database yet (13-16).
-- New orders created on the website get the next numbers (17, 18, ...).
--
-- Prices of 13-16: spec §5 with the default rates and the OSRM road distance from the depot
-- (2.50 + km x 0.40 + MAX(kg, m3 x 200) x 0.30), calculated with backend/services/PricingService.php.
-- Every order a courier can see is paid (WP1).
-- =========================================================

-- ---------------------------------------------------------
-- 1. Recipient and address for the existing sample orders
-- ---------------------------------------------------------
UPDATE orders o
JOIN (
              SELECT 1 AS id, 'João Costa' AS name,      'Avenida dos Aliados 45, Porto' AS address              -- prototype RR-1041
    UNION ALL SELECT 2,  'Inês Matos',       'Avenida da República 800, Matosinhos'                              -- RR-1030
    UNION ALL SELECT 3,  'Rui Gaio',         'Cais de Gaia 120, Vila Nova de Gaia'                               -- RR-1031
    UNION ALL SELECT 4,  'Filipa Foz',       'Avenida do Brasil 300, Foz do Douro, Porto'                        -- RR-1033
    UNION ALL SELECT 5,  'Ana Silva',        'Rua de Santa Catarina 120, Porto'                                  -- RR-1042
    UNION ALL SELECT 6,  'Tiago Ferreira',   'Rua de Costa Cabral 250, Porto'                                    -- RR-1043
    UNION ALL SELECT 7,  'Sofia Ramos',      'Rua de Diogo Botelho 200, Porto'
    UNION ALL SELECT 8,  'Marta Reis',       'Rua de Cedofeita 8, Porto'                                         -- RR-1039
    UNION ALL SELECT 9,  'Carlos Moreira',   'Rua Formosa 300, Porto'                                            -- WP2 sample (Bolhão)
    UNION ALL SELECT 10, 'Helena Sousa',     'Rua do Campo Alegre 830, Porto'                                    -- WP2 sample
    UNION ALL SELECT 11, 'Miguel Pinto',     'Avenida da Boavista 1200, Porto'                                   -- WP2 sample
    UNION ALL SELECT 12, 'Teresa Lima',      'Avenida Fernão de Magalhães 1800, Porto'                           -- WP2 sample (Antas)
) r ON r.id = o.order_id
SET o.recipient_name = r.name, o.delivery_address = r.address;

-- ---------------------------------------------------------
-- 2. The 4 prototype orders that were missing (all for Carla Cliente, client 1)
-- ---------------------------------------------------------
INSERT INTO product (product_id, client_id, description, category, weight_kg, volume_m3) VALUES
 (13, 1, 'Ceramic vase', 'Fragile',      4.00, 0.0200),
 (14, 1, 'Headphones',   'Electronics',  1.00, 0.0050),
 (15, 1, 'Desk lamp',    'Electronics',  2.00, 0.0200),
 (16, 1, 'Bookshelf',    'Other',       35.00, 0.4500);   -- volumetric 90 kg > 35 kg actual

-- Routes (WP2: every delivery belongs to a route)
INSERT INTO route (route_id, courier_id, vehicle_id, status, created_at, started_at, completed_at) VALUES
 -- Constantino's earlier trip on his moto (finished BEFORE order 1, so order 1 stays his last drop-off for WP3)
 (6, 2, 2, 'Completed',   NOW() - INTERVAL 4 DAY - INTERVAL 4 HOUR, NOW() - INTERVAL 3 DAY - INTERVAL 3 HOUR, NOW() - INTERVAL 3 DAY - INTERVAL 2 HOUR),
 -- Coraline is on the road right now
 (7, 5, 4, 'In Progress', NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 1 HOUR, NULL);

INSERT INTO orders (order_id, client_id, product_id, recipient_name, delivery_address, route_id, courier_id,
                    origin_lat, origin_lon, dest_lat, dest_lon, price, status, created_at, accepted_at, picked_up_at, completed_at) VALUES
 -- RR-1040: in Constantino's active route 5, together with order 5
 (13, 1, 13, 'Rita Alves',       'Rua das Flores 33, Porto',                 5, 2,
     41.178000, -8.598000, 41.143000, -8.614000,  5.91, 'In Progress',
     NOW() - INTERVAL 1 DAY - INTERVAL 1 HOUR, NOW() - INTERVAL 1 DAY, NOW() - INTERVAL 1 HOUR, NULL),
 -- RR-1036: delivered by Constantino on the moto 3 days ago
 (14, 1, 14, 'Pedro Lopes',      'Praça da Ribeira 2, Porto',                6, 2,
     41.178000, -8.598000, 41.140700, -8.613100,  5.14, 'Completed',
     NOW() - INTERVAL 4 DAY - INTERVAL 5 HOUR, NOW() - INTERVAL 4 DAY - INTERVAL 4 HOUR,
     NOW() - INTERVAL 3 DAY - INTERVAL 3 HOUR, NOW() - INTERVAL 3 DAY - INTERVAL 2 HOUR),
 -- RR-1034: Coraline is delivering it now
 (15, 1, 15, 'Duarte Leça',      'Rua Hintze Ribeiro 50, Leça da Palmeira', 7, 5,
     41.178000, -8.598000, 41.191000, -8.702000,  8.51, 'In Progress',
     NOW() - INTERVAL 3 HOUR, NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 1 HOUR, NULL),
 -- RR-1035: Cleopatra accepted it, not pooled into a route yet (WP2 "available orders")
 (16, 1, 16, 'Beatriz Boavista', 'Avenida da Boavista 1500, Porto',         NULL, 7,
     41.178000, -8.598000, 41.158000, -8.640000, 32.49, 'Initiated',
     NOW() - INTERVAL 2 HOUR, NOW() - INTERVAL 1 HOUR, NULL, NULL);

INSERT INTO proof_of_delivery (order_id, pod_type, file) VALUES (14, 'Photo', 'pod_14.jpg');

-- Paid (WP1): couriers only ever see paid orders
INSERT INTO payment (order_id, amount, type, gateway_reference, status, created_at, paid_at)
SELECT order_id, price, 'order', CONCAT('pi_seed_', order_id), 'paid', created_at, created_at
FROM orders
WHERE order_id BETWEEN 13 AND 16;

-- Accepted through the WP3 delivery proposals, within the 60-second window
INSERT INTO dispatch_offer (order_id, courier_id, distance_km, offered_at, expires_at, responded_at, status)
SELECT order_id, courier_id, NULL, accepted_at - INTERVAL 20 SECOND, accepted_at + INTERVAL 40 SECOND, accepted_at, 'Accepted'
FROM orders
WHERE order_id BETWEEN 13 AND 16;


-- #####################################################################################
-- PART 5 - WP4 Re-weighting & Return to Origin (weight_check)
-- (former wp4_reweighing.sql)
-- #####################################################################################

-- =========================================================
-- WP4 - Re-weighting & Return to Origin (RTO)
--
-- Flow:
--   Courier weighs the parcel at pickup (order 'Initiated' or 'In Progress')
--     real weight <= declared  -> outcome 'OK', nothing else changes
--     real weight >  declared  -> outcome 'RTO': the price is recalculated with the real weight
--                                 (spec §5: MAX(real kg, m³ x 200)), the order goes to 'RTO Hold'
--                                 and leaves the courier's route (the courier must not deliver it).
--   Client sees why and chooses:
--     pay the outstanding fee (extra weight charge + distance origin -> destination x rate_km)
--         -> 'Paid': order back to 'Initiated' for the same courier, product weight = real weight
--     or have the parcel returned -> 'Returned': order 'Returned'
-- =========================================================

-- One row per weighing. Fees are stored as they were calculated, so later rate changes
-- by the admin do not change what the client was asked to pay.
CREATE TABLE weight_check (
    check_id            INT AUTO_INCREMENT PRIMARY KEY,
    order_id            INT NOT NULL,
    courier_id          INT NULL,                -- who weighed it
    declared_kg         DECIMAL(8,2) NOT NULL,   -- weight the client entered
    measured_kg         DECIMAL(8,2) NOT NULL,   -- weight on the courier's scale
    volume_m3           DECIMAL(8,4) NOT NULL,
    order_status        VARCHAR(30)  NOT NULL,   -- 'Initiated' or 'In Progress' when it was weighed
    outcome             ENUM('OK','RTO') NOT NULL,
    -- Only filled for an RTO (spec §5 with the rates at the time of weighing):
    distance_km         DECIMAL(8,2) NULL,       -- origin -> destination (OSRM road, straight line if offline)
    rate_km             DECIMAL(6,2) NULL,
    rate_kg             DECIMAL(6,2) NULL,
    chargeable_before   DECIMAL(8,2) NULL,       -- MAX(declared kg, m³ x 200)
    chargeable_after    DECIMAL(8,2) NULL,       -- MAX(measured kg, m³ x 200)
    weight_fee          DECIMAL(10,2) NOT NULL DEFAULT 0,   -- extra weight charge
    distance_fee        DECIMAL(10,2) NOT NULL DEFAULT 0,   -- distance_km x rate_km
    total_fee           DECIMAL(10,2) NOT NULL DEFAULT 0,   -- what the client must pay
    resolution          ENUM('Open','Paid','Returned') NULL,   -- NULL for 'OK'
    checked_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    resolved_at         DATETIME NULL,
    -- At most ONE open RTO per order (NULLs do not count in a UNIQUE key)
    open_flag           TINYINT AS (IF(resolution = 'Open', 1, NULL)) STORED,
    UNIQUE KEY uq_weight_check_open (order_id, open_flag),
    FOREIGN KEY (order_id)   REFERENCES orders(order_id) ON DELETE CASCADE,
    FOREIGN KEY (courier_id) REFERENCES courier(user_id) ON DELETE SET NULL,
    INDEX idx_weight_check_order (order_id, check_id),
    CHECK (measured_kg > 0 AND declared_kg > 0),
    CHECK (order_status IN ('Initiated', 'In Progress')),
    CHECK ((outcome = 'OK' AND resolution IS NULL AND total_fee = 0)
        OR (outcome = 'RTO' AND resolution IS NOT NULL AND total_fee > 0)),
    CHECK (total_fee = weight_fee + distance_fee)
) ENGINE=InnoDB;


-- =========================================================
-- SAMPLE DATA
-- =========================================================

-- Order 15 (Coraline, In Progress): weighed at pickup, lighter than declared -> OK
INSERT INTO weight_check (order_id, courier_id, declared_kg, measured_kg, volume_m3, order_status, outcome, checked_at)
SELECT o.order_id, o.courier_id, p.weight_kg, 1.95, p.volume_m3, o.status, 'OK', o.picked_up_at
FROM orders o JOIN product p ON p.product_id = o.product_id
WHERE o.order_id = 15;

-- Order 16 (Cleopatra, Initiated, declared 35 kg): the scale says 41 kg -> RTO Hold.
-- Fees with the default rates (0.40 €/km, 0.30 €/kg), calculated by RtoService.php:
--   chargeable before MAX(35, 0.45 x 200 = 90) = 90 kg, after MAX(41, 90) = 90 kg -> weight fee 0.00
--   (the volume already decides the price), distance 4.16 km x 0.40 = 1.66 -> client pays 1.66
--   (4.16 km = straight line FEUP -> Boavista; a live weighing uses the OSRM road distance)
-- Shows the client's "on hold" box straight away (log in as client, Orders -> RR-1016).
INSERT INTO weight_check (order_id, courier_id, declared_kg, measured_kg, volume_m3, order_status, outcome,
                          distance_km, rate_km, rate_kg, chargeable_before, chargeable_after,
                          weight_fee, distance_fee, total_fee, resolution, checked_at)
SELECT o.order_id, o.courier_id, p.weight_kg, 41.00, p.volume_m3, o.status, 'RTO',
       4.16, 0.40, 0.30, 90.00, 90.00,
       0.00, 1.66, 1.66, 'Open', NOW() - INTERVAL 20 MINUTE
FROM orders o JOIN product p ON p.product_id = o.product_id
WHERE o.order_id = 16;

UPDATE orders SET status = 'RTO Hold', route_id = NULL WHERE order_id = 16;


-- #####################################################################################
-- PART 6 - Customer service requests (support_request)
-- (former support_requests.sql)
-- #####################################################################################

-- =========================================================
-- Customer service requests (7_customerservice.html -> staff page 5_staff.html)
--
-- Anyone can send a request (no login needed). It gets a timestamp and shows up for staff,
-- who mark it as handled. The tracking number is kept as the customer typed it (no foreign key:
-- a message may mention any number); the staff list shows the order's status when that order exists.
-- =========================================================

CREATE TABLE support_request (
    request_id      INT AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(100) NOT NULL,
    email           VARCHAR(150) NOT NULL,
    tracking_number VARCHAR(10)  NULL,                  -- what the customer typed, e.g. RR-1006 (= order 6)
    message         VARCHAR(2000) NOT NULL,
    status          ENUM('Open','Handled') NOT NULL DEFAULT 'Open',
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    handled_by      INT      NULL,
    handled_at      DATETIME NULL,
    FOREIGN KEY (handled_by) REFERENCES staff(user_id)   ON DELETE SET NULL,
    INDEX idx_support_status (status, created_at)
);

-- Two sample requests: one still open, one already handled by Sofia Staff (user 3)
INSERT INTO support_request (name, email, tracking_number, message, status, created_at, handled_by, handled_at) VALUES
('Carla Cliente', 'client@pdp.pt', 'RR-1001',
 'Hello, my parcel shows as delivered but I would like to see the proof of delivery. Thank you!',
 'Handled', NOW() - INTERVAL 2 DAY, 3, NOW() - INTERVAL 1 DAY),
('Rui Moreira', 'rui.moreira@example.com', NULL,
 'Do you also deliver to Vila Nova de Gaia on Saturdays? I want to send a small box to my mother.',
 'Open', NOW() - INTERVAL 3 HOUR, NULL, NULL);
