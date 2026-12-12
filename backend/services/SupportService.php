<?php
// BLL - customer service requests. Anyone may SEND one (7_customerservice.html, no login);
// only staff see the list and mark requests as handled (5_staff.html). Same rules as the form.
require_once __DIR__ . '/AuthService.php';
require_once __DIR__ . '/../repositories/SupportRepository.php';

class SupportService
{
    /** At most this many requests per browser session per hour (simple protection against spam). */
    public const MAX_PER_HOUR = 5;
    private const TRACKING_PATTERN = '/^RR-\d{4}$/';

    private SupportRepository $requests;
    private AuthService $auth;

    public function __construct(?SupportRepository $requests = null, ?AuthService $auth = null)
    {
        $this->requests = $requests ?? new SupportRepository();
        $this->auth     = $auth ?? new AuthService();
    }

    /** Public: {"name","email","tracking","message"[,"website"]}. Returns {request_id, created_at}. */
    public function submit(array $in): array
    {
        AuthService::startSession();
        // "website" is a hidden field people never see; only bots fill it in -> pretend it worked
        if (trim((string) ($in['website'] ?? '')) !== '') {
            return ['request_id' => 0, 'created_at' => date('Y-m-d H:i:s')];
        }

        $name = trim((string) ($in['name'] ?? ''));
        if (mb_strlen($name) < 2 || mb_strlen($name) > 100) {
            throw new AuthException('Please enter your name (2–100 characters).', 422, 'name');
        }
        $email = trim((string) ($in['email'] ?? ''));
        if (mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new AuthException('Please enter a valid email address.', 422, 'email');
        }
        $tracking = strtoupper(trim((string) ($in['tracking'] ?? '')));
        if ($tracking !== '' && !preg_match(self::TRACKING_PATTERN, $tracking)) {
            throw new AuthException('Tracking numbers look like RR-1042.', 422, 'tracking');
        }
        $message = trim((string) ($in['message'] ?? ''));
        if (mb_strlen($message) < 10 || mb_strlen($message) > 2000) {
            throw new AuthException('Please write a message of 10–2000 characters.', 422, 'message');
        }

        $recent = array_filter($_SESSION['support_sent'] ?? [], fn ($t) => $t > time() - 3600);
        if (count($recent) >= self::MAX_PER_HOUR) {
            throw new AuthException('You have sent several messages already. Please wait a while or call us.', 429);
        }

        $id = $this->requests->insert($name, $email, $tracking === '' ? null : $tracking, $message);
        $recent[] = time();
        $_SESSION['support_sent'] = array_values($recent);
        return ['request_id' => $id, 'created_at' => $this->requests->find($id)['created_at']];
    }

    public function listForStaff(): array
    {
        $this->auth->requireRole(['staff']);
        return array_map([$this, 'forPage'], $this->requests->listAll());
    }

    public function markHandled(int $requestId): array
    {
        $me = $this->auth->requireRole(['staff']);
        $request = $requestId > 0 ? $this->requests->find($requestId) : null;
        if ($request === null) {
            throw new AuthException('Request not found.', 404);
        }
        if (!$this->requests->markHandled($requestId, $me['user_id'])) {
            throw new AuthException('This request was already handled.', 409);
        }
        return $this->forPage($this->requests->find($requestId));
    }

    private function forPage(array $r): array
    {
        return [
            'request_id'   => (int) $r['request_id'],
            'name'         => $r['name'],
            'email'        => $r['email'],
            'tracking'     => $r['tracking_number'],
            'order_id'     => $r['order_id'] === null ? null : (int) $r['order_id'],
            'order_status' => $r['order_status'],
            'message'      => $r['message'],
            'status'       => $r['status'],
            'created_at'   => $r['created_at'],
            'handled_by'   => $r['handled_by'],
            'handled_at'   => $r['handled_at'],
        ];
    }
}
