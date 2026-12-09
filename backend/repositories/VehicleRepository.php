<?php
// DAL - vehicles for the staff approval table (5_staff.html). The courier's own vehicle queries are in RouteRepository.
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
}
