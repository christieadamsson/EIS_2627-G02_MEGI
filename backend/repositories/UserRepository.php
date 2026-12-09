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

    public function usernameExists(string $username): bool
    {
        return $this->exists('LOWER(username) = LOWER(?)', $username);
    }

    public function emailExists(string $email): bool
    {
        return $this->exists('LOWER(email) = LOWER(?)', $email);
    }

    public function citizenCardExists(string $citizenCard): bool
    {
        return $this->exists('citizen_card = ?', $citizenCard);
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

    private function exists(string $where, string $value): bool
    {
        $stmt = $this->db->prepare('SELECT 1 FROM user WHERE ' . $where . ' LIMIT 1');
        $stmt->execute([$value]);
        return (bool) $stmt->fetchColumn();
    }
}
