<?php
// DAL - customer service requests (table support_request, database/cms_database.sql, Part 6).
require_once __DIR__ . '/Database.php';

class SupportRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /** Saves a new request (status 'Open', created_at = now). Returns the new request_id. */
    public function insert(string $name, string $email, ?string $tracking, string $message): int
    {
        $stmt = $this->db->prepare(
            'INSERT INTO support_request (name, email, tracking_number, message) VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([$name, $email, $tracking, $message]);
        return (int) $this->db->lastInsertId();
    }

    /**
     * Every request, open ones first, newest first, with who handled it and - when the tracking number
     * belongs to an existing order (RR-1006 = order 6) - that order's id and status.
     */
    public function listAll(?int $requestId = null): array
    {
        $stmt = $this->db->prepare(
            "SELECT s.request_id, s.name, s.email, s.tracking_number, s.message, s.status,
                    s.created_at, s.handled_at, o.order_id, o.status AS order_status, u.name AS handled_by
             FROM support_request s
             LEFT JOIN orders o ON s.tracking_number IS NOT NULL
                               AND o.order_id = CAST(SUBSTRING(s.tracking_number, 4) AS SIGNED) - 1000
             LEFT JOIN user u   ON u.user_id  = s.handled_by
             WHERE (:id1 IS NULL OR s.request_id = :id2)
             ORDER BY FIELD(s.status, 'Open', 'Handled'), s.created_at DESC, s.request_id DESC"
        );
        $stmt->execute([':id1' => $requestId, ':id2' => $requestId]);
        return $stmt->fetchAll();
    }

    public function find(int $requestId): ?array
    {
        return $this->listAll($requestId)[0] ?? null;
    }

    /** Only changes a request that is still 'Open' (two staff members clicking at once: one wins). */
    public function markHandled(int $requestId, int $staffId): bool
    {
        $stmt = $this->db->prepare(
            "UPDATE support_request SET status = 'Handled', handled_by = ?, handled_at = NOW()
             WHERE request_id = ? AND status = 'Open'"
        );
        $stmt->execute([$staffId, $requestId]);
        return $stmt->rowCount() === 1;
    }
}
