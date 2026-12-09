<?php
// BLL - WP4 Re-weighting & Return to Origin (RTO). No SQL here (RtoRepository, RouteRepository).
//
// Rules:
//  - Only the courier who has the order may weigh it, and only while it is 'Initiated' or
//    'In Progress' (the pickup phase, spec §4.4).
//  - Real weight <= declared weight: the weighing is saved as 'OK', nothing else changes.
//  - Real weight >  declared weight: the price is recalculated with spec §5
//        chargeable kg = MAX(real kg, volume m³ x 200)
//    and the client owes
//        weight fee   = (new chargeable kg - old chargeable kg) x rate_kg   (rounded like PricingService)
//      + distance fee = road distance origin -> destination x rate_km     ("plus the distance")
//    The order goes to 'RTO Hold' and leaves the courier's route, so the courier stops the delivery.
//  - The client either pays the fee online (WP1 MockGateway, payment type 'rto_adjustment')
//        -> the order goes back to the same courier as 'Initiated' with its REAL weight,
//    or asks for the parcel back -> 'Returned'.
//  - Weights are compared in whole hundredths of a kg, so 2.50 vs 2.5 can never differ by rounding.
require_once __DIR__ . '/../repositories/Database.php';
require_once __DIR__ . '/../repositories/RtoRepository.php';
require_once __DIR__ . '/../repositories/RouteRepository.php';
require_once __DIR__ . '/../repositories/OrderRepository.php';
require_once __DIR__ . '/PricingService.php';
require_once __DIR__ . '/DistanceService.php';

/** Business error with the HTTP code the API should answer with. */
class RtoException extends RuntimeException
{
    public function __construct(string $message, private int $httpCode = 400)
    {
        parent::__construct($message);
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }
}

class RtoService
{
    /** Heaviest value a courier can type in (the biggest vehicle type carries 3500 kg). */
    public const MAX_MEASURED_KG = 5000;

    private const WEIGHABLE = ['Initiated', 'In Progress'];

    private RtoRepository $rto;
    private RouteRepository $routes;
    private OrderRepository $orders;
    private PricingService $pricing;
    private DistanceService $distance;

    public function __construct(
        ?RtoRepository $rto = null,
        ?RouteRepository $routes = null,
        ?OrderRepository $orders = null,
        ?PricingService $pricing = null,
        ?DistanceService $distance = null
    ) {
        $this->rto      = $rto      ?? new RtoRepository();
        $this->routes   = $routes   ?? new RouteRepository();
        $this->orders   = $orders   ?? new OrderRepository();
        $this->pricing  = $pricing  ?? new PricingService();
        $this->distance = $distance ?? new DistanceService();
    }

    // ------------------------------------------------------------------ courier

    /**
     * The courier submits the real weight of a parcel.
     * Answers {order_id, outcome: 'OK' | 'RTO', declared_kg, measured_kg, fee?}
     */
    public function weigh(int $courierId, int $orderId, mixed $measured): array
    {
        $this->assertPositiveId($orderId);
        $measuredKg = $this->measuredKg($measured);

        // Check and price BEFORE the transaction: OSRM can take a few seconds and
        // must not keep the order row locked. Everything is checked again inside.
        $order = $this->rto->findOrder($orderId);
        $this->assertWeighable($order, $courierId);
        $heavier = $this->kgUnits($measuredKg) > $this->kgUnits($order['weight_kg']);
        $fees = $heavier ? $this->fees($order, $measuredKg) : [];

        return Database::transaction(function () use ($courierId, $orderId, $measuredKg, $order, $heavier, $fees) {
            $locked = $this->rto->findOrder($orderId, true);
            $this->assertWeighable($locked, $courierId);
            if ($locked['weight_kg'] !== $order['weight_kg'] || $locked['status'] !== $order['status']) {
                throw new RtoException('Order #' . $orderId . ' changed meanwhile, please weigh it again', 409);
            }

            $result = [
                'order_id'    => $orderId,
                'declared_kg' => (float) $locked['weight_kg'],
                'measured_kg' => $measuredKg,
            ];

            // Same weight or lighter: nothing to charge
            if (!$heavier) {
                $this->rto->createCheck($locked, $courierId, $measuredKg, 'OK');
                return $result + ['outcome' => 'OK'];
            }
            // Heavier but no fee at all (only possible if the admin set every rate to 0):
            // no reason to stop the delivery, the parcel just counts with its real weight from now on.
            if ($fees['total_fee'] <= 0) {
                $this->rto->createCheck($locked, $courierId, $measuredKg, 'OK');
                $this->rto->setProductWeight((int) $locked['product_id'], $measuredKg);
                return $result + ['outcome' => 'OK'];
            }

            $this->rto->createCheck($locked, $courierId, $measuredKg, 'RTO', $fees);
            if (!$this->rto->holdOrder($orderId, $locked['status'])) {
                throw new RtoException('Order #' . $orderId . ' changed meanwhile, please weigh it again', 409);
            }
            // The order left its route: a planned route without orders disappears,
            // a running route whose other parcels are all delivered is finished.
            if ($locked['route_id'] !== null) {
                $routeId = (int) $locked['route_id'];
                if ($locked['route_status'] === 'Planned') {
                    $this->routes->deleteEmptyPlannedRoute($routeId);
                } elseif ($locked['route_status'] === 'In Progress') {
                    $this->routes->completeRouteIfDone($routeId);
                }
            }
            return $result + ['outcome' => 'RTO', 'fee' => $this->feeView($fees)];
        });
    }

