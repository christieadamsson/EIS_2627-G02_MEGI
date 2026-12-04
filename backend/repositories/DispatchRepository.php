<?php
// DAL - SQL for WP3 (Dynamic Dispatch Queue & Proximity Allocation).
// Every query is a prepared statement (PDO placeholders), never string-built SQL.
// The same queries can be tried by hand in database/wp3_queries.sql.
// Capacity comes from the vehicle TYPE (vehicle_type.max_weight_kg / max_vol_m3, added by
// database/wp2_routes.sql) – the same limits WP2 uses for route pooling, as the spec says.
require_once __DIR__ . '/Database.php';

class DispatchRepository
{
    /** FEUP depot: the location of a courier who has not delivered anything yet. */
    public const DEPOT_LAT = 41.178000;
    public const DEPOT_LON = -8.598000;

    /** Order statuses that use space in a courier's vehicle. */
    private const LOADED = "'Initiated', 'In Progress'";

    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    // ---------------------------------------------------------------- expiry

    /**
     * Marks offers whose 60 seconds are over as 'Expired'.
     * Returns the order ids that need a new courier.
     */
    public function expireOldOffers(): array
    {
        $ids = $this->db->query(
            "SELECT DISTINCT order_id FROM dispatch_offer
             WHERE status = 'Offered' AND expires_at < NOW()"
        )->fetchAll(PDO::FETCH_COLUMN);

        $this->db->exec(
            "UPDATE dispatch_offer
             SET status = 'Expired', responded_at = expires_at
             WHERE status = 'Offered' AND expires_at < NOW()"
        );
        return array_map('intval', $ids);
    }

    // ----------------------------------------------------- finding a courier

