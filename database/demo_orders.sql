-- =========================================================
-- Demo orders from the Sprint 1 prototype (frontend/js/data.js), now in the database.
-- Run LAST:  schema.sql -> wp1_payments.sql -> wp2_routes.sql -> demo_orders.sql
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
USE cms;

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
