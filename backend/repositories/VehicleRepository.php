<?php
// DAL - vehicles: the staff approval table (5_staff.html) and a courier registering a vehicle or renewing
// its documents (3_courier.html). The courier's vehicle list for routes is in RouteRepository.
require_once __DIR__ . '/Database.php';

class VehicleRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /**
     * Every vehicle with its courier, type, who reviewed it, the days left on both documents
     * and how many orders it carries on a route that is on the road now.
     */
    public function listAll(?int $vehicleId = null): array
    {
        $stmt = $this->db->prepare(
            "SELECT v.vehicle_id, v.license_plate, v.model, v.max_weight_kg, v.max_vol_m3,
                    v.insurance_expiry_date, v.inspection_expiry_date,
                    v.insurance_expiry_doc, v.inspection_expiry_doc, v.approval_status, v.created_at,
                    DATEDIFF(v.insurance_expiry_date,  CURDATE()) AS insurance_days_left,
                    DATEDIFF(v.inspection_expiry_date, CURDATE()) AS inspection_days_left,
                    t.type_name,
                    u.user_id AS courier_id, u.name AS courier_name, u.account_status AS courier_status,
                    r.name AS reviewed_by,
                    (SELECT COUNT(*) FROM orders o JOIN route rt ON rt.route_id = o.route_id
                      WHERE rt.vehicle_id = v.vehicle_id AND rt.status = 'In Progress'
                        AND o.status = 'In Progress') AS orders_on_route
             FROM vehicle v
             JOIN vehicle_type t ON t.type_id = v.type_id
             JOIN user u         ON u.user_id = v.courier_id
             LEFT JOIN user r    ON r.user_id = v.reviewed_by
             WHERE (:id1 IS NULL OR v.vehicle_id = :id2)
             ORDER BY FIELD(v.approval_status, 'Pending', 'Approved', 'Rejected'), v.license_plate"
        );
        $stmt->execute([':id1' => $vehicleId, ':id2' => $vehicleId]);
        return $stmt->fetchAll();
    }

    public function find(int $vehicleId): ?array
    {
        return $this->listAll($vehicleId)[0] ?? null;
    }

    /** Only changes a vehicle that is still 'Pending' (two staff members clicking at once: one wins). */
    public function review(int $vehicleId, string $status, int $staffId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicle SET approval_status = ?, reviewed_by = ? WHERE vehicle_id = ? AND approval_status = 'Pending'"
        );
        $stmt->execute([$status, $staffId, $vehicleId]);
        return $stmt->rowCount() === 1;
    }

    // -------------------------------------------------------------- courier: register / renew

    /** type_id and capacity of a vehicle type ('Van'), or null. */
    public function typeByName(string $name): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3 FROM vehicle_type WHERE LOWER(type_name) = LOWER(?)'
        );
        $stmt->execute([$name]);
        return $stmt->fetch() ?: null;
    }

    /** @return string[] e.g. ['Bike', 'Moto', 'Van', 'Truck'] */
    public function typeNames(): array
    {
        return $this->db->query('SELECT type_name FROM vehicle_type ORDER BY type_id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function plateTaken(string $plate): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicle WHERE license_plate = ?');
        $stmt->execute([$plate]);
        return (bool) $stmt->fetchColumn();
    }

    /** New vehicle, always 'Pending' until staff reviews it. Returns the new vehicle_id. */
    public function insert(array $v): int
    {
        $stmt = $this->db->prepare(
            "INSERT INTO vehicle (license_plate, type_id, courier_id, model, max_weight_kg, max_vol_m3,
                                  insurance_expiry_date, inspection_expiry_date,
                                  insurance_expiry_doc, inspection_expiry_doc, approval_status)
             VALUES (:plate, :type, :courier, :model, :kg, :m3, :ins, :insp, :doc1, :doc2, 'Pending')"
        );
        $stmt->execute([
            ':plate' => $v['license_plate'], ':type' => $v['type_id'], ':courier' => $v['courier_id'],
            ':model' => $v['model'], ':kg' => $v['max_weight_kg'], ':m3' => $v['max_vol_m3'],
            ':ins' => $v['insurance_expiry_date'], ':insp' => $v['inspection_expiry_date'],
            ':doc1' => $v['document'], ':doc2' => $v['document'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** New documents: the vehicle goes back to 'Pending' so staff checks it again. */
    public function renewDocuments(int $vehicleId, int $courierId, string $insurance, string $inspection, string $document): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE vehicle
             SET insurance_expiry_date = ?, inspection_expiry_date = ?,
                 insurance_expiry_doc = ?, inspection_expiry_doc = ?,
                 approval_status = 'Pending', reviewed_by = NULL
             WHERE vehicle_id = ? AND courier_id = ?"
        );
        $stmt->execute([$insurance, $inspection, $document, $document, $vehicleId, $courierId]);
        return $stmt->rowCount() === 1;
    }

    /** True while the vehicle is out on a route that has started. */
    public function onRouteNow(int $vehicleId): bool
    {
        $stmt = $this->db->prepare("SELECT 1 FROM route WHERE vehicle_id = ? AND status = 'In Progress' LIMIT 1");
        $stmt->execute([$vehicleId]);
        return (bool) $stmt->fetchColumn();
    }
}
