<?php
// BLL - WP2 Route Pooling & Merging (1:N Route-Order).
// The rules live here; all SQL goes through RouteRepository (DAL).
//
// Rules:
//  - a courier has at most ONE active route (Planned or In Progress)
//  - orders are pooled into the Planned route; the route is then started as a whole
//  - the cumulative weight (kg) AND volume (m³) of all pooled orders must stay within the
//    limits of the courier's active vehicle TYPE - checked on every add, vehicle change and start
//  - only an approved vehicle with valid insurance and inspection can be used
//  - every change happens in one transaction: all orders of a request are pooled, or none
require_once __DIR__ . '/../repositories/Database.php';
require_once __DIR__ . '/../repositories/RouteRepository.php';

/** Business error with the HTTP code the API should answer with. */
class RouteException extends RuntimeException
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

class RouteService
{
    public const MAX_ORDERS_PER_REQUEST = 20;   // OSRM's public demo server handles up to ~25 waypoints

    private RouteRepository $routes;

    public function __construct(?RouteRepository $routes = null)
    {
        $this->routes = $routes ?? new RouteRepository();
    }

    /**
     * TEMPORARY until the backend login exists: map a courier username to their id
     * (same rule as DispatchService::courierIdForUsername). TODO(login): remove.
     */
    public function courierIdForUsername(string $username): ?int
    {
        return $this->routes->activeCourierIdByUsername($username);
    }

    // =========================================================
    // Read
    // =========================================================

    /** Everything the courier page shows: vehicles, active route with load and stops, available orders. */
    public function getState(int $courierId): array
    {
        $courier = $this->requireCourier($courierId, false);

        $vehicles = array_map(fn(array $v) => $this->vehicleView($v), $this->routes->findVehiclesOfCourier($courierId));
        $active   = null;
        foreach ($vehicles as $v) {
            if ($v['vehicle_id'] === (int) $courier['active_vehicle_id']) {
                $active = $v;
            }
        }

        $route = $this->routes->findActiveRoute($courierId);
        $routeView = null;
        if ($route !== null) {
            $orders = array_map(fn(array $o) => $this->orderView($o), $this->routes->ordersOfRoute((int) $route['route_id']));
            $load   = $this->routes->routeLoad((int) $route['route_id']);
            $routeView = [
                'route_id'   => (int) $route['route_id'],
                'status'     => $route['status'],
                'started_at' => $route['started_at'],
                'orders'     => $orders,
                'load'       => [
                    'orders'    => (int) $load['order_count'],
                    'weight_kg' => (float) $load['weight_kg'],
                    'volume_m3' => (float) $load['volume_m3'],
                ],
                'waypoints'  => $this->buildWaypoints($orders),
            ];
        }

        return [
            'courier'         => ['courier_id' => $courierId, 'name' => $courier['name']],
            'vehicle'         => $active,
            'vehicles'        => $vehicles,
            'route'           => $routeView,
            'available'       => array_map(fn(array $o) => $this->orderView($o), $this->routes->availableOrders($courierId)),
            'completed'       => array_map(fn(array $o) => $this->orderView($o), $this->routes->completedOrders($courierId)),
            'open_deliveries' => array_map(fn(array $o) => $this->orderView($o), $this->routes->openDeliveries()),
            'system_orders'   => $this->routes->countPaidOrders(),
        ];
    }

    // =========================================================
    // Pooling
    // =========================================================