    /** Paid orders that nobody has and that are not offered to anyone right now. */
    public function ordersWaitingForOffer(): array
    {
        return array_map('intval', $this->db->query(
            "SELECT o.order_id FROM orders o
             WHERE o.status = 'Pending' AND o.courier_id IS NULL
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer f
                               WHERE f.order_id = o.order_id AND f.status = 'Offered')
             ORDER BY o.created_at, o.order_id"
        )->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * THE dispatch query: the courier nearest to the order's pickup who may get it.
     *  - account active; active vehicle approved, insurance and inspection not expired
     *  - enough free weight AND volume for this order on top of what they already carry
     *  - no open offer right now, and never asked about this order before
     *  - location = last drop-off (view courier_last_dropoff), or the depot if none
     *  - distance = Haversine formula in km
     * Returns ['courier_id' => .., 'name' => .., 'distance_km' => ..] or null.
     */
    public function findNearestEligibleCourier(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT c.user_id AS courier_id, u.name,
                    ROUND(6371 * 2 * ASIN(SQRT(
                        POWER(SIN(RADIANS(o.origin_lat - COALESCE(d.lat, :lat1)) / 2), 2) +
                        COS(RADIANS(COALESCE(d.lat, :lat2))) * COS(RADIANS(o.origin_lat)) *
                        POWER(SIN(RADIANS(o.origin_lon - COALESCE(d.lon, :lon1)) / 2), 2)
                    )), 2) AS distance_km
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             JOIN courier c
             JOIN user u    ON u.user_id = c.user_id AND u.account_status = 'active'
             JOIN vehicle v ON v.vehicle_id = c.active_vehicle_id
                           AND v.approval_status = 'Approved'
                           AND v.insurance_expiry_date  >= CURDATE()
                           AND v.inspection_expiry_date >= CURDATE()
             JOIN vehicle_type t ON t.type_id = v.type_id
             LEFT JOIN courier_last_dropoff d ON d.courier_id = c.user_id
             WHERE o.order_id = :order
               AND o.status = 'Pending' AND o.courier_id IS NULL
               AND (SELECT COALESCE(SUM(p2.weight_kg), 0) FROM orders o2
                    JOIN product p2 ON p2.product_id = o2.product_id
                    WHERE o2.courier_id = c.user_id AND o2.status IN (" . self::LOADED . ")) + p.weight_kg <= t.max_weight_kg
               AND (SELECT COALESCE(SUM(p2.volume_m3), 0) FROM orders o2
                    JOIN product p2 ON p2.product_id = o2.product_id
                    WHERE o2.courier_id = c.user_id AND o2.status IN (" . self::LOADED . ")) + p.volume_m3 <= t.max_vol_m3
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer x WHERE x.courier_id = c.user_id AND x.status = 'Offered')
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer x WHERE x.courier_id = c.user_id AND x.order_id = o.order_id)
             ORDER BY distance_km, c.user_id
             LIMIT 1"
        );
        $stmt->execute([
            ':lat1' => self::DEPOT_LAT, ':lat2' => self::DEPOT_LAT, ':lon1' => self::DEPOT_LON,
            ':order' => $orderId,
        ]);
        $row = $stmt->fetch();
        return $row ? ['courier_id' => (int) $row['courier_id'], 'name' => $row['name'],
                       'distance_km' => (float) $row['distance_km']] : null;
    }

    /**
     * Does this order still fit in the courier's active vehicle TYPE (weight AND volume)?
     * Checked again when the courier accepts. Same limits as WP2's route pooling.
     */
    public function courierCanCarry(int $courierId, int $orderId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT
                (SELECT COALESCE(SUM(p2.weight_kg), 0) FROM orders o2 JOIN product p2 ON p2.product_id = o2.product_id
                 WHERE o2.courier_id = c.user_id AND o2.status IN (" . self::LOADED . ")) + p.weight_kg <= t.max_weight_kg
             AND
                (SELECT COALESCE(SUM(p2.volume_m3), 0) FROM orders o2 JOIN product p2 ON p2.product_id = o2.product_id
                 WHERE o2.courier_id = c.user_id AND o2.status IN (" . self::LOADED . ")) + p.volume_m3 <= t.max_vol_m3
                AS fits
             FROM courier c
             JOIN vehicle v      ON v.vehicle_id = c.active_vehicle_id
             JOIN vehicle_type t ON t.type_id = v.type_id
             JOIN orders o       ON o.order_id = :order
             JOIN product p ON p.product_id = o.product_id
             WHERE c.user_id = :courier"
        );
        $stmt->execute([':order' => $orderId, ':courier' => $courierId]);
        return (bool) $stmt->fetchColumn();
    }

    // ---------------------------------------------------------------- offers

    /**
     * Sends a 60-second offer. Written as ONE statement that only inserts if the order and
     * the courier have no open offer, so two requests at the same time cannot create two offers.
     * Returns the new offer id, or null if nothing was inserted.
     */
    public function createOffer(int $orderId, int $courierId, float $distanceKm, int $seconds): ?int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO dispatch_offer (order_id, courier_id, distance_km, offered_at, expires_at)
             SELECT :order, :courier, :distance, NOW(), NOW() + INTERVAL :seconds SECOND
             FROM DUAL
             WHERE NOT EXISTS (SELECT 1 FROM dispatch_offer WHERE order_id = :order2 AND status = 'Offered')
               AND NOT EXISTS (SELECT 1 FROM dispatch_offer WHERE courier_id = :courier2 AND status = 'Offered')"
        );
        $stmt->execute([
            ':order' => $orderId, ':courier' => $courierId, ':distance' => $distanceKm, ':seconds' => $seconds,
            ':order2' => $orderId, ':courier2' => $courierId,
        ]);
        return $stmt->rowCount() === 1 ? (int) $this->db->lastInsertId() : null;
    }

    /** The courier's open offer with everything the courier page shows (incl. where the courier is), or null. */
    public function findOpenOfferForCourier(int $courierId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT f.offer_id, f.order_id, f.distance_km,
                    GREATEST(TIMESTAMPDIFF(SECOND, NOW(), f.expires_at), 0) AS seconds_left,
                    p.description, p.category, p.weight_kg, p.volume_m3,
                    o.origin_lat, o.origin_lon, o.dest_lat, o.dest_lon,
                    COALESCE(d.lat, :lat) AS courier_lat, COALESCE(d.lon, :lon) AS courier_lon,
                    d.courier_id IS NULL AS courier_at_depot
             FROM dispatch_offer f
             JOIN orders o  ON o.order_id = f.order_id
             JOIN product p ON p.product_id = o.product_id
             LEFT JOIN courier_last_dropoff d ON d.courier_id = f.courier_id
             WHERE f.courier_id = :courier AND f.status = 'Offered' AND f.expires_at >= NOW()
             ORDER BY f.offered_at DESC
             LIMIT 1"
        );
        $stmt->execute([':courier' => $courierId, ':lat' => self::DEPOT_LAT, ':lon' => self::DEPOT_LON]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function findOffer(int $offerId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT offer_id, order_id, courier_id, status, expires_at >= NOW() AS still_open
             FROM dispatch_offer WHERE offer_id = :id'
        );
        $stmt->execute([':id' => $offerId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Closes an open offer as 'Accepted' or 'Declined'. Only works while the offer belongs to
     * this courier, is still 'Offered' and (for accepting) the 60 seconds are not over.
     */
    public function respondToOffer(int $offerId, int $courierId, string $newStatus): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE dispatch_offer
             SET status = :status, responded_at = NOW()
             WHERE offer_id = :id AND courier_id = :courier AND status = 'Offered'
               AND (:status2 = 'Declined' OR expires_at >= NOW())"
        );
        $stmt->execute([':status' => $newStatus, ':status2' => $newStatus, ':id' => $offerId, ':courier' => $courierId]);
        return $stmt->rowCount() === 1;
    }

    /** Gives the order to the courier – only if it is still paid and free (no double assignment). */
    public function assignOrder(int $orderId, int $courierId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE orders
             SET courier_id = :courier, status = 'Initiated', accepted_at = NOW()
             WHERE order_id = :id AND status = 'Pending' AND courier_id IS NULL"
        );
        $stmt->execute([':courier' => $courierId, ':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    // ---------------------------------------------------------- shared list

    /** Every open order with who has it: Waiting / Offered to X (seconds left) / Taken by X. */
    public function board(): array
    {
        return $this->db->query(
            "SELECT o.order_id, o.status, p.description, p.weight_kg, p.volume_m3,
                    o.dest_lat, o.dest_lon, o.created_at, o.accepted_at,
                    cu.user_id AS courier_id, cu.name AS courier_name,
                    fu.user_id AS offered_to_id, fu.name AS offered_to_name,
                    GREATEST(TIMESTAMPDIFF(SECOND, NOW(), f.expires_at), 0) AS offer_seconds_left
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             LEFT JOIN user cu ON cu.user_id = o.courier_id
             LEFT JOIN dispatch_offer f ON f.order_id = o.order_id AND f.status = 'Offered' AND f.expires_at >= NOW()
             LEFT JOIN user fu ON fu.user_id = f.courier_id
             WHERE o.status IN ('Pending', 'Initiated', 'In Progress')
             ORDER BY (o.courier_id IS NOT NULL), o.created_at, o.order_id"
        )->fetchAll();
    }

    // -------------------------------------------------------------- couriers

    /** user_id of an ACTIVE courier with this username, or null. */
    public function activeCourierIdByUsername(string $username): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT u.user_id FROM user u JOIN courier c ON c.user_id = u.user_id
             WHERE u.username = :username AND u.account_status = 'active'"
        );
        $stmt->execute([':username' => $username]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function isActiveCourier(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM user u JOIN courier c ON c.user_id = u.user_id
             WHERE u.user_id = :id AND u.account_status = 'active'"
        );
        $stmt->execute([':id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }
}
