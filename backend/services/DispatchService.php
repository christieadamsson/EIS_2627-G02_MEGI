<?php
// BLL - WP3 Dynamic Dispatch Queue & Proximity Allocation.
// No SQL here: database work goes through DispatchRepository (DAL).
//
// Rules:
//  - A paid order ('Pending') is offered to the NEAREST courier (location = their last drop-off)
//    whose active vehicle still has room for it (weight AND volume).
//  - Each courier gets their OWN 60-second window to accept or decline.
//  - Declined or expired -> the next-nearest courier with room. Nobody left -> the order waits
//    and is tried again on the next request (e.g. after a courier finished a delivery).
//  - One open offer per order and per courier.
// There is no cron job on MAMP/XAMPP, so expiry + dispatching run at the start of every
// dispatch request (processQueue). WP1 only has to set the order to 'Pending'.
require_once __DIR__ . '/../repositories/Database.php';
require_once __DIR__ . '/../repositories/DispatchRepository.php';

/** Business error with the HTTP code the API should answer with (same idea as PaymentException). */
class DispatchException extends RuntimeException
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

class DispatchService
{
    /** The response window from the specification ("e.g. 60 seconds"). */
    public const OFFER_SECONDS = 60;

    private DispatchRepository $repo;

    public function __construct(?DispatchRepository $repo = null)
    {
        $this->repo = $repo ?? new DispatchRepository();
    }

    /**
     * Housekeeping before every dispatch request:
     * expire offers older than 60 s, then offer every waiting paid order to the nearest courier.
     * Returns the offers that were sent: [['order_id' => .., 'courier_id' => .., ...], ...]
     */
    public function processQueue(): array
    {
        $this->repo->expireOldOffers();
        $sent = [];
        foreach ($this->repo->ordersWaitingForOffer() as $orderId) {
            $offer = $this->dispatch($orderId);
            if ($offer !== null) {
                $sent[] = $offer;
            }
        }
        return $sent;
    }

    /**
     * Offers ONE order to the nearest eligible courier.
     * Returns the offer, or null when nobody can take it right now (the order keeps waiting).
     */
    public function dispatch(int $orderId): ?array
    {
        // Each try skips couriers who already have an offer or were asked before (see the query),
        // so a few tries are enough if another request grabbed a courier at the same moment.
        for ($try = 0; $try < 3; $try++) {
            $courier = $this->repo->findNearestEligibleCourier($orderId);
            if ($courier === null) {
                return null;
            }
            $offerId = $this->repo->createOffer($orderId, $courier['courier_id'], $courier['distance_km'], self::OFFER_SECONDS);
            if ($offerId !== null) {
                return ['offer_id' => $offerId, 'order_id' => $orderId] + $courier;
            }
        }
        return null;
    }

    /** The courier's current proposal (with seconds left), or null. */
    public function currentOffer(int $courierId): ?array
    {
        $this->requireCourier($courierId);
        $offer = $this->repo->findOpenOfferForCourier($courierId);
        if ($offer === null) {
            return null;
        }
        return [
            'offer_id'     => (int) $offer['offer_id'],
            'order_id'     => (int) $offer['order_id'],
            'seconds_left' => (int) $offer['seconds_left'],
            'window'       => self::OFFER_SECONDS,
            'distance_km'  => (float) $offer['distance_km'],
            'product'      => [
                'description' => $offer['description'],
                'category'    => $offer['category'],
                'weight_kg'   => (float) $offer['weight_kg'],
                'volume_m3'   => (float) $offer['volume_m3'],
            ],
            'pickup'       => ['lat' => (float) $offer['origin_lat'], 'lon' => (float) $offer['origin_lon']],
            'dropoff'      => ['lat' => (float) $offer['dest_lat'],   'lon' => (float) $offer['dest_lon']],
            // Where dispatch measured the distance from: the courier's last drop-off (or the depot)
            'courier_location' => [
                'lat'    => (float) $offer['courier_lat'],
                'lon'    => (float) $offer['courier_lon'],
                'source' => (int) $offer['courier_at_depot'] ? 'depot' : 'last drop-off',
            ],
        ];
    }

