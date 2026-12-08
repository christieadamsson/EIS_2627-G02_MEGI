<?php
// DAL - SQL for the orders table (only what WP1 needs so far; teammates can add more methods).
require_once __DIR__ . '/Database.php';

class OrderRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    public function findById(int $orderId): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.client_id, o.price, o.status, p.description
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             WHERE o.order_id = :id'
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** All orders of one client, newest first, with product and courier (client page + WP1 test page). */
    public function findByClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.price, o.status, o.attempt, o.recipient_name, o.delivery_address,
                    o.origin_lat, o.origin_lon, o.dest_lat, o.dest_lon,
                    o.created_at, o.accepted_at, o.picked_up_at, o.completed_at,
                    p.description, p.category, p.weight_kg, p.volume_m3,
                    u.name AS courier_name,
                    v.license_plate, v.model AS vehicle_model, vt.type_name AS vehicle_type,
                    pod.pod_type
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             LEFT JOIN user u ON u.user_id = o.courier_id
             LEFT JOIN route r ON r.route_id = o.route_id
             LEFT JOIN vehicle v ON v.vehicle_id = r.vehicle_id
             LEFT JOIN vehicle_type vt ON vt.type_id = v.type_id
             LEFT JOIN proof_of_delivery pod ON pod.order_id = o.order_id
             WHERE o.client_id = :client
             ORDER BY o.order_id DESC'
        );
        $stmt->execute([':client' => $clientId]);
        return $stmt->fetchAll();
    }

    /** Saves the parcel (product table) and returns its product_id. */
    public function createProduct(int $clientId, string $description, string $category,
                                  float $weightKg, float $volumeM3): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO product (client_id, description, category, weight_kg, volume_m3)
             VALUES (:client, :description, :category, :weight, :volume)'
        );
        $stmt->execute([
            ':client'      => $clientId,
            ':description' => $description,
            ':category'    => $category,
            ':weight'      => number_format($weightKg, 2, '.', ''),
            ':volume'      => number_format($volumeM3, 4, '.', ''),
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Saves a new order in 'Awaiting Payment' (WP1: nobody sees it until it is paid)
     * and returns its order_id.
     */
    public function createOrder(int $clientId, int $productId, string $recipientName, string $deliveryAddress,
                                float $originLat, float $originLon, float $destLat, float $destLon, float $price): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO orders (client_id, product_id, recipient_name, delivery_address,
                                 origin_lat, origin_lon, dest_lat, dest_lon, price, status)
             VALUES (:client, :product, :recipient, :address, :olat, :olon, :dlat, :dlon, :price, 'Awaiting Payment')"
        );
        $stmt->execute([
            ':client'    => $clientId,
            ':product'   => $productId,
            ':recipient' => $recipientName,
            ':address'   => $deliveryAddress,
            ':olat'    => number_format($originLat, 6, '.', ''),
            ':olon'    => number_format($originLon, 6, '.', ''),
            ':dlat'    => number_format($destLat, 6, '.', ''),
            ':dlon'    => number_format($destLon, 6, '.', ''),
            ':price'   => number_format($price, 2, '.', ''),
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * The biggest weight and volume any vehicle type can carry (vehicle_type, from wp2_routes.sql).
     * A parcel above this could never be dispatched, so it is refused when ordering.
     */
    public function largestVehicleCapacity(): ?array
    {
        $row = $this->db->query('SELECT MAX(max_weight_kg) AS kg, MAX(max_vol_m3) AS m3 FROM vehicle_type')->fetch();
        if (!$row || $row['kg'] === null) {
            return null;
        }
        return ['kg' => (float) $row['kg'], 'm3' => (float) $row['m3']];
    }

    /**
     * user_id of an ACTIVE client with this username, or null.
     * TEMPORARY until the backend login exists (same idea as WP3's activeCourierIdByUsername).
     */
    public function activeClientIdByUsername(string $username): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT u.user_id FROM user u JOIN client c ON c.user_id = u.user_id
             WHERE u.username = :username AND u.account_status = 'active'"
        );
        $stmt->execute([':username' => $username]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /**
     * Changes the status only if the order is still in $fromStatus.
     * Returns false if the order was already moved on (safe against double requests).
     */
    public function updateStatus(int $orderId, string $fromStatus, string $toStatus): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders SET status = :to WHERE order_id = :id AND status = :from'
        );
        $stmt->execute([':to' => $toStatus, ':id' => $orderId, ':from' => $fromStatus]);
        return $stmt->rowCount() === 1;
    }
}