    /**
     * Pools one or more orders into the courier's Planned route (created if needed).
     * All orders are added, or - if any of them is not available or the total does not fit - none.
     * Returns the new route load.
     */
    public function addOrders(int $courierId, array $orderIds): array
    {
        $orderIds = $this->cleanOrderIds($orderIds);

        return Database::transaction(function () use ($courierId, $orderIds) {
            $this->requireCourier($courierId, true);   // lock: one request of this courier at a time
            $vehicle = $this->requireUsableActiveVehicle($courierId);

            $route = $this->routes->findActiveRoute($courierId, true);
            if ($route !== null && $route['status'] === 'In Progress') {
                throw new RouteException('Finish your current route first - only one active route at a time.', 409);
            }

            // 1. Every requested order must exist and be available to this courier
            $rows = $this->routes->findOrdersForPooling($orderIds, $courierId);
            $found = array_column($rows, null, 'order_id');
            $addKg = 0;
            $addM3 = 0;
            foreach ($orderIds as $id) {
                $o = $found[$id] ?? null;
                if ($o === null) {
                    throw new RouteException("Order #$id does not exist.", 404);
                }
                if (!$this->isAvailableTo($o, $courierId)) {
                    throw new RouteException("Order #$id is not available any more (it was taken, is not paid or is already in a route).", 409);
                }
                $addKg += $this->kgUnits($o['weight_kg']);
                $addM3 += $this->m3Units($o['volume_m3']);
            }

            // 2. Cumulative weight AND volume of the whole route must fit the vehicle type
            $load = $route === null ? ['weight_kg' => '0', 'volume_m3' => '0'] : $this->routes->routeLoad((int) $route['route_id']);
            $this->assertFits(
                $this->kgUnits($load['weight_kg']) + $addKg,
                $this->m3Units($load['volume_m3']) + $addM3,
                $vehicle,
                count($orderIds) === 1 ? "Order #{$orderIds[0]} does not fit" : 'These ' . count($orderIds) . ' orders do not fit'
            );

            // 3. Save: create the route if needed, then put every order into it
            $routeId = $route === null
                ? $this->routes->createRoute($courierId, (int) $vehicle['vehicle_id'])
                : (int) $route['route_id'];
            foreach ($orderIds as $id) {
                if (!$this->routes->assignOrderToRoute($id, $routeId, $courierId)) {
                    throw new RouteException("Order #$id was just taken by someone else. Nothing was changed.", 409);
                }
                $this->routes->acceptOwnOffer($id, $courierId);
            }

            return $this->loadView($routeId, $vehicle);
        });
    }

    /** Takes an order out of the Planned route; it goes back to the dispatch queue. */
    public function removeOrder(int $courierId, int $orderId): array
    {
        $this->assertPositiveId($orderId);

        return Database::transaction(function () use ($courierId, $orderId) {
            $this->requireCourier($courierId, true);
            $route = $this->requireActiveRoute($courierId);
            if ($route['status'] !== 'Planned') {
                throw new RouteException('The route has already started. Use "Cancel" for a delivery that cannot be made.', 409);
            }
            $routeId = (int) $route['route_id'];
            if (!$this->routes->releaseOrder($orderId, $routeId, 'Initiated', false)) {
                throw new RouteException("Order #$orderId is not in your route.", 404);
            }
            $this->routes->deleteEmptyPlannedRoute($routeId);
            return ['removed' => $orderId];
        });
    }

    /** Starts the Planned route: checks the vehicle and the full load once more, then all orders are picked up. */
    public function startRoute(int $courierId): array
    {
        return Database::transaction(function () use ($courierId) {
            $this->requireCourier($courierId, true);
            $vehicle = $this->requireUsableActiveVehicle($courierId);
            $route   = $this->requireActiveRoute($courierId);
            if ($route['status'] !== 'Planned') {
                throw new RouteException('This route has already started.', 409);
            }

            $routeId = (int) $route['route_id'];
            $load    = $this->routes->routeLoad($routeId);
            if ((int) $load['order_count'] === 0) {
                throw new RouteException('Add at least one order before starting the route.', 409);
            }
            // The courier may have switched to a smaller vehicle since pooling: check again
            $this->assertFits($this->kgUnits($load['weight_kg']), $this->m3Units($load['volume_m3']), $vehicle, 'The route does not fit');

            $started = $this->routes->startRoute($routeId, (int) $vehicle['vehicle_id']);
            return ['route_id' => $routeId, 'orders_started' => $started, 'vehicle' => $vehicle['license_plate']];
        });
    }

