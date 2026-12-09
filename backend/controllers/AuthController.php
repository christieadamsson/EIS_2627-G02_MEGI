<?php
// Controller - receives the login / register / logout / "who am I" requests from the browser,
// calls AuthService and answers JSON {success, user | error[, field]}.
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../services/AuthService.php';

class AuthController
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

    // ---------- helpers ----------

    private function jsonBody(): array
    {
        $data = json_decode(file_get_contents('php://input') ?: '', true);
        if (!is_array($data)) {
            throw new AuthException('Send the form as JSON.', 400);
        }
        return $data;
    }

    private function requireMethod(string $method): void
    {
        if ($_SERVER['REQUEST_METHOD'] !== $method) {
            header('Allow: ' . $method);
            $this->respond(405, ['success' => false, 'error' => 'Use ' . $method]);
        }
    }

    private function handle(callable $work): never
    {
        try {
            $this->respond(200, ['success' => true] + $work());
        } catch (AuthException $e) {
            $body = ['success' => false, 'error' => $e->getMessage()];
            if ($e->getField() !== null) {
                $body['field'] = $e->getField();
            }
            $this->respond($e->getHttpCode(), $body);
        } catch (Throwable $e) {
            error_log('auth: ' . $e->getMessage());
            $this->respond(500, ['success' => false, 'error' => 'Internal error']);
        }
    }

    private function respond(int $code, array $body): never
    {
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($body);
        exit;
    }
}
