<?php
// BLL - staff approve or reject the vehicles couriers register (spec: pending vehicle approvals,
// with visual alerts for expired insurance / inspection). Only staff, from the PHP session.
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../repositories/VehicleRepository.php';

class VehicleService
{
    /** Documents expiring within this many days get a warning (same as PDP_WARNING_DAYS in data.js). */
    public const WARNING_DAYS = 30;

    private VehicleRepository $vehicles;
    private AuthService $auth;

    public function __construct(?VehicleRepository $vehicles = null, ?AuthService $auth = null)
    {
        $this->vehicles = $vehicles ?? new VehicleRepository();
        $this->auth     = $auth ?? new AuthService();
    }

    public function listForStaff(): array
    {
        $this->auth->requireRole(['staff']);
        return array_map([$this, 'forPage'], $this->vehicles->listAll());
    }

    /** $action: 'approve' or 'reject'. Returns the updated vehicle. */
    public function review(int $vehicleId, string $action): array
    {
        $me = $this->auth->requireRole(['staff']);
        $v = $vehicleId > 0 ? $this->vehicles->find($vehicleId) : null;
        if ($v === null) {
            throw new AuthException('Vehicle not found.', 404);
        }
        if ($v['approval_status'] !== 'Pending') {
            throw new AuthException($v['license_plate'] . ' was already reviewed.', 409);
        }

        if ($action === 'approve') {
            $problem = $this->approveProblem($v);
            if ($problem !== '') {
                throw new AuthException('Cannot approve ' . $v['license_plate'] . ': ' . $problem . '.', 409);
            }
            $status = 'Approved';
        } elseif ($action === 'reject') {
            if ((int) $v['orders_on_route'] > 0) {
                throw new AuthException($v['license_plate'] . ' is in use on an active route and cannot be rejected now.', 409);
            }
            $status = 'Rejected';
        } else {
            throw new AuthException('Unknown action.', 400);
        }

        if (!$this->vehicles->review($vehicleId, $status, $me['user_id'])) {
            throw new AuthException($v['license_plate'] . ' was already reviewed.', 409);
        }
        return $this->forPage($this->vehicles->find($vehicleId));
    }

    /** Why a pending vehicle cannot be approved ('' = it can). */
    private function approveProblem(array $v): string
    {
        if ((int) $v['insurance_days_left'] < 0 || (int) $v['inspection_days_left'] < 0) {
            return 'documents expired';
        }
        if ($v['courier_status'] === 'pending') {
            return 'approve the courier first';
        }
        if ($v['courier_status'] !== 'active') {
            return 'the courier is disabled';
        }
        return '';
    }

    private static function docState(int $daysLeft): string
    {
        if ($daysLeft < 0) return 'expired';
        if ($daysLeft <= self::WARNING_DAYS) return 'soon';
        return 'valid';
    }

    private function forPage(array $v): array
    {
        $insDays  = (int) $v['insurance_days_left'];
        $inspDays = (int) $v['inspection_days_left'];
        return [
            'vehicle_id'      => (int) $v['vehicle_id'],
            'plate'           => $v['license_plate'],
            'model'           => $v['model'],
            'type'            => $v['type_name'],
            'max_weight_kg'   => (float) $v['max_weight_kg'],
            'max_vol_m3'      => (float) $v['max_vol_m3'],
            'courier'         => $v['courier_name'],
            'courier_status'  => $v['courier_status'],
            'status'          => $v['approval_status'],
            'reviewed_by'     => $v['reviewed_by'],
            'insurance'       => ['date' => $v['insurance_expiry_date'],  'days_left' => $insDays,  'state' => self::docState($insDays),  'file' => $v['insurance_expiry_doc']],
            'inspection'      => ['date' => $v['inspection_expiry_date'], 'days_left' => $inspDays, 'state' => self::docState($inspDays), 'file' => $v['inspection_expiry_doc']],
            'orders_on_route' => (int) $v['orders_on_route'],
            'approve_problem' => $v['approval_status'] === 'Pending' ? $this->approveProblem($v) : '',
        ];
    }
}
