<?php
// BLL - Courier Order Pricing Model (spec §5).
//   Price = fee_base + distance_km × rate_km + MAX(actual kg, volume m³ × 200) × rate_kg
// Same calculation and rounding as pdpCalculatePrice() in frontend/js/data.js, so the price the
// client sees before ordering is exactly the price the server stores (and WP1 charges).
// Reusable by WP4 (RTO fee after re-weighting) and the admin dashboard.
require_once __DIR__ . '/../repositories/PricingRepository.php';

class PricingService
{
    /** kg per m³ (= L × W × H in cm ÷ 5000), spec §5.1 */
    public const VOLUMETRIC_FACTOR = 200;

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
            throw new RuntimeException('pricing_config has no rates (import schema.sql)');
        }
        return $rates;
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
