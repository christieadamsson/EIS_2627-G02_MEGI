<?php
// Controller - customer service requests. JSON {success, ... | error[, field]}. Rules: SupportService.
require_once __DIR__ . '/JsonController.php';
require_once __DIR__ . '/../services/SupportService.php';

class SupportController extends JsonController
{
    private SupportService $support;

    public function __construct(?SupportService $support = null)
    {
        $this->support = $support ?? new SupportService();
    }

    /** POST {"name","email","tracking","message"}   anyone, no login */
    public function submit(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['request' => $this->support->submit($this->jsonBody())]);
    }

    /** GET - every request, open ones first   staff only */
    public function list(): never
    {
        $this->requireMethod('GET');
        $this->handle(fn () => ['requests' => $this->support->listForStaff()]);
    }

    /** POST {"request_id": 3}   staff only */
    public function markHandled(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['request' => $this->support->markHandled((int) ($this->jsonBody()['request_id'] ?? 0))]);
    }
}
