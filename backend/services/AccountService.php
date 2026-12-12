<?php
// BLL - managing accounts and "My account" (Sprint 1 pages 4_admin.html, 5_staff.html, 8_profile.html).
//   admin -> manages STAFF:    approve / reject, edit, disable / enable, remove, add (active at once)
//   staff -> manages COURIERS: approve / reject, edit, disable / enable, remove
//            edits CLIENTS' personal details, PROPOSES new staff (pending until an admin approves)
//   everyone -> edits their own details and password (8_profile.html)
// Who is asking always comes from the PHP session (AuthService), never from the request.
require_once __DIR__ . '/AuthService.php';

class AccountService
{
    /**
     * What a manager may do to accounts of a role. 'list' = see them, 'pending' = only see the
     * pending ones (staff see the staff they proposed), 'propose' = create a pending account.
     */
    private const RIGHTS = [
        'admin' => [
            'staff' => ['list', 'approve', 'reject', 'disable', 'enable', 'remove', 'edit', 'create'],
        ],
        'staff' => [
            'courier' => ['list', 'approve', 'reject', 'disable', 'enable', 'remove', 'edit'],
            'client'  => ['list', 'edit'],
            'staff'   => ['pending', 'propose'],
        ],
    ];

    /** What "history" means per role, for the message when Remove is refused. */
    private const HISTORY = [
        'staff'   => 'approved couriers, reviewed vehicles or handled customer requests',
        'courier' => 'deliveries or routes',
        'client'  => 'orders',
    ];

    private UserRepository $users;
    private AuthService $auth;

    public function __construct(?UserRepository $users = null, ?AuthService $auth = null)
    {
        $this->users = $users ?? new UserRepository();
        $this->auth  = $auth ?? new AuthService($this->users);
    }

    // ---------- lists ----------

    /** Accounts of $role that the logged-in admin / staff member may see. */
    public function listAccounts(string $role): array
    {
        $me = $this->auth->requireRole(['admin', 'staff']);
        $rights = self::RIGHTS[$me['role']][$role] ?? [];
        if (!in_array('list', $rights, true) && !in_array('pending', $rights, true)) {
            throw new AuthException('Your account cannot see these accounts.', 403);
        }
        $onlyPending = !in_array('list', $rights, true);

        $result = [];
        foreach ($this->users->listByRole($role) as $u) {
            if ($onlyPending && $u['account_status'] !== 'pending') {
                continue;
            }
            $result[] = $this->forList($u);
        }
        return $result;
    }

    // ---------- approve / reject / disable / enable / remove ----------

    /** Returns a short message for the page. */
    public function act(int $userId, string $action): string
    {
        [$me, $target] = $this->managerAndTarget($userId, $action);
        $name = $target['name'];
        $status = $target['account_status'];

        switch ($action) {
            case 'approve':
                $this->requireStatus($status, 'pending', $name . ' is not waiting for approval.');
                Database::transaction(function () use ($target, $me) {
                    $this->users->setStatus($target['user_id'], 'active');
                    $this->users->setApprovedBy($target['user_id'], $target['role'], $me['user_id']);
                });
                return $name . ' is approved and can now log in.';

            case 'reject':
                // A pending account never logged in, so it has no history: delete it
                $this->requireStatus($status, 'pending', $name . ' is not waiting for approval.');
                $this->users->delete($target['user_id']);
                return $name . ' was rejected and the account deleted.';

            case 'disable':
                $this->requireStatus($status, 'active', $name . ' is not active.');
                $this->refuseIfCourierBusy($target, 'disabled');
                $this->users->setStatus($target['user_id'], 'disabled');
                return $name . ' is disabled and cannot log in until enabled again.';

            case 'enable':
                $this->requireStatus($status, 'disabled', $name . ' is not disabled.');
                $this->users->setStatus($target['user_id'], 'active');
                return $name . ' is active again.';

            case 'remove':
                if ($status === 'pending') {
                    throw new AuthException('Use Reject for an account that is waiting for approval.', 409);
                }
                $this->refuseIfCourierBusy($target, 'removed');
                if ($this->users->hasHistory($target['user_id'], $target['role'])) {
                    throw new AuthException($name . ' has history in the system (' . self::HISTORY[$target['role']]
                        . ') and cannot be removed. Disable the account instead.', 409);
                }
                try {
                    $this->users->delete($target['user_id']);
                } catch (PDOException $e) {
                    if ($e->getCode() === '23000') {
                        // Safety net: something else still points to this account
                        throw new AuthException($name . ' has orders or routes in the history and cannot be removed. Disable the account instead.', 409);
                    }
                    throw $e;
                }
                return $name . ' was removed.';
        }
        throw new AuthException('Unknown action.', 400);
    }

    // ---------- edit someone else's details ----------

    /** Admin edits staff, staff edit couriers and clients. The username stays (only its owner changes it). */
    public function updateAccount(int $userId, array $input): array
    {
        [, $target] = $this->managerAndTarget($userId, 'edit');
        $details = $this->auth->checkDetails($input, $target['user_id'], false);
        $this->users->updateDetails($target['user_id'], $details);
        return $this->forList($this->findInList($target));
    }

