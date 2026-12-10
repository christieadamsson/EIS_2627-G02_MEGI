<?php
// DAL - the pricing rates the admin can change (pricing_config, one row) - spec §5.
require_once __DIR__ . '/Database.php';

class PricingRepository
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::get();
    }

    /** ['fee_base' => 2.5, 'rate_km' => 0.4, 'rate_kg' => 0.3], or null if the row is missing. */
    public function getRates(): ?array
    {
        $row = $this->db->query('SELECT fee_base, rate_km, rate_kg FROM pricing_config WHERE config_id = 1')->fetch();
        if (!$row) {
            return null;
        }
        return [
            'fee_base' => (float) $row['fee_base'],
            'rate_km'  => (float) $row['rate_km'],
            'rate_kg'  => (float) $row['rate_kg'],
        ];
    }

    /** When the rates were last changed and by whom: ['updated_at' => '2026-12-09 22:41:00', 'updated_by' => 'António Admin' | null] */
    public function getChangeInfo(): ?array
    {
        $row = $this->db->query(
            'SELECT p.updated_at, u.name AS updated_by
             FROM pricing_config p
             LEFT JOIN user u ON u.user_id = p.updated_by
             WHERE p.config_id = 1'
        )->fetch();
        return $row ?: null;
    }

    /** Saves new rates (amounts as exact strings like "2.50"). Returns false if the row is missing. */
    public function updateRates(string $feeBase, string $rateKm, string $rateKg, int $adminId): bool
    {
        $stmt = $this->db->prepare(
            'UPDATE pricing_config
             SET fee_base = :fee_base, rate_km = :rate_km, rate_kg = :rate_kg,
                 updated_by = :admin, updated_at = CURRENT_TIMESTAMP
             WHERE config_id = 1'
        );
        $stmt->execute([':fee_base' => $feeBase, ':rate_km' => $rateKm, ':rate_kg' => $rateKg, ':admin' => $adminId]);
        // rowCount() is 0 when the same values are saved again, so check that the row exists instead
        return $stmt->rowCount() === 1 || $this->getRates() !== null;
    }

    /** True if this user is an admin with an active account (only admins may change prices). */
    public function isActiveAdmin(int $userId): bool
    {
        $stmt = $this->db->prepare(
            "SELECT 1 FROM user u JOIN admin a ON a.user_id = u.user_id
             WHERE u.user_id = :id AND u.role = 'admin' AND u.account_status = 'active'"
        );
        $stmt->execute([':id' => $userId]);
        return (bool) $stmt->fetchColumn();
    }
}
