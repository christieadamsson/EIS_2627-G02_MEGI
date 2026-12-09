<?php
// DAL - SQL for the admin analytics dashboard (spec §6 "Backoffice").
// Only counts and sums: no rules here (those are in StatsService).
// The queries take no user input; the one that does (the admin's username) is a prepared statement.
require_once __DIR__ . '/Database.php';

class StatsRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /** Number of orders per status: ['Completed' => 5, 'In Progress' => 2, ...] */
    public function ordersByStatus(): array
    {
        $rows = $this->db->query(
            'SELECT status, COUNT(*) AS total FROM orders GROUP BY status'
        )->fetchAll();
        return array_map('intval', array_column($rows, 'total', 'status'));
    }

    /** Number of accounts per role and status: [['role' => 'courier', 'account_status' => 'active', 'total' => 4], ...] */
    public function usersByRoleAndStatus(): array
    {
        return $this->db->query(
            'SELECT role, account_status, COUNT(*) AS total FROM user GROUP BY role, account_status'
        )->fetchAll();
    }

    /**
     * Approved vehicles per type. LEFT JOIN: a type without vehicles still appears (with 0).
     * [['type_name' => 'Bike', 'total' => 0], ...]
     */
    public function approvedVehiclesByType(): array
    {
        return $this->db->query(
            "SELECT t.type_name, COUNT(v.vehicle_id) AS total
             FROM vehicle_type t
             LEFT JOIN vehicle v ON v.type_id = t.type_id AND v.approval_status = 'Approved'
             GROUP BY t.type_id, t.type_name
             ORDER BY t.type_id"
        )->fetchAll();
    }

    /** Vehicles per approval status: ['Approved' => 5, 'Pending' => 1, ...] */
    public function vehiclesByApproval(): array
    {
        $rows = $this->db->query(
            'SELECT approval_status, COUNT(*) AS total FROM vehicle GROUP BY approval_status'
        )->fetchAll();
        return array_map('intval', array_column($rows, 'total', 'approval_status'));
    }

    /**
     * Insurance/inspection documents of approved vehicles: already expired, or expiring within $days.
     * ['expired' => 1, 'expiring' => 2] (a vehicle with both documents expired counts twice).
     */
    public function documentAlerts(int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT
                SUM((insurance_expiry_date < CURDATE()) + (inspection_expiry_date < CURDATE())) AS expired,
                SUM((insurance_expiry_date  BETWEEN CURDATE() AND CURDATE() + INTERVAL :d1 DAY) +
                    (inspection_expiry_date BETWEEN CURDATE() AND CURDATE() + INTERVAL :d2 DAY)) AS expiring
             FROM vehicle
             WHERE approval_status = 'Approved'"
        );
        $stmt->execute([':d1' => $days, ':d2' => $days]);
        $row = $stmt->fetch();
        return ['expired' => (int) $row['expired'], 'expiring' => (int) $row['expiring']];
    }

    /**
     * Money received per month (successful payments only, including WP4 RTO adjustments),
     * from the first day of the month $months-1 months ago. ['2026-11' => 120.50, ...]
     */
    public function paidByMonth(int $months): array
    {
        $stmt = $this->db->prepare(
            "SELECT DATE_FORMAT(paid_at, '%Y-%m') AS month, SUM(amount) AS total
             FROM payment
             WHERE status = 'paid'
               AND paid_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01') - INTERVAL :m MONTH
             GROUP BY month
             ORDER BY month"
        );
        $stmt->execute([':m' => $months - 1]);
        return array_map('floatval', array_column($stmt->fetchAll(), 'total', 'month'));
    }

    /** All money ever received (successful payments). */
    public function paidTotal(): float
    {
        return (float) $this->db->query(
            "SELECT COALESCE(SUM(amount), 0) FROM payment WHERE status = 'paid'"
        )->fetchColumn();
    }

    /** Delivery speed: average minutes from "courier accepted" to "delivered", or null if nothing was delivered. */
    public function averageDeliveryMinutes(): ?float
    {
        $value = $this->db->query(
            "SELECT AVG(TIMESTAMPDIFF(MINUTE, accepted_at, completed_at))
             FROM orders
             WHERE status = 'Completed' AND accepted_at IS NOT NULL AND completed_at IS NOT NULL"
        )->fetchColumn();
        return $value === null ? null : (float) $value;
    }

    /** WP4: how many orders were weighed, and how many of them went to Return to Origin. */
    public function rtoCounts(): array
    {
        $row = $this->db->query(
            "SELECT COUNT(DISTINCT order_id) AS weighed,
                    COUNT(DISTINCT CASE WHEN outcome = 'RTO' THEN order_id END) AS rto
             FROM weight_check"
        )->fetch();
        return ['weighed' => (int) $row['weighed'], 'rto' => (int) $row['rto']];
    }

    /** Orders delivered per day since $days-1 days ago: ['2026-12-09' => 3, ...] */
    public function deliveredPerDay(int $days): array
    {
        $stmt = $this->db->prepare(
            "SELECT DATE(completed_at) AS day, COUNT(*) AS total
             FROM orders
             WHERE status = 'Completed' AND completed_at >= CURDATE() - INTERVAL :d DAY
             GROUP BY day"
        );
        $stmt->execute([':d' => $days - 1]);
        return array_map('intval', array_column($stmt->fetchAll(), 'total', 'day'));
    }

    // -------------------------------------------------------------- public homepage (spec §3)

    /**
     * Routes made today: created today (planned, running or finished), and how many of them are finished.
     * ['created' => 3, 'completed' => 1]
     */
    public function routesToday(): array
    {
        $row = $this->db->query(
            "SELECT COUNT(*) AS created, COALESCE(SUM(status = 'Completed'), 0) AS completed
             FROM route
             WHERE created_at >= CURDATE() AND created_at < CURDATE() + INTERVAL 1 DAY"
        )->fetch();
        return ['created' => (int) $row['created'], 'completed' => (int) $row['completed']];
    }

    /** Couriers whose account is active (approved and not disabled). */
    public function activeCouriers(): int
    {
        return (int) $this->db->query(
            "SELECT COUNT(*) FROM courier c JOIN user u ON u.user_id = c.user_id WHERE u.account_status = 'active'"
        )->fetchColumn();
    }

    // -------------------------------------------------------------- who asks

    /** user_id of an ACTIVE admin with this username, or null. TODO(login): only needed until login exists. */
    public function activeAdminIdByUsername(string $username): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT user_id FROM user WHERE username = :u AND role = 'admin' AND account_status = 'active'"
        );
        $stmt->execute([':u' => $username]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function isActiveAdmin(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM user WHERE user_id = :id AND role = 'admin' AND account_status = 'active'"
        );
        $stmt->execute([':id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }
}
