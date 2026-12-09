<?php
// BLL - login, registration and the session (spec §3 Single Sign-In Security).
// Passwords are stored only as password_hash() values (bcrypt) and checked with password_verify().
// No SQL here (UserRepository) and no HTTP here (AuthController).
require_once __DIR__ . '/../repositories/UserRepository.php';

class AuthException extends Exception
{
    public function __construct(string $message, private int $httpCode = 400, private ?string $field = null)
    {
        parent::__construct($message);
    }

    public function getHttpCode(): int { return $this->httpCode; }
    public function getField(): ?string { return $this->field; }
}

class AuthService
{
    /** Who may register themselves. Admin accounts are never created from the public form. */
    public const SELF_REGISTER_ROLES = ['client', 'courier', 'staff'];

    /** Same rules as the register form in frontend/js/login.js. */
    private const USERNAME_PATTERN = '/^[A-Za-z0-9._]{3,20}$/';
    private const PHONE_PATTERN    = '/^(\+351)?\d{9}$/';
    private const NIF_PATTERN      = '/^\d{9}$/';
    private const CC_PATTERN       = '/^\d{9}[A-Z0-9]{2}\d$/';

    private UserRepository $users;

    public function __construct(?UserRepository $users = null)
    {
        $this->users = $users ?? new UserRepository();
    }

    /** Starts the PHP session with a safer cookie: not readable by JavaScript, not sent by other sites. */
    public static function startSession(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        session_set_cookie_params([
            'lifetime' => 0,          // until the browser is closed
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',      // Lax: still sent when MockGateway redirects back (WP1)
            'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        ]);
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    /**
     * Checks email + password and logs the user in. Returns the public account data.
     * The same message for "unknown email" and "wrong password", so nobody can find out which emails exist.
     */
    public function login(string $email, string $password): array
    {
        $email = trim($email);
        if ($email === '' || $password === '') {
            throw new AuthException('Please enter your email and password.', 400);
        }

        $user = $this->users->findByEmailWithHash($email);
        // Unknown email: still run password_verify once, so the answer takes the same time
        $hash = $user['password_hash'] ?? '$2y$12$CodxVuquWCjQ3YZPOydZ0ehr/FbdPre5.VY2mVm9Z7ZxMu9xWV1Ea';
        $passwordOk = password_verify($password, $hash);
        if (!$user || !$passwordOk) {
            throw new AuthException('Email or password is incorrect.', 401);
        }

        // Only tell about the account status once the password is known to be right
        $approver = $user['role'] === 'courier' ? 'a staff member' : 'an administrator';
        if ($user['account_status'] === 'pending') {
            throw new AuthException('Your account is waiting for approval by ' . $approver . '.', 403);
        }
        if ($user['account_status'] !== 'active') {
            throw new AuthException('Your account has been disabled. Please contact ' . $approver . '.', 403);
        }

        // Old hash settings (e.g. a lower cost): store a fresh hash now that we know the password
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int) $user['user_id'], password_hash($password, PASSWORD_DEFAULT));
        }

        self::startSession();
        session_regenerate_id(true);      // new session id after login (no session fixation)
        $_SESSION['user_id'] = (int) $user['user_id'];
        $_SESSION['role']    = $user['role'];

        unset($user['password_hash']);
        return self::publicUser($user);
    }

