<?php
// DAL - user accounts (table user + the role tables client / courier / staff / admin).
// The only place with SQL for accounts. Rules (passwords, who may log in) are in AuthService.
require_once __DIR__ . '/Database.php';

class UserRepository
{
    private PDO $db;

    /** Columns that are safe to send to the browser (never password_hash). */
    private const PUBLIC_COLUMNS = 'user_id, name, username, email, phone, nif, citizen_card, role, account_status, created_at';

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /** For login only: includes password_hash. Email is compared without case. */
    public function findByEmailWithHash(string $email): ?array
    {
        $stmt = $this->db->prepare(
            'SELECT ' . self::PUBLIC_COLUMNS . ', password_hash FROM user WHERE LOWER(email) = LOWER(?)'
        );
        $stmt->execute([$email]);
        return $stmt->fetch() ?: null;
    }

    public function findById(int $userId): ?array
    {
        $stmt = $this->db->prepare('SELECT ' . self::PUBLIC_COLUMNS . ' FROM user WHERE user_id = ?');
        $stmt->execute([$userId]);
        return $stmt->fetch() ?: null;
    }

    // $exceptId: the account being edited does not count
    public function usernameExists(string $username, ?int $exceptId = null): bool
    {
        return $this->exists('LOWER(username) = LOWER(?)', $username, $exceptId);
    }

    public function emailExists(string $email, ?int $exceptId = null): bool
    {
        return $this->exists('LOWER(email) = LOWER(?)', $email, $exceptId);
    }

    public function citizenCardExists(string $citizenCard, ?int $exceptId = null): bool
    {
        return $this->exists('citizen_card = ?', $citizenCard, $exceptId);
    }