    /**
     * Accept: the offer and the order change together in ONE transaction.
     * Fails (and changes nothing) if the 60 s are over, the offer is not this courier's,
     * the order was taken meanwhile, or the vehicle no longer has room.
     */
    public function accept(int $offerId, int $courierId): int
    {
        $this->requireCourier($courierId);
        $offer = $this->ownOpenOffer($offerId, $courierId);

        Database::transaction(function () use ($offer, $offerId, $courierId) {
            if (!$this->repo->courierCanCarry($courierId, (int) $offer['order_id'])) {
                throw new DispatchException('This order no longer fits in your vehicle', 409);
            }
            if (!$this->repo->respondToOffer($offerId, $courierId, 'Accepted')) {
                throw new DispatchException('The 60 seconds are over – this offer has expired', 409);
            }
            if (!$this->repo->assignOrder((int) $offer['order_id'], $courierId)) {
                throw new DispatchException('This order is no longer available', 409);
            }
        });
        return (int) $offer['order_id'];
    }

    /** Decline: the order goes straight to the next-nearest courier with room. */
    public function decline(int $offerId, int $courierId): ?array
    {
        $this->requireCourier($courierId);
        $offer = $this->ownOpenOffer($offerId, $courierId);
        if (!$this->repo->respondToOffer($offerId, $courierId, 'Declined')) {
            throw new DispatchException('This offer is already closed', 409);
        }
        return $this->dispatch((int) $offer['order_id']);
    }

    /** Shared list for all couriers: Waiting / Offered to X (s left) / Taken by X. */
    public function board(): array
    {
        return array_map(function (array $r): array {
            if ($r['courier_id'] !== null) {
                $state = ['state' => $r['status'] === 'In Progress' ? 'On the road' : 'Accepted', 'courier' => $r['courier_name']];
            } elseif ($r['offered_to_id'] !== null) {
                $state = ['state' => 'Offered', 'courier' => $r['offered_to_name'], 'seconds_left' => (int) $r['offer_seconds_left']];
            } else {
                $state = ['state' => 'Waiting', 'courier' => null];
            }
            return [
                'order_id'    => (int) $r['order_id'],
                'status'      => $r['status'],
                'description' => $r['description'],
                'weight_kg'   => (float) $r['weight_kg'],
                'volume_m3'   => (float) $r['volume_m3'],
                'dropoff'     => ['lat' => (float) $r['dest_lat'], 'lon' => (float) $r['dest_lon']],
                'created_at'  => $r['created_at'],
            ] + $state;
        }, $this->repo->board());
    }

    /**
     * TEMPORARY until the backend login exists: map a courier username to their id.
     * TODO(login): remove and use $_SESSION['user_id'] only.
     */
    public function courierIdForUsername(string $username): ?int
    {
        return $this->repo->activeCourierIdByUsername($username);
    }

    // ------------------------------------------------------------------ helpers

    private function requireCourier(int $courierId): void
    {
        if (!$this->repo->isActiveCourier($courierId)) {
            throw new DispatchException('Only an active courier can do this', 403);
        }
    }

    private function ownOpenOffer(int $offerId, int $courierId): array
    {
        $offer = $this->repo->findOffer($offerId);
        if ($offer === null || (int) $offer['courier_id'] !== $courierId) {
            throw new DispatchException('Offer not found', 404);
        }
        if ($offer['status'] === 'Offered' && !(int) $offer['still_open']) {
            throw new DispatchException('The 60 seconds are over – this offer has expired', 409);
        }
        if ($offer['status'] !== 'Offered') {
            throw new DispatchException('This offer is already ' . strtolower($offer['status']), 409);
        }
        return $offer;
    }
}