    /** Delivers one order of the running route with its proof of delivery; closes the route after the last one. */
    public function completeOrder(int $courierId, int $orderId, string $podType, ?string $podFile): array
    {
        $this->assertPositiveId($orderId);
        if (!in_array($podType, ['Signature', 'Photo'], true)) {
            throw new RouteException('Proof of delivery must be "Signature" or "Photo".');
        }
        $file = null;
        if ($podType === 'Photo') {
            // Only a plain image file name is stored (the upload itself is simulated in this sprint).
            // Strip any folder part, with / or \ (browsers report e.g. C:\fakepath\photo.jpg).
            $file = preg_replace('~^.*[\\\\/]~', '', (string) $podFile);
            if (!preg_match('/^[A-Za-z0-9 ._()-]{1,120}\.(jpe?g|png|webp|heic)$/i', $file)) {
                throw new RouteException('Please attach a delivery photo (JPG, PNG, WEBP or HEIC).');
            }
        }

        return Database::transaction(function () use ($courierId, $orderId, $podType, $file) {
            $this->requireCourier($courierId, true);
            $route = $this->requireActiveRoute($courierId);
            if ($route['status'] !== 'In Progress') {
                throw new RouteException('Start the route before completing deliveries.', 409);
            }
            $routeId = (int) $route['route_id'];
            if (!$this->routes->completeOrder($orderId, $routeId)) {
                throw new RouteException("Order #$orderId is not on its way in your route.", 404);
            }
            $this->routes->saveProofOfDelivery($orderId, $podType, $file);
            $routeDone = $this->routes->completeRouteIfDone($routeId);
            return ['completed' => $orderId, 'route_completed' => $routeDone];
        });
    }

    /** A delivery that cannot be made: the order returns to the queue as a new attempt. */
    public function cancelOrder(int $courierId, int $orderId): array
    {
        $this->assertPositiveId($orderId);

        return Database::transaction(function () use ($courierId, $orderId) {
            $this->requireCourier($courierId, true);
            $route = $this->requireActiveRoute($courierId);
            if ($route['status'] !== 'In Progress') {
                throw new RouteException('The route has not started yet. Use "Remove" instead.', 409);
            }
            $routeId = (int) $route['route_id'];
            if (!$this->routes->releaseOrder($orderId, $routeId, 'In Progress', true)) {
                throw new RouteException("Order #$orderId is not on its way in your route.", 404);
            }
            $routeDone = $this->routes->completeRouteIfDone($routeId);
            return ['cancelled' => $orderId, 'route_completed' => $routeDone];
        });
    }

    /** Changes the active vehicle. A Planned route must still fit the new vehicle type. */
    public function setActiveVehicle(int $courierId, int $vehicleId): array
    {
        $this->assertPositiveId($vehicleId);

        return Database::transaction(function () use ($courierId, $vehicleId) {
            $this->requireCourier($courierId, true);
            $vehicle = null;
            foreach ($this->routes->findVehiclesOfCourier($courierId) as $v) {
                if ((int) $v['vehicle_id'] === $vehicleId) {
                    $vehicle = $v;
                }
            }
            if ($vehicle === null) {
                throw new RouteException('This vehicle is not registered to you.', 404);
            }
            $problem = $this->vehicleProblem($vehicle);
            if ($problem !== '') {
                throw new RouteException($vehicle['license_plate'] . ' cannot be used: ' . $problem . '.', 409);
            }

            $route = $this->routes->findActiveRoute($courierId, true);
            if ($route !== null && $route['status'] === 'In Progress') {
                throw new RouteException('You cannot change the vehicle during a route.', 409);
            }
            if ($route !== null) {
                $load = $this->routes->routeLoad((int) $route['route_id']);
                $this->assertFits($this->kgUnits($load['weight_kg']), $this->m3Units($load['volume_m3']), $vehicle,
                    'Your planned route does not fit ' . $vehicle['license_plate']);
                $this->routes->setRouteVehicle((int) $route['route_id'], $vehicleId);
            }
            $this->routes->setActiveVehicle($courierId, $vehicleId);
            return ['vehicle' => $this->vehicleView($vehicle)];
        });
    }

    // =========================================================
    // Stop order for the map (multi-waypoint OSRM route)
    // =========================================================

