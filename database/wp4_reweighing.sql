-- =========================================================
-- WP4 - Re-weighting & Return to Origin (RTO)
-- Run LAST:  schema.sql -> wp1_payments.sql -> wp2_routes.sql -> demo_orders.sql -> wp4_reweighing.sql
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
USE cms;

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