    /**
     * New account + its row in the role table, in one transaction.
     * $passwordHash must already be a password_hash() value.
     */
    public function create(array $user, string $passwordHash): int
    {
        return Database::transaction(function () use ($user, $passwordHash) {
            $stmt = $this->db->prepare(
                'INSERT INTO user (name, username, email, phone, nif, citizen_card, password_hash, role, account_status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([
                $user['name'], $user['username'], $user['email'], $user['phone'], $user['nif'],
                $user['citizen_card'], $passwordHash, $user['role'], $user['account_status'],
            ]);
            $id = (int) $this->db->lastInsertId();

            // Role table name comes from a fixed list, never from the request
            $tables = ['client' => 'client', 'courier' => 'courier', 'staff' => 'staff', 'admin' => 'admin'];
            $this->db->prepare('INSERT INTO ' . $tables[$user['role']] . ' (user_id) VALUES (?)')->execute([$id]);
            return $id;
        });
    }

    /** Used when password_needs_rehash() says the stored hash uses old settings. */
    public function updatePasswordHash(int $userId, string $passwordHash): void
    {
        $this->db->prepare('UPDATE user SET password_hash = ? WHERE user_id = ?')->execute([$passwordHash, $userId]);
    }

    // ---------- managing accounts (admin -> staff, staff -> couriers / clients) ----------

    /**
     * All accounts of one role, with who approved them and a few counts for the list:
     *   courier: vehicles, approved_vehicles, on_route (orders on the road now), delivered, unfinished
     *   client:  orders, open_orders
     * $role comes from a fixed list in AccountService, never straight from the request.
     */
    public function listByRole(string $role): array
    {
        $extra = match ($role) {
            'courier' => ",
                ap.name AS approved_by,
                (SELECT COUNT(*) FROM vehicle v WHERE v.courier_id = u.user_id) AS vehicles,
                (SELECT COUNT(*) FROM vehicle v WHERE v.courier_id = u.user_id AND v.approval_status = 'Approved') AS approved_vehicles,
                (SELECT COUNT(*) FROM orders o WHERE o.courier_id = u.user_id AND o.status = 'In Progress') AS on_route,
                (SELECT COUNT(*) FROM orders o WHERE o.courier_id = u.user_id AND o.status = 'Completed') AS delivered
             FROM user u
             LEFT JOIN courier c ON c.user_id = u.user_id
             LEFT JOIN user ap   ON ap.user_id = c.approved_by",
            'staff' => ",
                ap.name AS approved_by
             FROM user u
             LEFT JOIN staff s ON s.user_id = u.user_id
             LEFT JOIN user ap ON ap.user_id = s.approved_by",
            'client' => ",
                (SELECT COUNT(*) FROM orders o WHERE o.client_id = u.user_id) AS orders,
                (SELECT COUNT(*) FROM orders o WHERE o.client_id = u.user_id
                    AND o.status NOT IN ('Completed', 'Returned', 'Cancelled')) AS open_orders
             FROM user u",
        };
        $stmt = $this->db->prepare(
            'SELECT u.user_id, u.name, u.username, u.email, u.phone, u.nif, u.citizen_card, u.role,
                    u.account_status, u.created_at' . $extra . '
             WHERE u.role = ?
             ORDER BY u.name'
        );
        $stmt->execute([$role]);
        return $stmt->fetchAll();
    }

    /** Name of the person who approved this staff member / courier (null if nobody or other roles). */
    public function approvedByName(int $userId, string $role): ?string
    {
        $tables = ['staff' => 'staff', 'courier' => 'courier'];
        if (!isset($tables[$role])) {
            return null;
        }
        $stmt = $this->db->prepare(
            'SELECT ap.name FROM ' . $tables[$role] . ' r JOIN user ap ON ap.user_id = r.approved_by WHERE r.user_id = ?'
        );
        $stmt->execute([$userId]);
        $name = $stmt->fetchColumn();
        return $name === false ? null : $name;
    }

    public function setStatus(int $userId, string $status): void
    {
        $this->db->prepare('UPDATE user SET account_status = ? WHERE user_id = ?')->execute([$status, $userId]);
    }

    /** Remembers who approved a staff member (an admin) or a courier (a staff member). */
    public function setApprovedBy(int $userId, string $role, int $approverId): void
    {
        $tables = ['staff' => 'staff', 'courier' => 'courier'];
        if (isset($tables[$role])) {
            $this->db->prepare('UPDATE ' . $tables[$role] . ' SET approved_by = ? WHERE user_id = ?')
                     ->execute([$approverId, $userId]);
        }
    }

    /** Personal details. 'username' is only changed when it is in $d (the account owner on "My account"). */
    public function updateDetails(int $userId, array $d): void
    {
        $columns = ['name', 'email', 'phone', 'nif', 'citizen_card'];
        if (array_key_exists('username', $d)) {
            $columns[] = 'username';
        }
        $set = implode(', ', array_map(fn ($c) => $c . ' = ?', $columns));
        $values = array_map(fn ($c) => $d[$c], $columns);
        $values[] = $userId;
        $this->db->prepare('UPDATE user SET ' . $set . ' WHERE user_id = ?')->execute($values);
    }

    /**
     * Deletes an account (the role row and a courier's vehicles go with it: ON DELETE CASCADE).
     * Fails with a PDOException 23000 when the account has history (orders, routes) - AccountService
     * then says "disable instead", so no delivery history is ever lost.
     */
    public function delete(int $userId): void
    {
        $this->db->prepare('DELETE FROM user WHERE user_id = ?')->execute([$userId]);
    }

    /**
     * True when other records point to this account, so deleting it would lose history:
     *   staff:   couriers they approved, vehicles they reviewed, customer requests they handled
     *   courier: orders they took, routes, re-weighing checks
     *   client:  products / orders they created
     * Some of these foreign keys are ON DELETE SET NULL / CASCADE, so the database alone would NOT stop it.
     */
    public function hasHistory(int $userId, string $role): bool
    {
        $checks = [
            'staff'   => ['SELECT 1 FROM courier WHERE approved_by = :id', 'SELECT 1 FROM vehicle WHERE reviewed_by = :id',
                          'SELECT 1 FROM support_request WHERE handled_by = :id'],
            'courier' => ['SELECT 1 FROM orders WHERE courier_id = :id', 'SELECT 1 FROM route WHERE courier_id = :id',
                          'SELECT 1 FROM weight_check WHERE courier_id = :id'],
            'client'  => ['SELECT 1 FROM product WHERE client_id = :id', 'SELECT 1 FROM orders WHERE client_id = :id'],
        ];
        foreach ($checks[$role] ?? [] as $sql) {
            $stmt = $this->db->prepare($sql . ' LIMIT 1');
            $stmt->execute([':id' => $userId]);
            if ($stmt->fetchColumn()) {
                return true;
            }
        }
        return false;
    }

    /** Orders a courier still has to finish: accepted, on the road, or held after re-weighing. */
    public function unfinishedCourierOrders(int $courierId): int
    {
        $stmt = $this->db->prepare(
            "SELECT COUNT(*) FROM orders WHERE courier_id = ? AND status IN ('Initiated', 'In Progress', 'RTO Hold')"
        );
        $stmt->execute([$courierId]);
        return (int) $stmt->fetchColumn();
    }

    private function exists(string $where, string $value, ?int $exceptId): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE ' . $where . ' AND user_id <> ? LIMIT 1');
        $stmt->execute([$value, $exceptId ?? 0]);
        return (bool) $stmt->fetchColumn();
    }
}
