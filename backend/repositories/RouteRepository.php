<?php
// DAL - all SQL for WP2 (route pooling): routes, the orders inside them and the courier's vehicle.
// Only prepared statements (PDO placeholders): user input never becomes part of the SQL text.
// No business rules here: RouteService.php decides, this class only reads and writes.
require_once __DIR__ . '/Database.php';

class RouteRepository
{
    private PDO $db;

    /** Columns every order list returns (same shape for the frontend everywhere). */
    private const ORDER_COLUMNS =
        'o.order_id, o.route_id, o.courier_id, o.status, o.attempt, o.price,
         o.origin_lat, o.origin_lon, o.dest_lat, o.dest_lon,
         o.created_at, o.accepted_at, o.picked_up_at, o.completed_at,
         p.description, p.category, p.weight_kg, p.volume_m3';

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    // ---------------------------------------------------------
    // Courier and vehicles
    // ---------------------------------------------------------

    /**
     * The courier with their active vehicle and its TYPE limits (WP2: capacity comes from vehicle_type).
     * $lock = true locks the courier row until the transaction ends, so two requests of the same
     * courier (e.g. a double click) are handled one after the other.
     */
    public function findCourier(int $courierId, bool $lock = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT c.user_id AS courier_id, u.name, u.account_status, c.active_vehicle_id
             FROM courier c
             JOIN user u ON u.user_id = c.user_id
             WHERE c.user_id = :id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $courierId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** user_id of an ACTIVE courier with this username, or null (temporary demo login, like WP3). */
    public function activeCourierIdByUsername(string $username): ?int
    {
        $stmt = $this->db->prepare(
            'SELECT u.user_id FROM user u JOIN courier c ON c.user_id = u.user_id
             WHERE u.username = :username AND u.account_status = \'active\''
        );
        $stmt->execute([':username' => $username]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** All vehicles of a courier, with the capacity of their type and whether the documents are valid today. */
    public function findVehiclesOfCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT v.vehicle_id, v.license_plate, v.model, v.approval_status,
                    v.insurance_expiry_date, v.inspection_expiry_date,
                    (v.insurance_expiry_date  >= CURDATE()) AS insurance_valid,
                    (v.inspection_expiry_date >= CURDATE()) AS inspection_valid,
                    t.type_id, t.type_name, t.max_weight_kg, t.max_vol_m3
             FROM vehicle v
             JOIN vehicle_type t ON t.type_id = v.type_id
             WHERE v.courier_id = :courier
             ORDER BY v.vehicle_id'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    public function setActiveVehicle(int $courierId, int $vehicleId): void
    {
        $stmt = $this->db->prepare('UPDATE courier SET active_vehicle_id = :vehicle WHERE user_id = :courier');
        $stmt->execute([':vehicle' => $vehicleId, ':courier' => $courierId]);
    }

    // ---------------------------------------------------------
    // Routes
    // ---------------------------------------------------------

    /** The courier's active route (Planned or In Progress) - there is at most one (unique key in the DB). */
    public function findActiveRoute(int $courierId, bool $lock = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT r.route_id, r.courier_id, r.vehicle_id, r.status, r.created_at, r.started_at
             FROM route r
             WHERE r.courier_id = :courier AND r.status IN (\'Planned\', \'In Progress\')' .
            ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':courier' => $courierId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function createRoute(int $courierId, int $vehicleId): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO route (courier_id, vehicle_id, status) VALUES (:courier, :vehicle, \'Planned\')'
        );
        $stmt->execute([':courier' => $courierId, ':vehicle' => $vehicleId]);
        return (int) $this->db->lastInsertId();
    }

    public function setRouteVehicle(int $routeId, int $vehicleId): void
    {
        $stmt = $this->db->prepare('UPDATE route SET vehicle_id = :vehicle WHERE route_id = :route');
        $stmt->execute([':vehicle' => $vehicleId, ':route' => $routeId]);
    }

    /** Only an empty Planned route is deleted (the courier removed every order again). */
    public function deleteEmptyPlannedRoute(int $routeId): void
    {
        $stmt = $this->db->prepare(
            'DELETE FROM route
             WHERE route_id = :route AND status = \'Planned\'
               AND NOT EXISTS (SELECT 1 FROM orders o WHERE o.route_id = :route2)'
        );
        $stmt->execute([':route' => $routeId, ':route2' => $routeId]);
    }

    /**
     * Cumulative load of a route: number of open orders and the SUM of their weight and volume.
     * Sums are returned as exact DECIMAL strings by MySQL.
     */
    public function routeLoad(int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT COUNT(o.order_id) AS order_count,
                    COALESCE(SUM(p.weight_kg), 0) AS weight_kg,
                    COALESCE(SUM(p.volume_m3), 0) AS volume_m3
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             WHERE o.route_id = :route AND o.status IN (\'Initiated\', \'In Progress\')'
        );
        $stmt->execute([':route' => $routeId]);
        return $stmt->fetch();
    }

    /** Starts a Planned route: the route and all its pooled orders go "In Progress" (picked up now). */
    public function startRoute(int $routeId, int $vehicleId): int
    {
        $route = $this->db->prepare(
            'UPDATE route SET status = \'In Progress\', started_at = NOW(), vehicle_id = :vehicle
             WHERE route_id = :route AND status = \'Planned\''
        );
        $route->execute([':vehicle' => $vehicleId, ':route' => $routeId]);
        if ($route->rowCount() !== 1) {
            return 0;
        }
        $orders = $this->db->prepare(
            'UPDATE orders SET status = \'In Progress\', picked_up_at = NOW()
             WHERE route_id = :route AND status = \'Initiated\''
        );
        $orders->execute([':route' => $routeId]);
        return $orders->rowCount();
    }

    /** Closes the route when no open order is left in it. Returns true if it was closed now. */
    public function completeRouteIfDone(int $routeId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE route SET status = \'Completed\', completed_at = NOW()
             WHERE route_id = :route AND status = \'In Progress\'
               AND NOT EXISTS (SELECT 1 FROM orders o
                               WHERE o.route_id = :route2 AND o.status IN (\'Initiated\', \'In Progress\'))'
        );
        $stmt->execute([':route' => $routeId, ':route2' => $routeId]);
        return $stmt->rowCount() === 1;
    }

    // ---------------------------------------------------------
    // Orders
    // ---------------------------------------------------------

    /**
     * Locks the given orders and returns them with weight, volume and whether another courier
     * currently holds an open WP3 offer for them. The IN (...) list is built from placeholders only.
     */
    public function findOrdersForPooling(array $orderIds, int $courierId): array
    {
        $placeholders = implode(', ', array_fill(0, count($orderIds), '?'));
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.status, o.courier_id, o.route_id, p.weight_kg, p.volume_m3,
                    EXISTS (SELECT 1 FROM dispatch_offer f
                            WHERE f.order_id = o.order_id AND f.status = \'Offered\'
                              AND f.expires_at >= NOW() AND f.courier_id <> ?) AS offered_to_other
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             WHERE o.order_id IN (' . $placeholders . ')
             FOR UPDATE'
        );
        $stmt->execute(array_merge([$courierId], array_values($orderIds)));
        return $stmt->fetchAll();
    }

    /**
     * Puts an order into a route. The WHERE repeats the availability rule, so the update only happens
     * if nobody else took the order in the meantime. Returns false otherwise.
     */
    public function assignOrderToRoute(int $orderId, int $routeId, int $courierId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders
             SET route_id = :route, courier_id = :courier, status = \'Initiated\',
                 accepted_at = COALESCE(accepted_at, NOW())
             WHERE order_id = :id AND route_id IS NULL
               AND (   (status = \'Pending\'   AND courier_id IS NULL)
                    OR (status = \'Initiated\' AND courier_id = :courier2))'
        );
        $stmt->execute([':route' => $routeId, ':courier' => $courierId, ':id' => $orderId, ':courier2' => $courierId]);
        return $stmt->rowCount() === 1;
    }

    /** WP3 link: an open offer of this order to this courier counts as accepted once the courier pools it. */
    public function acceptOwnOffer(int $orderId, int $courierId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE dispatch_offer SET status = \'Accepted\', responded_at = NOW()
             WHERE order_id = :order AND courier_id = :courier AND status = \'Offered\''
        );
        $stmt->execute([':order' => $orderId, ':courier' => $courierId]);
    }

    /**
     * Gives an order back to the dispatch queue ('Pending', no courier, no route).
     * $fromStatus guards the transition; $newAttempt counts a failed delivery attempt (cancel).
     */
    public function releaseOrder(int $orderId, int $routeId, string $fromStatus, bool $newAttempt): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders
             SET status = \'Pending\', courier_id = NULL, route_id = NULL,
                 accepted_at = NULL, picked_up_at = NULL,
                 attempt = attempt + :inc
             WHERE order_id = :id AND route_id = :route AND status = :from'
        );
        $stmt->execute([':inc' => $newAttempt ? 1 : 0, ':id' => $orderId, ':route' => $routeId, ':from' => $fromStatus]);
        return $stmt->rowCount() === 1;
    }

    /** Marks a delivered order as Completed (only if it is still In Progress in that route). */
    public function completeOrder(int $orderId, int $routeId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders SET status = \'Completed\', completed_at = NOW()
             WHERE order_id = :id AND route_id = :route AND status = \'In Progress\''
        );
        $stmt->execute([':id' => $orderId, ':route' => $routeId]);
        return $stmt->rowCount() === 1;
    }

    public function saveProofOfDelivery(int $orderId, string $type, ?string $file): void
    {
        $stmt = $this->db->prepare(
            'INSERT INTO proof_of_delivery (order_id, pod_type, file) VALUES (:order, :type, :file)'
        );
        $stmt->execute([':order' => $orderId, ':type' => $type, ':file' => $file]);
    }

    /** One order of a route (used to check what the courier asks to change). */
    public function findOrderInRoute(int $orderId, int $routeId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.status FROM orders o WHERE o.order_id = :id AND o.route_id = :route'
        );
        $stmt->execute([':id' => $orderId, ':route' => $routeId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    // ---------------------------------------------------------
    // Lists for the courier page
    // ---------------------------------------------------------

    /** Open orders of a route, oldest first. */
    public function ordersOfRoute(int $routeId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             WHERE o.route_id = :route AND o.status IN (\'Initiated\', \'In Progress\')
             ORDER BY o.accepted_at, o.order_id'
        );
        $stmt->execute([':route' => $routeId]);
        return $stmt->fetchAll();
    }

    /**
     * Orders this courier may pool: paid ('Pending') and free - not offered to another courier right now
     * (WP3) - or already accepted by this courier but not in a route yet. Unpaid orders never appear (WP1).
     */
    public function availableOrders(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::ORDER_COLUMNS . '
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             WHERE o.route_id IS NULL
               AND (   (o.status = \'Pending\' AND o.courier_id IS NULL
                        AND NOT EXISTS (SELECT 1 FROM dispatch_offer f
                                        WHERE f.order_id = o.order_id AND f.status = \'Offered\'
                                          AND f.expires_at >= NOW() AND f.courier_id <> :courier))
                    OR (o.status = \'Initiated\' AND o.courier_id = :courier2))
             ORDER BY o.created_at, o.order_id'
        );
        $stmt->execute([':courier' => $courierId, ':courier2' => $courierId]);
        return $stmt->fetchAll();
    }

    /** The courier's delivered orders, newest first, with the proof of delivery type and vehicle. */
    public function completedOrders(int $courierId, int $limit = 50): array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::ORDER_COLUMNS . ', pod.pod_type, v.license_plate
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             LEFT JOIN proof_of_delivery pod ON pod.order_id = o.order_id
             LEFT JOIN route r   ON r.route_id = o.route_id
             LEFT JOIN vehicle v ON v.vehicle_id = r.vehicle_id
             WHERE o.courier_id = :courier AND o.status = \'Completed\'
             ORDER BY o.completed_at DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':courier', $courierId, PDO::PARAM_INT);
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    /** Every open (paid) order of every courier, so colleagues can see who has what. */
    public function openDeliveries(): array
    {
        $stmt = $this->db->query(
            'SELECT ' . self::ORDER_COLUMNS . ', u.name AS courier_name, v.license_plate
             FROM orders o
             JOIN product p     ON p.product_id = o.product_id
             LEFT JOIN user u    ON u.user_id = o.courier_id
             LEFT JOIN route r   ON r.route_id = o.route_id
             LEFT JOIN vehicle v ON v.vehicle_id = r.vehicle_id
             WHERE o.status IN (\'Pending\', \'Initiated\', \'In Progress\')
             ORDER BY o.created_at'
        );
        return $stmt->fetchAll();
    }

    /** Number of orders in the system that couriers can see (paid ones). */
    public function countPaidOrders(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM orders WHERE status <> \'Awaiting Payment\'')->fetchColumn();
    }
}
