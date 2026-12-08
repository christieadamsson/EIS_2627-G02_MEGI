<?php
// BLL - client orders: create a shipment and list the client's own orders.
// No SQL here: database work goes through the repositories (DAL).
// Requires config/config.php to be loaded first.
//
// Rules:
//  - A new order always starts as 'Awaiting Payment' (WP1): couriers only see it after payment.
//  - The price is calculated HERE from the admin's rates (pricing_config) and the OSRM road
//    distance - never taken from the browser - and stored with the order, so later rate
//    changes do not change it.
//  - A parcel bigger than the biggest vehicle type could never be delivered, so it is refused.
require_once __DIR__ . '/../repositories/Database.php';
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/PricingService.php';
require_once __DIR__ . '/DistanceService.php';

/** Business error with the HTTP code (and the form field, if any) the API should answer with. */
class OrderException extends RuntimeException
{
    public function __construct(string $message, private int $httpCode = 400, private ?string $field = null)
    {
        parent::__construct($message);
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    public function getField(): ?string
    {
        return $this->field;
    }
}

class OrderService
{
    /** Same choices as the Category list on 2_client.html */
    public const CATEGORIES = ['Documents', 'Electronics', 'Clothing', 'Food', 'Fragile', 'Other'];

    private OrderRepository $orders;
    private PricingService $pricing;
    private DistanceService $distance;

    public function __construct(
        ?OrderRepository $orders = null,
        ?PricingService $pricing = null,
        ?DistanceService $distance = null
    ) {
        $this->orders   = $orders   ?? new OrderRepository();
        $this->pricing  = $pricing  ?? new PricingService();
        $this->distance = $distance ?? new DistanceService();
    }

    /**
     * Creates a shipment for this client and returns the new order with its price breakdown.
     * $input (from the JSON body):
     *   recipient_name, delivery_address, description, category,
     *   weight_kg, length_cm, width_cm, height_cm, origin {lat, lon}, destination {lat, lon}
     */
    public function createOrder(int $clientId, array $input): array
    {
        // Same minimum lengths as the form checks in client.js (2 and 5 characters)
        $recipient = trim((string) ($input['recipient_name'] ?? ''));
        if (mb_strlen($recipient) < 2 || mb_strlen($recipient) > 100) {
            throw new OrderException('Enter the recipient name (2–100 characters)', 400, 'recipient_name');
        }
        $address = trim((string) ($input['delivery_address'] ?? ''));
        if (mb_strlen($address) < 5 || mb_strlen($address) > 200) {
            throw new OrderException('Enter the delivery address (5–200 characters)', 400, 'delivery_address');
        }

        $description = trim((string) ($input['description'] ?? ''));
        if ($description === '' || mb_strlen($description) > 150) {
            throw new OrderException('Describe the parcel (1–150 characters)', 400, 'description');
        }
        $category = (string) ($input['category'] ?? '');
        if (!in_array($category, self::CATEGORIES, true)) {
            throw new OrderException('Choose a category', 400, 'category');
        }

        $weightKg = $this->positive($input['weight_kg'] ?? null, 'weight_kg', 'Weight');
        $lengthCm = $this->positive($input['length_cm'] ?? null, 'length_cm', 'Length');
        $widthCm  = $this->positive($input['width_cm'] ?? null, 'width_cm', 'Width');
        $heightCm = $this->positive($input['height_cm'] ?? null, 'height_cm', 'Height');
        $volumeM3 = $lengthCm * $widthCm * $heightCm / 1000000;

        [$oLat, $oLon] = $this->point($input['origin'] ?? null, 'origin');
        [$dLat, $dLon] = $this->point($input['destination'] ?? null, 'destination');
        if (abs($oLat - $dLat) < 0.00001 && abs($oLon - $dLon) < 0.00001) {
            throw new OrderException('Origin and destination are the same place', 400, 'destination');
        }

        $largest = $this->orders->largestVehicleCapacity();
        if ($largest !== null && $weightKg > $largest['kg']) {
            throw new OrderException(sprintf('Too heavy: our biggest vehicle carries %.0f kg', $largest['kg']), 422, 'weight_kg');
        }
        if ($largest !== null && $volumeM3 > $largest['m3']) {
            throw new OrderException(sprintf('Too big: our biggest vehicle carries %.2f m³', $largest['m3']), 422, 'length_cm');
        }

        // Price from the server's own data only (spec §5)
        $distance = $this->distance->between($oLat, $oLon, $dLat, $dLon);
        $quote = $this->pricing->quote($distance['km'], $weightKg, $volumeM3);
        $quote['distance_source'] = $distance['source'];

        // Volume is stored with 4 decimals; a tiny parcel must not become 0 m³
        $storedVolume = max(round($volumeM3, 4), 0.0001);

        // Parcel + order together, or neither
        $orderId = Database::transaction(function () use (
            $clientId, $recipient, $address, $description, $category, $weightKg, $storedVolume,
            $oLat, $oLon, $dLat, $dLon, $quote
        ) {
            $productId = $this->orders->createProduct($clientId, $description, $category, $weightKg, $storedVolume);
            return $this->orders->createOrder($clientId, $productId, $recipient, $address,
                                              $oLat, $oLon, $dLat, $dLon, $quote['total']);
        });

        return [
            'order_id' => $orderId,
            'status'   => 'Awaiting Payment',
            'price'    => $quote['total'],
            'quote'    => $quote,
        ];
    }

