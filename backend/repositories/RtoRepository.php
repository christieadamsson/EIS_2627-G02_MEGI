<?php
// DAL - all SQL for WP4 (re-weighting and Return to Origin): the weight_check table and the
// order changes that go with it. Only prepared statements (PDO placeholders).
// No business rules here: RtoService.php decides, this class only reads and writes.
require_once __DIR__ . '/Database.php';

class RtoRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /**
     * The order with its parcel and route status, or null.
     * $lock = true locks the order row until the transaction ends (no double weighing / paying).
     */
    public function findOrder(int $orderId, bool $lock = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.client_id, o.courier_id, o.route_id, o.status, o.price,
                    o.origin_lat, o.origin_lon, o.dest_lat, o.dest_lon,
                    p.product_id, p.description, p.weight_kg, p.volume_m3,
                    r.status AS route_status
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             LEFT JOIN route r ON r.route_id = o.route_id
             WHERE o.order_id = :id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Saves one weighing and returns its check_id. $fees is empty for outcome 'OK'. */
    public function createCheck(array $order, int $courierId, float $measuredKg, string $outcome, array $fees = []): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO weight_check (order_id, courier_id, declared_kg, measured_kg, volume_m3, order_status, outcome,
                                       distance_km, rate_km, rate_kg, chargeable_before, chargeable_after,
                                       weight_fee, distance_fee, total_fee, resolution)
             VALUES (:order_id, :courier_id, :declared, :measured, :volume, :status, :outcome,
                     :distance, :rate_km, :rate_kg, :before, :after,
                     :weight_fee, :distance_fee, :total_fee, :resolution)'
        );
        $money = fn(string $key) => isset($fees[$key]) ? number_format($fees[$key], 2, '.', '') : null;
        $stmt->execute([
            ':order_id'     => (int) $order['order_id'],
            ':courier_id'   => $courierId,
            ':declared'     => $order['weight_kg'],
            ':measured'     => number_format($measuredKg, 2, '.', ''),
            ':volume'       => $order['volume_m3'],
            ':status'       => $order['status'],
            ':outcome'      => $outcome,
            ':distance'     => $money('distance_km'),
            ':rate_km'      => $money('rate_km'),
            ':rate_kg'      => $money('rate_kg'),
            ':before'       => $money('chargeable_before'),
            ':after'        => $money('chargeable_after'),
            ':weight_fee'   => $money('weight_fee') ?? '0.00',
            ':distance_fee' => $money('distance_fee') ?? '0.00',
            ':total_fee'    => $money('total_fee') ?? '0.00',
            ':resolution'   => $outcome === 'RTO' ? 'Open' : null,
        ]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Puts the order on hold and takes it out of its route (the courier must not deliver it).
     * Only if it is still in $fromStatus. Returns false if another request changed it first.
     */
    public function holdOrder(int $orderId, string $fromStatus): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders SET status = \'RTO Hold\', route_id = NULL
             WHERE order_id = :id AND status = :from'
        );
        $stmt->execute([':id' => $orderId, ':from' => $fromStatus]);
        return $stmt->rowCount() === 1;
    }

    /** The open RTO of an order (resolution 'Open'), or null. */
    public function findOpenCheck(int $orderId, bool $lock = false): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT * FROM weight_check WHERE order_id = :id AND resolution = \'Open\'' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Closes an open RTO as 'Paid' or 'Returned'. False if it was not open any more. */
    public function resolveCheck(int $checkId, string $resolution): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE weight_check SET resolution = :resolution, resolved_at = NOW()
             WHERE check_id = :id AND resolution = \'Open\''
        );
        $stmt->execute([':resolution' => $resolution, ':id' => $checkId]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Fee paid: the order goes back to its courier as 'Initiated' (not in a route), so the courier
     * can pool it again (WP2 "Available orders"). False if it was not on hold any more.
     */
    public function releaseOrder(int $orderId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders SET status = \'Initiated\' WHERE order_id = :id AND status = \'RTO Hold\''
        );
        $stmt->execute([':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    /** Client chose the return: the parcel goes back to the sender. */
    public function returnOrder(int $orderId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE orders SET status = \'Returned\' WHERE order_id = :id AND status = \'RTO Hold\''
        );
        $stmt->execute([':id' => $orderId]);
        return $stmt->rowCount() === 1;
    }

    /** From now on the parcel counts with its real weight (vehicle capacity, WP2/WP3). */
    public function setProductWeight(int $productId, float $weightKg): void
    {
        $stmt = $this->db->prepare('UPDATE product SET weight_kg = :kg WHERE product_id = :id');
        $stmt->execute([':kg' => number_format($weightKg, 2, '.', ''), ':id' => $productId]);
    }

    /** Orders of this courier waiting on hold (open RTO), with the reason. */
    public function holdsOfCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT o.order_id, o.recipient_name, o.delivery_address, p.description,
                    w.declared_kg, w.measured_kg, w.total_fee, w.checked_at
             FROM orders o
             JOIN product p ON p.product_id = o.product_id
             JOIN weight_check w ON w.order_id = o.order_id AND w.resolution = \'Open\'
             WHERE o.courier_id = :courier AND o.status = \'RTO Hold\'
             ORDER BY w.checked_at'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    /** Latest weighing of each order this courier is carrying or about to carry. */
    public function latestChecksOfCourier(int $courierId): array
    {
        $stmt = $this->db->prepare(
            'SELECT w.order_id, w.measured_kg, w.outcome, w.resolution, w.checked_at
             FROM weight_check w
             JOIN orders o ON o.order_id = w.order_id
             WHERE o.courier_id = :courier AND o.status IN (\'Initiated\', \'In Progress\')
               AND w.check_id = (SELECT MAX(w2.check_id) FROM weight_check w2 WHERE w2.order_id = w.order_id)'
        );
        $stmt->execute([':courier' => $courierId]);
        return $stmt->fetchAll();
    }

    /** Latest RTO (open or closed) of each of this client's orders. */
    public function latestRtoOfClient(int $clientId): array
    {
        $stmt = $this->db->prepare(
            'SELECT w.*
             FROM weight_check w
             JOIN orders o ON o.order_id = w.order_id
             WHERE o.client_id = :client
               AND w.check_id = (SELECT MAX(w2.check_id) FROM weight_check w2
                                 WHERE w2.order_id = w.order_id AND w2.outcome = \'RTO\')'
        );
        $stmt->execute([':client' => $clientId]);
        return $stmt->fetchAll();
    }
}
