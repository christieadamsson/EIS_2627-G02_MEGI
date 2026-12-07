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
}