    /**
     * Ordered stops of the route: first every pickup point, then the drop-offs, each time going to the
     * nearest next stop (nearest-neighbour heuristic, straight-line distance). The frontend sends these
     * waypoints in this order to OSRM, which returns the road route through all of them.
     */
    public function buildWaypoints(array $orders): array
    {
        if ($orders === []) {
            return [];
        }

        // Pickups: orders from the same place share one stop
        $pickups = [];
        foreach ($orders as $o) {
            $key = sprintf('%.5f,%.5f', $o['origin_lat'], $o['origin_lon']);
            $pickups[$key] ??= ['type' => 'pickup', 'lat' => $o['origin_lat'], 'lon' => $o['origin_lon'], 'order_ids' => []];
            $pickups[$key]['order_ids'][] = $o['order_id'];
        }
        $pickups = array_values($pickups);
        $sequence = [array_shift($pickups)];
        $sequence = array_merge($sequence, $this->nearestNeighbour(end($sequence), $pickups));

        $dropoffs = array_map(fn(array $o) => [
            'type' => 'dropoff', 'lat' => $o['dest_lat'], 'lon' => $o['dest_lon'], 'order_ids' => [$o['order_id']],
        ], $orders);
        $sequence = array_merge($sequence, $this->nearestNeighbour(end($sequence), $dropoffs));

        foreach ($sequence as $i => &$stop) {
            $stop['sequence'] = $i + 1;
        }
        unset($stop);
        return $sequence;
    }

    private function nearestNeighbour(array $from, array $stops): array
    {
        $ordered = [];
        $current = $from;
        while ($stops !== []) {
            $best = 0;
            foreach ($stops as $i => $s) {
                if ($this->distanceKm($current, $s) < $this->distanceKm($current, $stops[$best])) {
                    $best = $i;
                }
            }
            $current = $stops[$best];
            $ordered[] = $current;
            array_splice($stops, $best, 1);
        }
        return $ordered;
    }

    /** Haversine distance in km between two points with lat/lon. */
    private function distanceKm(array $a, array $b): float
    {
        $dLat = deg2rad($b['lat'] - $a['lat']);
        $dLon = deg2rad($b['lon'] - $a['lon']);
        $h = sin($dLat / 2) ** 2 + cos(deg2rad($a['lat'])) * cos(deg2rad($b['lat'])) * sin($dLon / 2) ** 2;
        return 6371 * 2 * asin(sqrt($h));
    }

    // =========================================================
    // Helpers
    // =========================================================

    private function requireCourier(int $courierId, bool $lock): array
    {
        $courier = $this->routes->findCourier($courierId, $lock);
        if ($courier === null) {
            throw new RouteException('Only couriers can plan routes.', 403);
        }
        if ($courier['account_status'] !== 'active') {
            throw new RouteException('Your courier account is not active yet.', 403);
        }
        return $courier;
    }

    private function requireActiveRoute(int $courierId): array
    {
        $route = $this->routes->findActiveRoute($courierId, true);
        if ($route === null) {
            throw new RouteException('You have no active route.', 404);
        }
        return $route;
    }

    /** The courier's active vehicle, which must be approved and have valid documents today. */
    private function requireUsableActiveVehicle(int $courierId): array
    {
        $courier = $this->routes->findCourier($courierId);
        foreach ($this->routes->findVehiclesOfCourier($courierId) as $v) {
            if ((int) $v['vehicle_id'] === (int) $courier['active_vehicle_id']) {
                $problem = $this->vehicleProblem($v);
                if ($problem !== '') {
                    throw new RouteException('Your active vehicle ' . $v['license_plate'] . ' cannot be used: ' . $problem . '.', 409);
                }
                return $v;
            }
        }
        throw new RouteException('Please choose an approved vehicle first.', 409);
    }

    private function vehicleProblem(array $v): string
    {
        if ($v['approval_status'] !== 'Approved') return 'it is waiting for staff approval';
        if (!(int) $v['insurance_valid'])         return 'the insurance has expired';
        if (!(int) $v['inspection_valid'])        return 'the inspection has expired';
        return '';
    }

    /** Pending + free (+ not offered to another courier right now), or accepted by this courier and not in a route. */
    private function isAvailableTo(array $o, int $courierId): bool
    {
        if ($o['route_id'] !== null) {
            return false;
        }
        if ($o['status'] === 'Pending') {
            return $o['courier_id'] === null && !(int) $o['offered_to_other'];
        }
        return $o['status'] === 'Initiated' && (int) $o['courier_id'] === $courierId;
    }

    /** Compares the cumulative load with the vehicle TYPE limits; the message names what is exceeded. */
    private function assertFits(int $kgUnits, int $m3Units, array $vehicle, string $what): void
    {
        $maxKg = $this->kgUnits($vehicle['max_weight_kg']);
        $maxM3 = $this->m3Units($vehicle['max_vol_m3']);
        $limit = $vehicle['license_plate'] . ' (' . $vehicle['type_name'] . ')';

        if ($kgUnits > $maxKg) {
            throw new RouteException(sprintf('%s: the route would weigh %s kg, but %s carries at most %s kg.',
                $what, $this->formatKg($kgUnits), $limit, $this->formatKg($maxKg)), 422);
        }
        if ($m3Units > $maxM3) {
            throw new RouteException(sprintf('%s: the route would need %s m³, but %s carries at most %s m³.',
                $what, $this->formatM3($m3Units), $limit, $this->formatM3($maxM3)), 422);
        }
    }