    /** The client's own orders, newest first, ready for the client page. */
    public function ordersForClient(int $clientId): array
    {
        return array_map(function (array $o): array {
            return [
                'order_id'     => (int) $o['order_id'],
                'status'       => $o['status'],
                'price'        => $o['price'] === null ? null : (float) $o['price'],
                'can_pay'      => $o['status'] === 'Awaiting Payment' && $o['price'] !== null,   // WP1: show the Pay button
                'attempt'      => (int) $o['attempt'],
                'recipient'    => $o['recipient_name'],
                'address'      => $o['delivery_address'],
                'product'      => [
                    'description' => $o['description'],
                    'category'    => $o['category'],
                    'weight_kg'   => (float) $o['weight_kg'],
                    'volume_m3'   => (float) $o['volume_m3'],
                ],
                'origin'       => ['lat' => (float) $o['origin_lat'], 'lon' => (float) $o['origin_lon']],
                'destination'  => ['lat' => (float) $o['dest_lat'],   'lon' => (float) $o['dest_lon']],
                'courier'      => $o['courier_name'],
                'vehicle'      => $o['license_plate'] === null ? null : [
                    'plate' => $o['license_plate'],
                    'type'  => $o['vehicle_type'],
                    'model' => $o['vehicle_model'],
                ],
                'pod_type'     => $o['pod_type'],
                'created_at'   => $o['created_at'],
                'accepted_at'  => $o['accepted_at'],
                'picked_up_at' => $o['picked_up_at'],
                'completed_at' => $o['completed_at'],
            ];
        }, $this->orders->findByClient($clientId));
    }

    /**
     * TEMPORARY until the backend login exists: map a client username to their user_id.
     * TODO(login): remove and use $_SESSION['user_id'] only.
     */
    public function clientIdForUsername(string $username): ?int
    {
        return $this->orders->activeClientIdByUsername($username);
    }

    // ------------------------------------------------------------------ helpers

    private function positive(mixed $value, string $field, string $label): float
    {
        if (!is_numeric($value) || (float) $value <= 0 || (float) $value > 100000) {
            throw new OrderException($label . ' must be a positive number', 400, $field);
        }
        return (float) $value;
    }

    /** {lat, lon} -> [lat, lon], validated. */
    private function point(mixed $p, string $field): array
    {
        $lat = is_array($p) ? ($p['lat'] ?? null) : null;
        $lon = is_array($p) ? ($p['lon'] ?? null) : null;
        if (!is_numeric($lat) || !is_numeric($lon)
            || (float) $lat < -90 || (float) $lat > 90 || (float) $lon < -180 || (float) $lon > 180) {
            throw new OrderException('Choose a valid ' . $field . ' on the map', 400, $field);
        }
        return [(float) $lat, (float) $lon];
    }
}