    /** For the courier page (state.php): orders on hold and the latest weighing of each order. */
    public function courierView(int $courierId): array
    {
        return [
            'on_hold' => array_map(fn(array $h) => [
                'order_id'    => (int) $h['order_id'],
                'recipient'   => $h['recipient_name'],
                'address'     => $h['delivery_address'],
                'description' => $h['description'],
                'declared_kg' => (float) $h['declared_kg'],
                'measured_kg' => (float) $h['measured_kg'],
                'total_fee'   => (float) $h['total_fee'],
                'checked_at'  => $h['checked_at'],
            ], $this->rto->holdsOfCourier($courierId)),
            'weighed' => array_map(fn(array $w) => [
                'order_id'    => (int) $w['order_id'],
                'measured_kg' => (float) $w['measured_kg'],
                'outcome'     => $w['outcome'],          // OK, or RTO (then resolution 'Paid': released again)
                'resolution'  => $w['resolution'],
                'checked_at'  => $w['checked_at'],
            ], $this->rto->latestChecksOfCourier($courierId)),
        ];
    }

    // ------------------------------------------------------------------ client

    /**
     * For the client page (orders/mine.php): the latest RTO of each of the client's orders,
     * with the explanation and what can be done now.
     */
    public function clientView(int $clientId): array
    {
        return array_map(function (array $w): array {
            $open = $w['resolution'] === 'Open';
            return [
                'order_id'          => (int) $w['order_id'],
                'resolution'        => $w['resolution'],          // Open | Paid | Returned
                'declared_kg'       => (float) $w['declared_kg'],
                'measured_kg'       => (float) $w['measured_kg'],
                'volume_m3'         => (float) $w['volume_m3'],
                'chargeable_before' => (float) $w['chargeable_before'],
                'chargeable_after'  => (float) $w['chargeable_after'],
                'distance_km'       => (float) $w['distance_km'],
                'rate_km'           => (float) $w['rate_km'],
                'rate_kg'           => (float) $w['rate_kg'],
                'weight_fee'        => (float) $w['weight_fee'],
                'distance_fee'      => (float) $w['distance_fee'],
                'total_fee'         => (float) $w['total_fee'],
                'checked_at'        => $w['checked_at'],
                'resolved_at'       => $w['resolved_at'],
                'can_pay'           => $open,
                'can_return'        => $open,
            ];
        }, $this->rto->latestRtoOfClient($clientId));
    }

    /** The client does not pay and wants the parcel back: 'RTO Hold' -> 'Returned'. */
    public function sendBack(int $clientId, int $orderId): array
    {
        $this->assertPositiveId($orderId);
        return Database::transaction(function () use ($clientId, $orderId) {
            $order = $this->rto->findOrder($orderId, true);
            if ($order === null || (int) $order['client_id'] !== $clientId) {
                // Same answer for "missing" and "not yours"
                throw new RtoException('Order not found', 404);
            }
            $check = $this->rto->findOpenCheck($orderId, true);
            if ($order['status'] !== 'RTO Hold' || $check === null) {
                throw new RtoException('Order #' . $orderId . ' is not on hold (status: ' . $order['status'] . ')', 409);
            }
            $this->rto->resolveCheck((int) $check['check_id'], 'Returned');
            $this->rto->returnOrder($orderId);
            return ['order_id' => $orderId, 'status' => 'Returned'];
        });
    }

    // ------------------------------------------------------------------ used by PaymentService (WP1)

    /** What the client still owes for this order's open RTO, or null if there is none. */
    public function outstandingFee(int $orderId): ?float
    {
        $check = $this->rto->findOpenCheck($orderId);
        return $check === null ? null : (float) $check['total_fee'];
    }

