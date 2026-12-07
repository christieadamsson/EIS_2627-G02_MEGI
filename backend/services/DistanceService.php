<?php
// BLL helper - road distance between two GPS points via OSRM (spec §5: "via OpenStreetMap / OSRM API").
// Same source as the client page map (router.project-osrm.org). If OSRM cannot be reached, the
// straight-line (Haversine) distance is used, again like the client page, and 'source' says so.
// Reusable by WP4 (distance from origin to destination for the RTO fee).

class DistanceService
{
    private const OSRM_URL = 'https://router.project-osrm.org/route/v1/driving/';

    /** ['km' => 12.34, 'source' => 'road' | 'straight'] */
    public function between(float $fromLat, float $fromLon, float $toLat, float $toLon): array
    {
        $roadKm = $this->roadKm($fromLat, $fromLon, $toLat, $toLon);
        if ($roadKm !== null) {
            return ['km' => $roadKm, 'source' => 'road'];
        }
        return ['km' => self::straightKm($fromLat, $fromLon, $toLat, $toLon), 'source' => 'straight'];
    }

    /** Haversine distance in km (same formula as distanceKm() in client.js). */
    public static function straightKm(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $r = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLon = deg2rad($lon2 - $lon1);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $r * asin(sqrt($h));
    }

    /** Road distance from OSRM in km, or null if OSRM is unreachable or finds no route. */
    private function roadKm(float $fromLat, float $fromLon, float $toLat, float $toLon): ?float
    {
        // OSRM wants lon,lat;lon,lat
        $url = self::OSRM_URL . sprintf('%.6F,%.6F;%.6F,%.6F', $fromLon, $fromLat, $toLon, $toLat)
             . '?overview=false&steps=false';

        $ch = curl_init($url);
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_USERAGENT      => 'php-curl/' . PHP_MAJOR_VERSION,   // OSRM's server answers 403 without one
        ];
        if (defined('MG_CAINFO') && is_file(MG_CAINFO)) {
            $options[CURLOPT_CAINFO] = MG_CAINFO;   // MAMP's CA bundle; SSL verification stays ON
        }
        curl_setopt_array($ch, $options);
        $raw = curl_exec($ch);
        if ($raw === false) {
            error_log('OSRM unreachable: ' . curl_error($ch));
            return null;
        }
        $data = json_decode($raw, true);
        $metres = $data['routes'][0]['distance'] ?? null;
        if (($data['code'] ?? '') !== 'Ok' || !is_numeric($metres)) {
            error_log('OSRM gave no route: ' . substr($raw, 0, 200));
            return null;
        }
        return (float) $metres / 1000;
    }
}
