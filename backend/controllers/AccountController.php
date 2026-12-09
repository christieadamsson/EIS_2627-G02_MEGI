<?php
// Controller - account management (4_admin.html, 5_staff.html) and "My account" (8_profile.html).
// Answers JSON {success, ... | error[, field]}. Rules are in AccountService / AuthService.
require_once __DIR__ . '/JsonController.php';
require_once __DIR__ . '/../services/AccountService.php';

class AccountController extends JsonController
{
    private AccountService $accounts;

    public function __construct(?AccountService $accounts = null)
    {
        $this->accounts = $accounts ?? new AccountService();
    }

    /** GET ?role=staff|courier|client */
    public function list(): never
    {
        $this->requireMethod('GET');
        $this->handle(fn () => ['accounts' => $this->accounts->listAccounts((string) ($_GET['role'] ?? ''))]);
    }

    /** POST {"user_id": 9, "action": "approve" | "reject" | "disable" | "enable" | "remove"} */
    public function action(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $in = $this->jsonBody();
            return ['message' => $this->accounts->act((int) ($in['user_id'] ?? 0), (string) ($in['action'] ?? ''))];
        });
    }

    /** POST {"user_id", "name", "email", "phone", "nif", "citizen_card"} */
    public function update(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $in = $this->jsonBody();
            return ['account' => $this->accounts->updateAccount((int) ($in['user_id'] ?? 0), $in)];
        });
    }

    /** POST {"name", "username", "email", "phone", "nif", "citizen_card", "password"} - admin adds, staff propose */
    public function createStaff(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['account' => $this->accounts->createStaff($this->jsonBody())]);
    }

    /** GET - the logged-in user's own account */
    public function me(): never
    {
        $this->requireMethod('GET');
        $this->handle(fn () => ['account' => $this->accounts->myAccount()]);
    }

    /** POST {"name", "username", "email", "phone", "nif", "citizen_card"} */
    public function updateMe(): never
    {
        $this->requireMethod('POST');
        $this->handle(fn () => ['account' => $this->accounts->updateMyAccount($this->jsonBody())]);
    }

    /** POST {"current", "next"} */
    public function changePassword(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $in = $this->jsonBody();
            (new AuthService())->changeOwnPassword((string) ($in['current'] ?? ''), (string) ($in['next'] ?? ''));
            return [];
        });
    }
}