    /**
     * The RTO fee was paid: close the RTO, give the order back to its courier ('Initiated')
     * and count the real weight from now on. Must run INSIDE the payment's transaction.
     * Returns false if there was nothing to settle (e.g. the client asked for the return meanwhile).
     */
    public function settle(int $orderId, float $paidAmount): bool
    {
        // Same lock order as sendBack() (order row first, then the check), so the two never deadlock
        $order = $this->rto->findOrder($orderId, true);
        $check = $this->rto->findOpenCheck($orderId, true);
        if ($check === null || $order === null || $order['status'] !== 'RTO Hold') {
            return false;
        }
        if ((int) round($paidAmount * 100) < (int) round((float) $check['total_fee'] * 100)) {
            return false;   // never release for less than the fee
        }
        $this->rto->resolveCheck((int) $check['check_id'], 'Paid');
        $this->rto->releaseOrder($orderId);
        $this->rto->setProductWeight((int) $order['product_id'], (float) $check['measured_kg']);
        return true;
    }

    // ------------------------------------------------------------------ login (temporary)

    /** TEMPORARY until the backend login exists (same as WP1/WP2/WP3). TODO(login) */
    public function courierIdForUsername(string $username): ?int
    {
        return $this->routes->activeCourierIdByUsername($username);
    }

    /** TEMPORARY until the backend login exists (same as WP1/WP2/WP3). TODO(login) */
    public function clientIdForUsername(string $username): ?int
    {
        return $this->orders->activeClientIdByUsername($username);
    }

    // ------------------------------------------------------------------ helpers

    /** Spec §5 with the admin's current rates: old price vs. price with the real weight. */
    private function fees(array $order, float $measuredKg): array
    {
        $rates    = $this->pricing->rates();
        $distance = $this->distance->between((float) $order['origin_lat'], (float) $order['origin_lon'],
                                             (float) $order['dest_lat'], (float) $order['dest_lon']);
        $before = $this->pricing->quote($distance['km'], (float) $order['weight_kg'], (float) $order['volume_m3'], $rates);
        $after  = $this->pricing->quote($distance['km'], $measuredKg, (float) $order['volume_m3'], $rates);

        $weightFee   = max(0.0, PricingService::money($after['weight_charge'] - $before['weight_charge']));
        $distanceFee = $before['distance_charge'];
        return [
            'distance_km'       => round($distance['km'], 2),
            'distance_source'   => $distance['source'],
            'rate_km'           => $rates['rate_km'],
            'rate_kg'           => $rates['rate_kg'],
            'chargeable_before' => $before['chargeable_kg'],
            'chargeable_after'  => $after['chargeable_kg'],
            'weight_fee'        => $weightFee,
            'distance_fee'      => $distanceFee,
            'total_fee'         => PricingService::money($weightFee + $distanceFee),
        ];
    }

    private function feeView(array $fees): array
    {
        return [
            'distance_km'       => $fees['distance_km'],
            'distance_source'   => $fees['distance_source'],
            'chargeable_before' => $fees['chargeable_before'],
            'chargeable_after'  => $fees['chargeable_after'],
            'weight_fee'        => $fees['weight_fee'],
            'distance_fee'      => $fees['distance_fee'],
            'total_fee'         => $fees['total_fee'],
        ];
    }

    private function assertWeighable(?array $order, int $courierId): void
    {
        if ($order === null || $order['courier_id'] === null || (int) $order['courier_id'] !== $courierId) {
            // Same answer for "missing" and "someone else's"
            throw new RtoException('Order not found among your orders', 404);
        }
        if (!in_array($order['status'], self::WEIGHABLE, true)) {
            throw new RtoException('Order #' . $order['order_id'] . ' can only be weighed while it is Initiated or In Progress'
                . ' (status: ' . $order['status'] . ')', 409);
        }
    }

    /** A positive weight with at most 2 decimals, e.g. 3, "3.25" (a comma is accepted too: "3,25"). */
    private function measuredKg(mixed $value): float
    {
        if (is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!is_numeric($value) || !preg_match('/^\d+(\.\d{1,2})?$/', (string) $value)) {
            throw new RtoException('Enter the measured weight in kg, e.g. 3.25 (at most 2 decimals)', 400);
        }
        $kg = (float) $value;
        if ($kg <= 0 || $kg > self::MAX_MEASURED_KG) {
            throw new RtoException('The measured weight must be between 0.01 and ' . self::MAX_MEASURED_KG . ' kg', 400);
        }
        return $kg;
    }

    private function kgUnits(string|float|int $kg): int
    {
        return (int) round((float) $kg * 100);
    }

    private function assertPositiveId(int $id): void
    {
        if ($id < 1) {
            throw new RtoException('order_id must be a positive integer', 400);
        }
    }
}
