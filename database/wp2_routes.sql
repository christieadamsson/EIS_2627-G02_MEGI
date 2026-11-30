-- =========================================================
-- WP2 - Route Pooling & Merging (1:N Route-Order)
-- Run AFTER schema.sql and wp1_payments.sql (phpMyAdmin -> cms -> SQL tab).
--
-- A courier combines several orders into ONE route. The backend (RouteService.php)
-- checks that the total weight (kg) and volume (m³) of all orders in the route stay
-- within the limits of the courier's vehicle TYPE (vehicle_type table, as the spec says).
--
-- Route status flow:  Planned (courier is pooling orders) -> In Progress (started) -> Completed
-- Order status inside a route:  Initiated (pooled) -> In Progress (route started) -> Completed
-- =========================================================
USE cms;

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
