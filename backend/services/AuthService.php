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
        $name        = trim((string) ($input['name'] ?? ''));
        $username    = trim((string) ($input['username'] ?? ''));
        $email       = trim((string) ($input['email'] ?? ''));
        $phone       = preg_replace('/\s/', '', (string) ($input['phone'] ?? ''));
        $nif         = trim((string) ($input['nif'] ?? ''));
        $citizenCard = strtoupper(preg_replace('/[\s-]/', '', (string) ($input['citizen_card'] ?? '')));
        $role        = (string) ($input['role'] ?? '');
        $password    = (string) ($input['password'] ?? '');

        if ($name === '' || mb_strlen($name) > 100) {
            throw new AuthException('Please enter your full name (at most 100 characters).', 422, 'name');
        }
        if (!preg_match(self::USERNAME_PATTERN, $username)) {
            throw new AuthException('3–20 characters: letters, numbers, dot or underscore.', 422, 'username');
        }
        if (mb_strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new AuthException('Please enter a valid email address.', 422, 'email');
        }
        if (!preg_match(self::PHONE_PATTERN, $phone)) {
            throw new AuthException('Enter 9 digits (optionally starting with +351).', 422, 'phone');
        }
        if (!preg_match(self::NIF_PATTERN, $nif)) {
            throw new AuthException('The NIF must have exactly 9 digits.', 422, 'nif');
        }
        if (!preg_match(self::CC_PATTERN, $citizenCard)) {
            throw new AuthException('Use the format on your card, e.g. 12345678 9 ZZ4.', 422, 'citizen_card');
        }
        if (!in_array($role, self::SELF_REGISTER_ROLES, true)) {
            throw new AuthException('Please choose a role.', 422, 'role');
        }
        if (strlen($password) < 8 || strlen($password) > 72
            || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            // 72 bytes is the most bcrypt uses
            throw new AuthException('8–72 characters, with letters and numbers.', 422, 'password');
        }

        if ($this->users->usernameExists($username)) {
            throw new AuthException('This username is already taken.', 409, 'username');
        }
        if ($this->users->emailExists($email)) {
            throw new AuthException('An account with this email already exists.', 409, 'email');
        }
        if ($this->users->citizenCardExists($citizenCard)) {
            throw new AuthException('An account with this citizen card number already exists.', 409, 'citizen_card');
        }

        $account = [
            'name' => $name, 'username' => $username, 'email' => $email, 'phone' => $phone, 'nif' => $nif,
            'citizen_card' => $citizenCard, 'role' => $role,
            'account_status' => $role === 'client' ? 'active' : 'pending',
        ];
        try {
            $id = $this->users->create($account, password_hash($password, PASSWORD_DEFAULT));
        } catch (PDOException $e) {
            // Two registrations at the same moment: the UNIQUE keys still stop the second one
            if ($e->getCode() === '23000') {
                throw new AuthException('This username, email or citizen card number is already in use.', 409);
            }
            throw $e;
        }
        return self::publicUser($this->users->findById($id));
    }

    /** The account data the browser gets back. */
    private static function publicUser(array $user): array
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
