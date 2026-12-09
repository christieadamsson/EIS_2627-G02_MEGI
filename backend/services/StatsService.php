<?php
// BLL - admin analytics dashboard (spec §6 "Backoffice"):
// orders by state, revenue (gains by month), delivery speed, RTO incident rate,
// active couriers and vehicles by type. No SQL here: StatsRepository (DAL) fetches the numbers,
// this class turns them into the dashboard (fills empty months/days with 0, works out percentages).
require_once __DIR__ . '/../repositories/StatsRepository.php';

/** Business error with the HTTP code the API should answer with (same idea as DispatchException). */
class StatsException extends RuntimeException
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

class StatsService
{
    /** Months in the "gains by month" chart (this month and the ones before). */
    public const MONTHS = 6;
    /** Days in the deliveries chart (today and the days before). */
    public const DAYS = 7;
    /** A vehicle document counts as "expiring" this many days ahead (same as the staff page). */
    public const WARNING_DAYS = 30;

    /** Every order status, in the order of the flow (schema.sql). Statuses without orders show 0. */
    private const ORDER_STATUSES = ['Awaiting Payment', 'Pending', 'Initiated', 'In Progress',
                                    'RTO Hold', 'Completed', 'Returned', 'Cancelled'];

    private StatsRepository $repo;

    public function __construct(?StatsRepository $repo = null)
    {
        $this->repo = $repo ?? new StatsRepository();
    }

    /**
     * The numbers ANYONE may see, without logging in (spec §3): routes made today,
     * number of couriers and vehicles by type. Only totals - no names, no orders, no money.
     */
    public function publicSummary(): array
    {
        $byType = array_map(fn ($r) => ['type' => $r['type_name'], 'total' => (int) $r['total']],
                            $this->repo->approvedVehiclesByType());
        return [
            'routes_today' => $this->repo->routesToday(),
            'couriers'     => $this->repo->activeCouriers(),
            'vehicles'     => [
                'total'   => array_sum(array_column($byType, 'total')),
                'by_type' => $byType,
            ],
        ];
    }

    /** Everything the admin dashboard shows, in one answer. */
    public function dashboard(int $adminId): array
    {
        if (!$this->repo->isActiveAdmin($adminId)) {
            throw new StatsException('Only an active admin can see the dashboard', 403);
        }

        $byStatus = [];
        foreach (self::ORDER_STATUSES as $status) {
            $byStatus[$status] = 0;
        }
        foreach ($this->repo->ordersByStatus() as $status => $total) {
            $byStatus[$status] = $total;   // also keeps a status that is not in the list above
        }

        $rto = $this->repo->rtoCounts();
        $minutes = $this->repo->averageDeliveryMinutes();
        $vehicles = $this->repo->vehiclesByApproval();

        return [
            'orders' => [
                'total'     => array_sum($byStatus),
                'by_status' => $byStatus,
            ],
            'people'   => $this->people(),
            'vehicles' => [
                'by_type'   => array_map(fn ($r) => ['type' => $r['type_name'], 'total' => (int) $r['total']],
                                         $this->repo->approvedVehiclesByType()),
                'approved'  => $vehicles['Approved'] ?? 0,
                'pending'   => $vehicles['Pending'] ?? 0,
                'documents' => $this->repo->documentAlerts(self::WARNING_DAYS),
                'warning_days' => self::WARNING_DAYS,
            ],
            'revenue' => [
                'total'    => round($this->repo->paidTotal(), 2),
                'by_month' => $this->lastMonths($this->repo->paidByMonth(self::MONTHS)),
            ],
            'delivery_speed' => [
                // average time from "courier accepted" to "delivered"
                'avg_minutes' => $minutes === null ? null : (int) round($minutes),
            ],
            'rto' => [
                'weighed'  => $rto['weighed'],
                'rto'      => $rto['rto'],
                // RTO incident rate = orders sent to RTO / orders that were weighed (WP4)
                'rate_pct' => $rto['weighed'] > 0 ? round(100 * $rto['rto'] / $rto['weighed'], 1) : null,
            ],
            'deliveries_by_day' => $this->lastDays($this->repo->deliveredPerDay(self::DAYS)),
        ];
    }

    /**
     * TEMPORARY until the backend login exists: map an admin username to their id.
     * TODO(login): remove and use $_SESSION['user_id'] only.
     */
    public function adminIdForUsername(string $username): ?int
    {
        return $this->repo->activeAdminIdByUsername($username);
    }

    /** Is this user an active admin? (used by every admin endpoint) */
    public function isAdmin(int $userId): bool
    {
        return $this->repo->isActiveAdmin($userId);
    }

    // ------------------------------------------------------------------ helpers

    /** Accounts per role: ['courier' => ['active' => 4, 'pending' => 0, 'disabled' => 0], ...] */
    private function people(): array
    {
        $people = [];
        foreach (['client', 'courier', 'staff', 'admin'] as $role) {
            $people[$role] = ['active' => 0, 'pending' => 0, 'disabled' => 0];
        }
        foreach ($this->repo->usersByRoleAndStatus() as $r) {
            $people[$r['role']][$r['account_status']] = (int) $r['total'];
        }
        return $people;
    }

    /** The last MONTHS months, oldest first, with 0 for a month without payments. */
    private function lastMonths(array $paid): array
    {
        $months = [];
        $first = new DateTimeImmutable('first day of this month');
        for ($i = self::MONTHS - 1; $i >= 0; $i--) {
            $key = $first->modify("-$i month")->format('Y-m');
            $months[] = ['month' => $key, 'total' => round($paid[$key] ?? 0, 2)];
        }
        return $months;
    }

    /** The last DAYS days, oldest first, with 0 for a day without deliveries. */
    private function lastDays(array $delivered): array
    {
        $days = [];
        $today = new DateTimeImmutable('today');
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $key = $today->modify("-$i day")->format('Y-m-d');
            $days[] = ['date' => $key, 'total' => $delivered[$key] ?? 0];
        }
        return $days;
    }
}
