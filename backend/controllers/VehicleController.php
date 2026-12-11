<?php
// Controller - vehicles: staff approvals (5_staff.html) and a courier's own vehicles (3_courier.html).
// JSON {success, ... | error[, field]}. Rules: VehicleService.
require_once __DIR__ . '/JsonController.php';
require_once __DIR__ . '/../services/VehicleService.php';

class VehicleController extends JsonController
{
    private VehicleService $vehicles;

    public function __construct(?VehicleService $vehicles = null)
    {
        $this->vehicles = $vehicles ?? new VehicleService();
    }

    /** GET - every vehicle, pending first */
    public function list(): never
    {
        $this->requireMethod('GET');
        $this->handle(fn () => ['vehicles' => $this->vehicles->listForStaff(), 'warning_days' => VehicleService::WARNING_DAYS]);
    }

    /** POST {"vehicle_id": 3, "action": "approve" | "reject"} */
    public function review(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $in = $this->jsonBody();
            return ['vehicle' => $this->vehicles->review((int) ($in['vehicle_id'] ?? 0), (string) ($in['action'] ?? ''))];
        });
    }

    /** POST {"plate","model","type","insurance","inspection","certificate"}   courier only */
    public function register(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['vehicle' => $this->vehicles->registerOwn($this->jsonBody())]);
    }

    /** POST {"vehicle_id","insurance","inspection","certificate"}   courier only, own vehicle */
    public function renew(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['vehicle' => $this->vehicles->renewOwn($this->jsonBody())]);
    }
}
