<?php
// Controller - staff vehicle approvals (5_staff.html). JSON {success, ... | error}. Rules: VehicleService.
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
}
