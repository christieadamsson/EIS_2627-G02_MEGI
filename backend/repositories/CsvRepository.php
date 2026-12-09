<?php
// DAL - SQL for the admin CSV import/export (spec §6 "CSV Import/Export").
// Every query with outside data is a prepared statement. No rules here (those are in CsvService).
// Orders are imported through OrderService/OrderRepository, so they are not created here.
require_once __DIR__ . '/Database.php';

class CsvRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    // ---------------------------------------------------------------- export

    /** Accounts (never the password hash). $role = null -> every role. */
    public function exportUsers(?string $role): array
    {
        $sql = 'SELECT user_id, username, name, email, phone, nif, citizen_card, role, account_status, created_at
                FROM user';
        if ($role === null) {
            return $this->db->query($sql . ' ORDER BY user_id')->fetchAll();
        }
        $stmt = $this->db->prepare($sql . ' WHERE role = :role ORDER BY user_id');
        $stmt->execute([':role' => $role]);
        return $stmt->fetchAll();
    }

    public function exportVehicles(): array
    {
        return $this->db->query(
            'SELECT v.vehicle_id, v.license_plate, t.type_name AS type, u.username AS courier_username, v.model,
                    v.max_weight_kg, v.max_vol_m3, v.insurance_expiry_date, v.inspection_expiry_date,
                    v.approval_status, v.created_at
             FROM vehicle v
             JOIN vehicle_type t ON t.type_id = v.type_id
             JOIN user u         ON u.user_id = v.courier_id
             ORDER BY v.vehicle_id'
        )->fetchAll();
    }

    public function exportOrders(): array
    {
        return $this->db->query(
            'SELECT o.order_id, cl.username AS client_username, o.recipient_name, o.delivery_address,
                    p.description, p.category, p.weight_kg, p.volume_m3,
                    o.origin_lat, o.origin_lon, o.dest_lat, o.dest_lon, o.price, o.status,
                    co.username AS courier_username, o.created_at, o.accepted_at, o.picked_up_at, o.completed_at
             FROM orders o
             JOIN product p  ON p.product_id = o.product_id
             JOIN user cl    ON cl.user_id = o.client_id
             LEFT JOIN user co ON co.user_id = o.courier_id
             ORDER BY o.order_id'
        )->fetchAll();
    }

    // ---------------------------------------------------------------- lookups

    /** Is this username / email / citizen card already used? (case-insensitive, like the login) */
    public function accountTaken(string $username, string $email, string $citizenCard): array
    {
        $stmt = $this->db->prepare(
            'SELECT
                EXISTS (SELECT 1 FROM user WHERE LOWER(username) = LOWER(:u)) AS username,
                EXISTS (SELECT 1 FROM user WHERE LOWER(email)    = LOWER(:e)) AS email,
                EXISTS (SELECT 1 FROM user WHERE citizen_card    = :c)        AS citizen_card'
        );
        $stmt->execute([':u' => $username, ':e' => $email, ':c' => $citizenCard]);
        return array_map('boolval', $stmt->fetch());
    }

    /** user_id of a user with this username and role (any status), or null. */
    public function userIdByUsername(string $username, string $role): ?int
    {
        $stmt = $this->db->prepare('SELECT user_id FROM user WHERE username = :u AND role = :r');
        $stmt->execute([':u' => $username, ':r' => $role]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    /** The vehicle type with its capacity, by name (case-insensitive), or null. */
    public function vehicleTypeByName(string $name): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT type_id, type_name, max_weight_kg, max_vol_m3 FROM vehicle_type WHERE LOWER(type_name) = LOWER(:n)'
        );
        $stmt->execute([':n' => $name]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function vehicleTypeNames(): array
    {
        return $this->db->query('SELECT type_name FROM vehicle_type ORDER BY type_id')->fetchAll(PDO::FETCH_COLUMN);
    }

    public function plateTaken(string $plate): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM vehicle WHERE license_plate = :p');
        $stmt->execute([':p' => $plate]);
        return (bool) $stmt->fetchColumn();
    }

    // ---------------------------------------------------------------- import

    /** Inserts an account and returns its user_id. The password arrives already hashed. */
    public function insertUser(array $u): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO user (name, username, email, phone, nif, citizen_card, password_hash, role, account_status)
             VALUES (:name, :username, :email, :phone, :nif, :cc, :hash, :role, :status)'
        );
        $stmt->execute([
            ':name' => $u['name'], ':username' => $u['username'], ':email' => $u['email'],
            ':phone' => $u['phone'], ':nif' => $u['nif'], ':cc' => $u['citizen_card'],
            ':hash' => $u['password_hash'], ':role' => $u['role'], ':status' => $u['account_status'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** The role's own row (client / courier / staff): every account is in user AND in its role table. */
    public function insertRoleRow(string $role, int $userId, ?int $approvedBy): void
    {
        $sql = match ($role) {
            'client'  => 'INSERT INTO client (user_id) VALUES (:id)',
            'courier' => 'INSERT INTO courier (user_id, approved_by) VALUES (:id, :by)',
            'staff'   => 'INSERT INTO staff (user_id, approved_by) VALUES (:id, :by)',
        };
        $params = [':id' => $userId];
        if ($role !== 'client') {
            $params[':by'] = $approvedBy;
        }
        $this->db->prepare($sql)->execute($params);
    }

    /** Inserts a vehicle and returns its id. Capacity is copied from the vehicle type. */
    public function insertVehicle(array $v): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO vehicle (license_plate, type_id, courier_id, model, max_weight_kg, max_vol_m3,
                                  insurance_expiry_date, inspection_expiry_date, approval_status)
             VALUES (:plate, :type, :courier, :model, :kg, :m3, :ins, :insp, :status)'
        );
        $stmt->execute([
            ':plate' => $v['license_plate'], ':type' => $v['type_id'], ':courier' => $v['courier_id'],
            ':model' => $v['model'], ':kg' => $v['max_weight_kg'], ':m3' => $v['max_vol_m3'],
            ':ins' => $v['insurance_expiry_date'], ':insp' => $v['inspection_expiry_date'],
            ':status' => $v['approval_status'],
        ]);
        return (int) $this->db->lastInsertId();
    }

    /** A courier without an active vehicle gets this one (WP2/WP3 need one to carry orders). */
    public function setActiveVehicleIfNone(int $courierId, int $vehicleId): void
    {
        $stmt = $this->db->prepare(
            'UPDATE courier SET active_vehicle_id = :v WHERE user_id = :c AND active_vehicle_id IS NULL'
        );
        $stmt->execute([':v' => $vehicleId, ':c' => $courierId]);
    }
}
