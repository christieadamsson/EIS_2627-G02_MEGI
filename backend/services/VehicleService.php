<?php
// BLL - vehicles. Couriers register a vehicle or renew its documents (3_courier.html), staff approve
// or reject them (5_staff.html, with alerts for expired insurance / inspection). Who is asking always
// comes from the PHP session. A new or renewed vehicle is 'Pending' and cannot be used until approved.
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

    // ---------------------------------------------------------------- courier

    /** Plate rule, the same as the CSV import and the form. */
    private const PLATE_PATTERN = '/^[A-Z0-9-]{5,10}$/';
    /** The certificate is not stored on the server, only its name (like the e-POD photo). */
    private const DOCUMENT_PATTERN = '/\.(pdf|jpe?g|png|webp|gif)$/i';

    /**
     * Courier registers a vehicle: {"plate","model","type","insurance","inspection","certificate"}.
     * Capacity comes from the vehicle TYPE (WP2 checks routes against it), like vehicles from the CSV import.
     */
    public function registerOwn(array $in): array
    {
        $me = $this->auth->requireRole(['courier']);

        $plate = strtoupper(trim((string) ($in['plate'] ?? '')));
        if (!preg_match(self::PLATE_PATTERN, $plate)) {
            throw new AuthException('Enter a valid plate: 5–10 letters, digits or "-".', 422, 'plate');
        }
        $model = trim((string) ($in['model'] ?? ''));
        if (mb_strlen($model) < 2 || mb_strlen($model) > 80) {
            throw new AuthException('Enter the vehicle model (2–80 characters).', 422, 'model');
        }
        $type = $this->vehicles->typeByName(trim((string) ($in['type'] ?? '')));
        if ($type === null) {
            throw new AuthException('Type must be one of: ' . implode(', ', $this->vehicles->typeNames()) . '.', 422, 'type');
        }
        [$insurance, $inspection, $document] = $this->documents($in);
        if ($this->vehicles->plateTaken($plate)) {
            throw new AuthException('A vehicle with plate ' . $plate . ' is already registered.', 409, 'plate');
        }

        try {
            $id = $this->vehicles->insert([
                'license_plate' => $plate, 'type_id' => (int) $type['type_id'], 'courier_id' => $me['user_id'],
                'model' => $model, 'max_weight_kg' => $type['max_weight_kg'], 'max_vol_m3' => $type['max_vol_m3'],
                'insurance_expiry_date' => $insurance, 'inspection_expiry_date' => $inspection, 'document' => $document,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23000') {   // same plate saved a moment ago (UNIQUE license_plate)
                throw new AuthException('A vehicle with plate ' . $plate . ' is already registered.', 409, 'plate');
            }
            throw $e;
        }
        return $this->forPage($this->vehicles->find($id));
    }

    /** Courier sends new documents for one of their vehicles: {"vehicle_id","insurance","inspection","certificate"}. */
    public function renewOwn(array $in): array
    {
        $me = $this->auth->requireRole(['courier']);
        $vehicleId = (int) ($in['vehicle_id'] ?? 0);
        $v = $vehicleId > 0 ? $this->vehicles->find($vehicleId) : null;
        if ($v === null || (int) $v['courier_id'] !== $me['user_id']) {
            throw new AuthException('Vehicle not found.', 404);   // also for another courier's vehicle
        }
        if ($this->vehicles->onRouteNow($vehicleId)) {
            throw new AuthException('Finish your current route before renewing the documents of ' . $v['license_plate'] . '.', 409);
        }
        [$insurance, $inspection, $document] = $this->documents($in);

        $this->vehicles->renewDocuments($vehicleId, $me['user_id'], $insurance, $inspection, $document);
        return $this->forPage($this->vehicles->find($vehicleId));
    }

    /** Both expiry dates (today or later) and the certificate's file name. */
    private function documents(array $in): array
    {
        $insurance  = $this->futureDate($in['insurance'] ?? '', 'insurance', 'Insurance');
        $inspection = $this->futureDate($in['inspection'] ?? '', 'inspection', 'Inspection');
        $document = basename(str_replace('\\', '/', trim((string) ($in['certificate'] ?? ''))));   // name only, also for C:\fakepath\x.pdf
        if ($document === '' || mb_strlen($document) > 255 || !preg_match(self::DOCUMENT_PATTERN, $document)) {
            throw new AuthException('Attach the certificate (PDF or image).', 422, 'certificate');
        }
        return [$insurance, $inspection, $document];
    }

    private function futureDate(mixed $value, string $field, string $label): string
    {
        $value = is_string($value) ? trim($value) : '';
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new AuthException($label . ': enter a valid date.', 422, $field);
        }
        $today = new DateTimeImmutable('today');
        if ($date < $today) {
            throw new AuthException($label . ' must still be valid (today or later).', 422, $field);
        }
        if ($date > $today->modify('+15 years')) {
            throw new AuthException($label . ': that date is too far in the future.', 422, $field);
        }
        return $value;
    }

    // ---------------------------------------------------------------- helpers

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