    /**
     * Weights and volumes are compared as whole numbers (hundredths of a kg, ten-thousandths of a m³),
     * the same precision as the DECIMAL columns, so rounding errors can never let an overload through.
     */
    private function kgUnits(string|float|int $kg): int { return (int) round((float) $kg * 100); }
    private function m3Units(string|float|int $m3): int { return (int) round((float) $m3 * 10000); }
    private function formatKg(int $units): string { return rtrim(rtrim(number_format($units / 100, 2, '.', ''), '0'), '.'); }
    private function formatM3(int $units): string { return rtrim(rtrim(number_format($units / 10000, 4, '.', ''), '0'), '.'); }

    private function cleanOrderIds(array $orderIds): array
    {
        if ($orderIds === []) {
            throw new RouteException('Select at least one order.');
        }
        $clean = [];
        foreach ($orderIds as $id) {
            $int = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($int === false) {
                throw new RouteException('Order ids must be positive whole numbers.');
            }
            $clean[$int] = $int;   // duplicates count once
        }
        if (count($clean) > self::MAX_ORDERS_PER_REQUEST) {
            throw new RouteException('You can pool at most ' . self::MAX_ORDERS_PER_REQUEST . ' orders at once.');
        }
        return array_values($clean);
    }

    private function assertPositiveId(int $id): void
    {
        if ($id < 1) {
            throw new RouteException('Invalid id.');
        }
    }

    private function loadView(int $routeId, array $vehicle): array
    {
        $load = $this->routes->routeLoad($routeId);
        return [
            'route_id'  => $routeId,
            'orders'    => (int) $load['order_count'],
            'weight_kg' => (float) $load['weight_kg'],
            'volume_m3' => (float) $load['volume_m3'],
            'max_weight_kg' => (float) $vehicle['max_weight_kg'],
            'max_vol_m3'    => (float) $vehicle['max_vol_m3'],
        ];
    }

    private function vehicleView(array $v): array
    {
        return [
            'vehicle_id'      => (int) $v['vehicle_id'],
            'license_plate'   => $v['license_plate'],
            'model'           => $v['model'],
            'type'            => $v['type_name'],
            'max_weight_kg'   => (float) $v['max_weight_kg'],
            'max_vol_m3'      => (float) $v['max_vol_m3'],
            'approval_status' => $v['approval_status'],
            'insurance_expiry_date'  => $v['insurance_expiry_date'],
            'inspection_expiry_date' => $v['inspection_expiry_date'],
            'problem'         => $this->vehicleProblem($v),
        ];
    }

    private function orderView(array $o): array
    {
        $view = [
            'order_id'     => (int) $o['order_id'],
            'route_id'     => $o['route_id'] === null ? null : (int) $o['route_id'],
            'courier_id'   => $o['courier_id'] === null ? null : (int) $o['courier_id'],
            'status'       => $o['status'],
            'attempt'      => (int) $o['attempt'],
            'price'        => $o['price'] === null ? null : (float) $o['price'],
            'origin_lat'   => (float) $o['origin_lat'],
            'origin_lon'   => (float) $o['origin_lon'],
            'dest_lat'     => (float) $o['dest_lat'],
            'dest_lon'     => (float) $o['dest_lon'],
            'created_at'   => $o['created_at'],
            'accepted_at'  => $o['accepted_at'],
            'picked_up_at' => $o['picked_up_at'],
            'completed_at' => $o['completed_at'],
            'description'  => $o['description'],
            'category'     => $o['category'],
            'weight_kg'    => (float) $o['weight_kg'],
            'volume_m3'    => (float) $o['volume_m3'],
        ];
        foreach (['pod_type', 'license_plate', 'courier_name'] as $extra) {
            if (array_key_exists($extra, $o)) {
                $view[$extra] = $o[$extra];
            }
        }
        return $view;
    }
}
