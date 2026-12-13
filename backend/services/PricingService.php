<?php
// BLL - Courier Order Pricing Model (spec §5).
//   Price = fee_base + distance_km × rate_km + MAX(actual kg, volume m³ × 200) × rate_kg
// Same calculation and rounding as pdpCalculatePrice() in frontend/js/data.js, so the price the
// client sees before ordering is exactly the price the server stores (and WP1 charges).
// Reusable by WP4 (RTO fee after re-weighting) and the admin dashboard.
require_once __DIR__ . '/../repositories/PricingRepository.php';

/** Business error with the HTTP code the API should answer with (same idea as the other services). */
class PricingException extends RuntimeException
{
    public function __construct(string $message, private int $httpCode = 400, private string $field = '')
    {
        parent::__construct($message);
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    /** Name of the wrong field (fee_base, rate_km, rate_kg), so the page can mark it. */
    public function getField(): string
    {
        return $this->field;
    }
}

class PricingService
{
    /** kg per m³ (= L × W × H in cm ÷ 5000), spec §5.1 */
    public const VOLUMETRIC_FACTOR = 200;

    /** Highest value the admin may set (same limits as the form on 4_admin.html). */
    public const LIMITS = [
        'fee_base' => ['label' => 'Base fee',    'max' => 1000],
        'rate_km'  => ['label' => 'Rate per km', 'max' => 100],
        'rate_kg'  => ['label' => 'Rate per kg', 'max' => 100],
    ];

    private PricingRepository $repo;

    public function __construct(?PricingRepository $repo = null)
    {
        $this->repo = $repo ?? new PricingRepository();
    }

    /** The admin's current rates: ['fee_base' => .., 'rate_km' => .., 'rate_kg' => ..] */
    public function rates(): array
    {
        $rates = $this->repo->getRates();
        if ($rates === null) {
            throw new RuntimeException('pricing_config has no rates (import database/cms_database.sql)');
        }
        return $rates;
    }

    /** The rates plus when / by whom they were last changed - for the admin form and the client's price preview. */
    public function current(): array
    {
        $info = $this->repo->getChangeInfo();
        return $this->rates() + [
            'updated_at' => $info['updated_at'] ?? null,
            'updated_by' => $info['updated_by'] ?? null,
        ];
    }

    /**
     * The admin changes the prices (spec §5 user story). Only new orders use them:
     * every existing order keeps the price it was created (and paid) with.
     * $input: ['fee_base' => 2.5, 'rate_km' => 0.4, 'rate_kg' => 0.3] (numbers or numeric strings)
     */
    public function updateRates(int $adminId, array $input): array
    {
        if (!$this->repo->isActiveAdmin($adminId)) {
            throw new PricingException('Only an active admin can change the prices', 403);
        }
        $values = [];
        foreach (self::LIMITS as $field => $limit) {
            $values[$field] = $this->amount($input[$field] ?? null, $field, $limit['label'], $limit['max']);
        }
        if (!$this->repo->updateRates($values['fee_base'], $values['rate_km'], $values['rate_kg'], $adminId)) {
            throw new RuntimeException('pricing_config has no rates (import database/cms_database.sql)');
        }
        return $this->current();
    }

    /** A money amount from 0 to $max with at most 2 decimals, returned as an exact string ("2.50"). */
    private function amount(mixed $value, string $field, string $label, int $max): string
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (is_float($value) || is_int($value)) {
            // JSON numbers: 0.4 must stay 0.4 (not 0.40000000000000002)
            $value = rtrim(rtrim(number_format((float) $value, 6, '.', ''), '0'), '.');
        }
        if (!is_string($value) || !preg_match('/^\d+(\.\d{1,2})?$/', $value)) {
            throw new PricingException($label . ' must be a number with at most 2 decimals (cents)', 400, $field);
        }
        if ((float) $value > $max) {
            throw new PricingException($label . ' must be between €0 and €' . $max, 400, $field);
        }
        return number_format((float) $value, 2, '.', '');
    }

    /**
     * Full price breakdown, e.g. quote(15, 3, 0.02) -> total 9.70 with the default rates (spec §5.2).
     * The distance and weight charges are each rounded to cents before adding, like the client page.
     */
    public function quote(float $distanceKm, float $weightKg, float $volumeM3, ?array $rates = null): array
    {
        $r = $rates ?? $this->rates();
        $volumetricKg   = $volumeM3 * self::VOLUMETRIC_FACTOR;
        $chargeableKg   = max($weightKg, $volumetricKg);
        $feeBase        = self::money($r['fee_base']);
        $distanceCharge = self::money($distanceKm * $r['rate_km']);
        $weightCharge   = self::money($chargeableKg * $r['rate_kg']);

        return [
            'fee_base'        => $feeBase,
            'distance_km'     => round($distanceKm, 2),
            'rate_km'         => $r['rate_km'],
            'distance_charge' => $distanceCharge,
            'weight_kg'       => $weightKg,
            'volumetric_kg'   => round($volumetricKg, 2),
            'chargeable_kg'   => round($chargeableKg, 2),
            'volumetric_wins' => $volumetricKg > $weightKg,
            'rate_kg'         => $r['rate_kg'],
            'weight_charge'   => $weightCharge,
            'total'           => self::money($feeBase + $distanceCharge + $weightCharge),
        ];
    }

    /** Rounds to cents exactly like JavaScript's Math.round(value * 100) / 100 (pdpRoundMoney). */
    public static function money(float $value): float
    {
        return floor($value * 100 + 0.5) / 100;
    }
}