    // ---------- add staff ----------

    /** Admin: new staff member, active at once. Staff: proposed staff member, pending until an admin approves. */
    public function createStaff(array $input): array
    {
        $me = $this->auth->requireRole(['admin', 'staff']);
        $rights = self::RIGHTS[$me['role']]['staff'] ?? [];
        $direct = in_array('create', $rights, true);
        if (!$direct && !in_array('propose', $rights, true)) {
            throw new AuthException('Your account cannot add staff.', 403);
        }

        $details = $this->auth->checkDetails($input, null);
        $password = (string) ($input['password'] ?? '');
        AuthService::checkNewPassword($password, 'password');

        $id = Database::transaction(function () use ($details, $password, $direct, $me) {
            $id = $this->auth->createAccount(
                $details + ['role' => 'staff', 'account_status' => $direct ? 'active' : 'pending'], $password
            );
            if ($direct) {
                $this->users->setApprovedBy($id, 'staff', $me['user_id']);
            }
            return $id;
        });
        return $this->forList($this->findInList(['user_id' => $id, 'role' => 'staff']));
    }

    // ---------- My account (8_profile.html) ----------

    public function myAccount(): array
    {
        $me = $this->auth->requireRole(['client', 'courier', 'staff', 'admin']);
        $u = $this->users->findById($me['user_id']);
        return [
            'user_id'      => (int) $u['user_id'],
            'name'         => $u['name'],
            'username'     => $u['username'],
            'email'        => $u['email'],
            'phone'        => $u['phone'],
            'nif'          => $u['nif'],
            'citizen_card' => $u['citizen_card'],
            'role'         => $u['role'],
            'status'       => $u['account_status'],
            'created_at'   => $u['created_at'],
            'approved_by'  => $this->users->approvedByName((int) $u['user_id'], $u['role']),
        ];
    }

    /** Own details, username included. */
    public function updateMyAccount(array $input): array
    {
        $me = $this->auth->requireRole(['client', 'courier', 'staff', 'admin']);
        $details = $this->auth->checkDetails($input, $me['user_id'], true);
        $this->users->updateDetails($me['user_id'], $details);
        return $this->myAccount();
    }

    // ---------- helpers ----------

    /** The logged-in manager and the account they want to change; checks the right for $action. */
    private function managerAndTarget(int $userId, string $action): array
    {
        $me = $this->auth->requireRole(['admin', 'staff']);
        $target = $userId > 0 ? $this->users->findById($userId) : null;
        if ($target === null) {
            throw new AuthException('Account not found.', 404);
        }
        $target['user_id'] = (int) $target['user_id'];
        if ($target['user_id'] === $me['user_id']) {
            throw new AuthException('Use "My account" to change your own account.', 403);
        }
        $rights = self::RIGHTS[$me['role']][$target['role']] ?? [];
        if (!in_array($action, $rights, true)) {
            throw new AuthException('Your account cannot do this to ' . ($target['role'] === 'admin' ? 'an admin' : 'a ' . $target['role']) . ' account.', 403);
        }
        return [$me, $target];
    }

    private function requireStatus(string $status, string $needed, string $message): void
    {
        if ($status !== $needed) {
            throw new AuthException($message, 409);
        }
    }

    /** A courier with orders still to deliver keeps the account until they are finished. */
    private function refuseIfCourierBusy(array $target, string $what): void
    {
        if ($target['role'] !== 'courier') {
            return;
        }
        $open = $this->users->unfinishedCourierOrders($target['user_id']);
        if ($open > 0) {
            throw new AuthException(
                $target['name'] . ' still has ' . $open . ' unfinished order(s). They must be delivered or cancelled '
                . 'on the courier page before the account can be ' . $what . '.', 409
            );
        }
    }

    private function findInList(array $target): array
    {
        foreach ($this->users->listByRole($target['role']) as $u) {
            if ((int) $u['user_id'] === (int) $target['user_id']) {
                return $u;
            }
        }
        throw new AuthException('Account not found.', 404);
    }

    /** One row for the lists on the admin / staff page. */
    private function forList(array $u): array
    {
        $row = [
            'user_id'      => (int) $u['user_id'],
            'name'         => $u['name'],
            'username'     => $u['username'],
            'email'        => $u['email'],
            'phone'        => $u['phone'],
            'nif'          => $u['nif'],
            'citizen_card' => $u['citizen_card'],
            'role'         => $u['role'],
            'status'       => $u['account_status'],
            'created_at'   => $u['created_at'],
            'approved_by'  => $u['approved_by'] ?? null,
            'details'      => '',
        ];
        if ($u['role'] === 'courier') {
            $row['details'] = $u['vehicles'] . ' vehicle(s), ' . $u['approved_vehicles'] . ' approved · '
                . ((int) $u['on_route'] ? $u['on_route'] . ' order(s) on route now' : 'not on a route')
                . ' · ' . $u['delivered'] . ' delivered';
        } elseif ($u['role'] === 'client') {
            $row['details'] = $u['orders'] . ' order(s) · ' . $u['open_orders'] . ' open';
        }
        return $row;
    }
}