    public function logout(): void
    {
        self::startSession();
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', [
                'expires' => time() - 3600, 'path' => $p['path'], 'domain' => $p['domain'],
                'secure' => $p['secure'], 'httponly' => $p['httponly'], 'samesite' => $p['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }

    /**
     * The logged-in user, read again from the database on every call, so an account that was
     * disabled after logging in loses access straight away. Null when nobody (active) is logged in.
     */
    public function currentUser(): ?array
    {
        self::startSession();
        if (!isset($_SESSION['user_id'])) {
            return null;
        }
        $user = $this->users->findById((int) $_SESSION['user_id']);
        if (!$user || $user['account_status'] !== 'active') {
            $this->logout();
            return null;
        }
        return self::publicUser($user);
    }

    /** The logged-in user if their role is one of $roles, otherwise an AuthException (401 / 403). */
    public function requireRole(array $roles): array
    {
        $user = $this->currentUser();
        if ($user === null) {
            throw new AuthException('Please log in first.', 401);
        }
        if (!in_array($user['role'], $roles, true)) {
            throw new AuthException('Your account cannot do this.', 403);
        }
        return $user;
    }

    /**
     * Creates an account. Clients are active straight away; couriers wait for a staff member,
     * staff wait for an admin (status 'pending'). Returns the public account data.
     */
    public function register(array $input): array
    {
        $role = (string) ($input['role'] ?? '');
        $details = $this->checkDetails($input, null);
        if (!in_array($role, self::SELF_REGISTER_ROLES, true)) {
            throw new AuthException('Please choose a role.', 422, 'role');
        }
        self::checkNewPassword((string) ($input['password'] ?? ''), 'password');

        $id = $this->createAccount($details + ['role' => $role, 'account_status' => $role === 'client' ? 'active' : 'pending'],
                                   (string) $input['password']);
        return self::publicUser($this->users->findById($id));
    }

    /**
     * Saves a new account (details already checked). Also used by AccountService (admin adds staff).
     * Returns the new user id.
     */
    public function createAccount(array $account, string $password): int
    {
        try {
            return $this->users->create($account, password_hash($password, PASSWORD_DEFAULT));
        } catch (PDOException $e) {
            // Two registrations at the same moment: the UNIQUE keys still stop the second one
            if ($e->getCode() === '23000') {
                throw new AuthException('This username, email or citizen card number is already in use.', 409);
            }
            throw $e;
        }
    }

    /**
     * Cleans and checks personal details: name, username, email, phone, nif, citizen_card.
     * The same rules for registering, "My account", adding staff and staff editing an account.
     * $exceptUserId: the account being edited (its own username / email / card do not count as taken).
     * $withUsername = false: the username is not part of the form (staff editing someone else).
     * Returns the cleaned values; throws AuthException with the field name.
     */
    public function checkDetails(array $input, ?int $exceptUserId, bool $withUsername = true): array
    {
        $d = [
            'name'         => trim((string) ($input['name'] ?? '')),
            'email'        => trim((string) ($input['email'] ?? '')),
            'phone'        => preg_replace('/\s/', '', (string) ($input['phone'] ?? '')),
            'nif'          => trim((string) ($input['nif'] ?? '')),
            'citizen_card' => strtoupper(preg_replace('/[\s-]/', '', (string) ($input['citizen_card'] ?? ''))),
        ];
        if ($withUsername) {
            $d['username'] = trim((string) ($input['username'] ?? ''));
        }

        if (mb_strlen($d['name']) < 3 || mb_strlen($d['name']) > 100) {
            throw new AuthException('Please enter the full name (3–100 characters).', 422, 'name');
        }
        if ($withUsername && !preg_match(self::USERNAME_PATTERN, $d['username'])) {
            throw new AuthException('3–20 characters: letters, numbers, dot or underscore.', 422, 'username');
        }
        if (mb_strlen($d['email']) > 150 || !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
            throw new AuthException('Please enter a valid email address.', 422, 'email');
        }
        if (!preg_match(self::PHONE_PATTERN, $d['phone'])) {
            throw new AuthException('Enter 9 digits (optionally starting with +351).', 422, 'phone');
        }
        if (!preg_match(self::NIF_PATTERN, $d['nif'])) {
            throw new AuthException('The NIF must have exactly 9 digits.', 422, 'nif');
        }
        if (!preg_match(self::CC_PATTERN, $d['citizen_card'])) {
            throw new AuthException('Use the format on the card, e.g. 12345678 9 ZZ4.', 422, 'citizen_card');
        }

        if ($withUsername && $this->users->usernameExists($d['username'], $exceptUserId)) {
            throw new AuthException('This username is already taken.', 409, 'username');
        }
        if ($this->users->emailExists($d['email'], $exceptUserId)) {
            throw new AuthException('Another account already uses this email.', 409, 'email');
        }
        if ($this->users->citizenCardExists($d['citizen_card'], $exceptUserId)) {
            throw new AuthException('Another account already uses this citizen card number.', 409, 'citizen_card');
        }
        return $d;
    }

    /** Password rules: 8–72 characters (72 bytes is the most bcrypt uses), letters and numbers. */
    public static function checkNewPassword(string $password, string $field): void
    {
        if (strlen($password) < 8 || strlen($password) > 72
            || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            throw new AuthException('8–72 characters, with letters and numbers.', 422, $field);
        }
    }

    /** "My account": change your own password. The current password must be right. */
    public function changeOwnPassword(string $current, string $new): void
    {
        $me = $this->requireRole(['client', 'courier', 'staff', 'admin']);
        $account = $this->users->findByEmailWithHash($me['email']);
        if (!$account || !password_verify($current, $account['password_hash'])) {
            throw new AuthException('Your current password is not correct.', 403, 'current');
        }
        self::checkNewPassword($new, 'next');
        if ($new === $current) {
            throw new AuthException('The new password must be different from the current one.', 422, 'next');
        }
        $this->users->updatePasswordHash($me['user_id'], password_hash($new, PASSWORD_DEFAULT));
        session_regenerate_id(true);
    }

    /** The account data the browser gets back. */
    public static function publicUser(array $user): array
    {
        return [
            'user_id'  => (int) $user['user_id'],
            'name'     => $user['name'],
            'username' => $user['username'],
            'email'    => $user['email'],
            'role'     => $user['role'],
            'status'   => $user['account_status'],
        ];
    }
}
