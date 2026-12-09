<?php
// Controller - receives the login / register / logout / "who am I" requests from the browser,
// calls AuthService and answers JSON {success, user | error[, field]}.
require_once __DIR__ . '/JsonController.php';
require_once __DIR__ . '/../services/AuthService.php';

class AuthController extends JsonController
{
    private AuthService $auth;

    public function __construct(?AuthService $auth = null)
    {
        $this->auth = $auth ?? new AuthService();
    }

    /** POST {"email": "...", "password": "..."} */
    public function login(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $in = $this->jsonBody();
            return ['user' => $this->auth->login((string) ($in['email'] ?? ''), (string) ($in['password'] ?? ''))];
        });
    }

    /** POST {"name", "username", "email", "phone", "nif", "citizen_card", "role", "password"} */
    public function register(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $user = $this->auth->register($this->jsonBody());
            return ['user' => $user, 'needs_approval' => $user['status'] === 'pending'];
        });
    }

    /** POST (no body) */
    public function logout(): never
    {
        $this->requireMethod('POST');
        $this->handle(function () {
            $this->auth->logout();
            return [];
        });
    }

    /** GET -> the logged-in user, or 401 */
    public function me(): never
    {
        $this->requireMethod('GET');
        $this->handle(function () {
            $user = $this->auth->currentUser();
            if ($user === null) {
                throw new AuthException('Not logged in.', 401);
            }
            return ['user' => $user];
        });
    }
}
