<?php
// BLL - admin CSV import/export (spec §6): seed initial data (users, vehicles, orders and staff)
// and export the same information to .csv. No SQL here (CsvRepository / OrderService do the database work).
//
// Rules:
//  - Export: never the password hash. A text cell that starts with = + - @ is prefixed with ' so
//    Excel does not run it as a formula ("CSV injection").
//  - Import: columns are found by their header name (order does not matter, extra columns are ignored,
//    so an exported file can be imported again). Comma or semicolon (Excel in PT/DE) both work.
//  - Every row is checked with the same rules as the forms on the website.
//  - ALL OR NOTHING: the whole file is saved in ONE transaction. If any row is wrong, nothing is
//    saved and the admin gets the list of problems with their line numbers.
//  - Passwords are hashed with password_hash(). Admin accounts cannot be imported.
//  - Orders go through OrderService (same checks and server-side price as the client page) and
//    start as 'Awaiting Payment' (WP1: couriers only see paid orders).
require_once __DIR__ . '/../repositories/Database.php';
require_once __DIR__ . '/../repositories/CsvRepository.php';
require_once __DIR__ . '/OrderService.php';

/** Business error for the API; $errors = the problems per line of an import. */
class CsvException extends RuntimeException
{
    public function __construct(string $message, private int $httpCode = 400, private array $errors = [])
    {
        parent::__construct($message);
    }

    public function getHttpCode(): int
    {
        return $this->httpCode;
    }

    public function getErrors(): array
    {
        return $this->errors;
    }
}

/** One wrong row (internal: collected into the CsvException). */
class CsvRowException extends RuntimeException {}

class CsvService
{
    public const TABLES = ['users', 'staff', 'vehicles', 'orders'];

    /** Largest file and number of rows per import (passwords are hashed and orders ask OSRM for the distance). */
    public const MAX_BYTES = 1048576;   // 1 MB
    public const MAX_ROWS = 200;
    public const MAX_ORDER_ROWS = 50;
    /** Stop listing problems after this many (the file has to be fixed anyway). */
    private const MAX_ERRORS = 25;

    /** Columns an import needs ([required], [optional]). Also the header of the template file. */
    private const COLUMNS = [
        'users'    => [['name', 'username', 'email', 'phone', 'nif', 'citizen_card', 'role', 'password'], ['account_status']],
        'staff'    => [['name', 'username', 'email', 'phone', 'nif', 'citizen_card', 'password'], ['account_status']],
        'vehicles' => [['license_plate', 'type', 'courier_username', 'model', 'insurance_expiry_date', 'inspection_expiry_date'],
                       ['approval_status']],
        'orders'   => [['client_username', 'recipient_name', 'delivery_address', 'description', 'category', 'weight_kg',
                        'origin_lat', 'origin_lon', 'dest_lat', 'dest_lon'],
                       ['length_cm', 'width_cm', 'height_cm', 'volume_m3']],
    ];

    private CsvRepository $repo;
    private OrderService $orders;

    public function __construct(?CsvRepository $repo = null, ?OrderService $orders = null)
    {
        $this->repo   = $repo   ?? new CsvRepository();
        $this->orders = $orders ?? new OrderService();
    }

    // ================================================================ export

    /** ['filename' => .., 'columns' => [..], 'rows' => [[..], ..]] ready to write as CSV. */
    public function export(string $table): array
    {
        $rows = match ($this->checkTable($table)) {
            'users'    => $this->repo->exportUsers(null),
            'staff'    => $this->repo->exportUsers('staff'),
            'vehicles' => $this->repo->exportVehicles(),
            'orders'   => $this->repo->exportOrders(),
        };
        $columns = $rows ? array_keys($rows[0]) : $this->exportColumns($table);
        return [
            'filename' => 'pdp_' . $table . '_' . date('Y-m-d') . '.csv',
            'columns'  => $columns,
            'rows'     => array_map(fn ($r) => array_map([$this, 'safeCell'], array_values($r)), $rows),
        ];
    }

    /** An empty file with the import columns: required first, then optional. */
    public function template(string $table): array
    {
        [$required, $optional] = self::COLUMNS[$this->checkTable($table)];
        return ['filename' => 'pdp_' . $table . '_template.csv', 'columns' => array_merge($required, $optional), 'rows' => []];
    }

    /** What the admin page shows next to the import form. */
    public function columnHelp(): array
    {
        $help = [];
        foreach (self::COLUMNS as $table => [$required, $optional]) {
            $help[$table] = ['required' => $required, 'optional' => $optional];
        }
        return $help;
    }

    // ================================================================ import

    /**
     * Imports one CSV file into $table. Returns ['table' => .., 'imported' => n].
     * Throws CsvException (with the problems per line) and saves NOTHING if any row is wrong.
     */
    public function import(string $table, string $path, int $size, int $adminId): array
    {
        $this->checkTable($table);
        if ($size <= 0) {
            throw new CsvException('The file is empty');
        }
        if ($size > self::MAX_BYTES) {
            throw new CsvException('The file is too big (max. 1 MB)', 413);
        }

        [$header, $records] = $this->readCsv($path);
        [$required] = self::COLUMNS[$table];
        $missing = array_values(array_diff($required, $header));
        if ($missing) {
            throw new CsvException('Missing column(s) in line 1: ' . implode(', ', $missing), 422);
        }
        if ($table === 'orders' && !in_array('volume_m3', $header, true)
            && array_diff(['length_cm', 'width_cm', 'height_cm'], $header)) {
            throw new CsvException('Orders need either length_cm, width_cm and height_cm, or volume_m3', 422);
        }
        if (!$records) {
            throw new CsvException('The file has a header but no rows');
        }
        $max = $table === 'orders' ? self::MAX_ORDER_ROWS : self::MAX_ROWS;
        if (count($records) > $max) {
            throw new CsvException(sprintf('Too many rows: %d (max. %d per file - split it into smaller files)', count($records), $max), 413);
        }

        // One transaction: every row is checked AND inserted; at the end, any problem -> rollback.
        // (Rows inserted earlier in the file count for "already taken", so duplicates inside the file are found too.)
        return Database::transaction(function () use ($table, $records, $adminId) {
            $errors = [];
            foreach ($records as [$line, $row]) {
                try {
                    match ($table) {
                        'users'    => $this->importUser($row, null, $adminId),
                        'staff'    => $this->importUser($row, 'staff', $adminId),
                        'vehicles' => $this->importVehicle($row),
                        'orders'   => $this->importOrder($row),
                    };
                } catch (CsvRowException | OrderException $e) {
                    $errors[] = 'Line ' . $line . ': ' . $e->getMessage();
                } catch (PDOException $e) {
                    if ($e->getCode() !== '23000') {   // 23000 = a database rule (unique, foreign key) refused the row
                        throw $e;
                    }
                    $errors[] = 'Line ' . $line . ': refused by the database (duplicate or unknown reference)';
                }
                if (count($errors) >= self::MAX_ERRORS) {
                    $errors[] = 'Stopped after ' . self::MAX_ERRORS . ' problems.';
                    break;
                }
            }
            if ($errors) {
                throw new CsvException('Nothing was imported: fix these problems and upload the file again', 422, $errors);
            }
            return ['table' => $table, 'imported' => count($records)];
        });
    }

    // ---------------------------------------------------------------- one row per table

    /** users.csv (client / courier / staff) or staff.csv ($forcedRole = 'staff'). */
    private function importUser(array $r, ?string $forcedRole, int $adminId): void
    {
        $name = trim($r['name']);
        if (mb_strlen($name) < 3 || mb_strlen($name) > 100) {
            throw new CsvRowException('name must be 3–100 characters');
        }
        $username = trim($r['username']);
        if (!preg_match('/^[A-Za-z0-9._]{3,20}$/', $username)) {
            throw new CsvRowException('username must be 3–20 letters, numbers, dot or underscore');
        }
        $email = trim($r['email']);
        if (mb_strlen($email) > 150 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new CsvRowException('email "' . $email . '" is not valid');
        }
        $phone = preg_replace('/\s+/', '', $r['phone']);
        if (!preg_match('/^(\+351)?\d{9}$/', $phone)) {
            throw new CsvRowException('phone must be 9 digits (optionally starting with +351)');
        }
        $nif = trim($r['nif']);
        if (!preg_match('/^\d{9}$/', $nif)) {
            throw new CsvRowException('nif must be exactly 9 digits');
        }
        // Same format as the website: 8 digits + check digit + 2 characters + check digit, stored without spaces
        $card = strtoupper(preg_replace('/[\s-]+/', '', $r['citizen_card']));
        if (!preg_match('/^\d{9}[A-Z0-9]{2}\d$/', $card)) {
            throw new CsvRowException('citizen_card must look like 123456789ZZ4');
        }

        $role = $forcedRole ?? strtolower(trim($r['role']));
        if ($forcedRole !== null && isset($r['role']) && trim($r['role']) !== '' && strtolower(trim($r['role'])) !== $forcedRole) {
            throw new CsvRowException('role must be "' . $forcedRole . '" in a ' . $forcedRole . ' file');
        }
        if ($role === 'admin') {
            throw new CsvRowException('admin accounts cannot be imported');
        }
        if (!in_array($role, ['client', 'courier', 'staff'], true)) {
            throw new CsvRowException('role must be client, courier or staff');
        }
        $status = strtolower(trim($r['account_status'] ?? ''));
        $status = $status === '' ? 'active' : $status;
        if (!in_array($status, ['active', 'pending', 'disabled'], true)) {
            throw new CsvRowException('account_status must be active, pending or disabled');
        }
        $password = $r['password'];
        if (strlen($password) < 8 || !preg_match('/[A-Za-z]/', $password) || !preg_match('/\d/', $password)) {
            throw new CsvRowException('password must have at least 8 characters with letters and numbers');
        }

        $taken = $this->repo->accountTaken($username, $email, $card);
        foreach (['username' => $username, 'email' => $email, 'citizen_card' => $card] as $field => $value) {
            if ($taken[$field]) {
                throw new CsvRowException($field . ' "' . $value . '" is already used by another account');
            }
        }

        $userId = $this->repo->insertUser([
            'name' => $name, 'username' => $username, 'email' => $email, 'phone' => $phone, 'nif' => $nif,
            'citizen_card' => $card, 'password_hash' => password_hash($password, PASSWORD_DEFAULT),
            'role' => $role, 'account_status' => $status,
        ]);
        // An active staff account imported by the admin counts as approved by that admin
        $approvedBy = ($role === 'staff' && $status === 'active') ? $adminId : null;
        $this->repo->insertRoleRow($role, $userId, $approvedBy);
    }

    private function importVehicle(array $r): void
    {
        $plate = strtoupper(trim($r['license_plate']));
        if (!preg_match('/^[A-Z0-9-]{5,10}$/', $plate)) {
            throw new CsvRowException('license_plate must be 5–10 letters, digits or "-"');
        }
        if ($this->repo->plateTaken($plate)) {
            throw new CsvRowException('license_plate "' . $plate . '" already exists');
        }
        $type = $this->repo->vehicleTypeByName(trim($r['type']));
        if ($type === null) {
            throw new CsvRowException('type must be one of: ' . implode(', ', $this->repo->vehicleTypeNames()));
        }
        $courierId = $this->repo->userIdByUsername(trim($r['courier_username']), 'courier');
        if ($courierId === null) {
            throw new CsvRowException('courier_username "' . trim($r['courier_username']) . '" is not a courier');
        }
        $model = trim($r['model']);
        if ($model === '' || mb_strlen($model) > 80) {
            throw new CsvRowException('model must be 1–80 characters');
        }
        $insurance  = $this->date($r['insurance_expiry_date'], 'insurance_expiry_date');
        $inspection = $this->date($r['inspection_expiry_date'], 'inspection_expiry_date');
        $status = ucfirst(strtolower(trim($r['approval_status'] ?? '')));
        $status = $status === '' ? 'Pending' : $status;
        if (!in_array($status, ['Pending', 'Approved', 'Rejected'], true)) {
            throw new CsvRowException('approval_status must be Pending, Approved or Rejected');
        }

        $vehicleId = $this->repo->insertVehicle([
            'license_plate' => $plate, 'type_id' => (int) $type['type_id'], 'courier_id' => $courierId,
            'model' => $model,
            // Capacity comes from the vehicle TYPE (WP2), like every other vehicle
            'max_weight_kg' => $type['max_weight_kg'], 'max_vol_m3' => $type['max_vol_m3'],
            'insurance_expiry_date' => $insurance, 'inspection_expiry_date' => $inspection,
            'approval_status' => $status,
        ]);
        if ($status === 'Approved') {
            $this->repo->setActiveVehicleIfNone($courierId, $vehicleId);   // so the courier can get orders (WP2/WP3)
        }
    }

    private function importOrder(array $r): void
    {
        $clientId = $this->repo->userIdByUsername(trim($r['client_username']), 'client');
        if ($clientId === null) {
            throw new CsvRowException('client_username "' . trim($r['client_username']) . '" is not a client');
        }

        // Size: length × width × height in cm, or (e.g. from an export) the volume in m³ as a cube
        $hasSides = isset($r['length_cm'], $r['width_cm'], $r['height_cm'])
                 && trim($r['length_cm'] . $r['width_cm'] . $r['height_cm']) !== '';
        if ($hasSides) {
            $sides = [$r['length_cm'], $r['width_cm'], $r['height_cm']];
        } else {
            $volume = trim($r['volume_m3'] ?? '');
            if (!is_numeric($volume) || (float) $volume <= 0) {
                throw new CsvRowException('give length_cm, width_cm and height_cm, or a positive volume_m3');
            }
            $side = round(((float) $volume) ** (1 / 3) * 100, 4);
            $sides = [$side, $side, $side];
        }

        // Same checks and price as an order placed on the client page
        $this->orders->createOrder($clientId, [
            'recipient_name'   => $r['recipient_name'],
            'delivery_address' => $r['delivery_address'],
            'description'      => $r['description'],
            'category'         => trim($r['category']),
            'weight_kg'        => trim($r['weight_kg']),
            'length_cm'        => trim((string) $sides[0]),
            'width_cm'         => trim((string) $sides[1]),
            'height_cm'        => trim((string) $sides[2]),
            'origin'           => ['lat' => trim($r['origin_lat']), 'lon' => trim($r['origin_lon'])],
            'destination'      => ['lat' => trim($r['dest_lat']),   'lon' => trim($r['dest_lon'])],
        ]);
    }

    // ---------------------------------------------------------------- reading the file

    /**
     * Returns [header, [[line, row], ...]]: header names in lower case, each row as name => text.
     * Empty lines are skipped; line = the line number the admin sees in Excel (header = line 1).
     */
    private function readCsv(string $path): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new CsvException('The file could not be read');
        }
        try {
            $first = fgets($handle);
            if ($first === false) {
                throw new CsvException('The file is empty');
            }
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);   // Excel's UTF-8 marker
            if (!mb_check_encoding($first, 'UTF-8')) {
                throw new CsvException('Save the file as "CSV UTF-8"');
            }
            // Excel in Portugal/Germany saves with ";" - use whichever the header line uses more
            $delimiter = substr_count($first, ';') > substr_count($first, ',') ? ';' : ',';

            $header = array_map(
                fn ($h) => strtolower(preg_replace('/\s+/', '_', trim($h))),
                str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', '')
            );
            if (count($header) !== count(array_unique($header))) {
                throw new CsvException('A column name appears twice in line 1', 422);
            }

            $records = [];
            $line = 1;
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $line++;
                if ($cells === [null] || trim(implode('', $cells)) === '') {
                    continue;   // empty line
                }
                if (count($records) > self::MAX_ROWS) {
                    $records[] = [$line, []];   // only counted, the size check refuses the file
                    continue;
                }
                $row = [];
                foreach ($header as $i => $name) {
                    $value = (string) ($cells[$i] ?? '');
                    if (!mb_check_encoding($value, 'UTF-8')) {
                        throw new CsvException('Line ' . $line . ' is not UTF-8: save the file as "CSV UTF-8"');
                    }
                    $row[$name] = $value;
                }
                $records[] = [$line, $row];
            }
            return [$header, $records];
        } finally {
            fclose($handle);
        }
    }

    // ---------------------------------------------------------------- helpers

    private function checkTable(string $table): string
    {
        if (!in_array($table, self::TABLES, true)) {
            throw new CsvException('table must be one of: ' . implode(', ', self::TABLES));
        }
        return $table;
    }

    /** Header of an export when the table is empty. */
    private function exportColumns(string $table): array
    {
        return match ($table) {
            'users', 'staff' => ['user_id', 'username', 'name', 'email', 'phone', 'nif', 'citizen_card', 'role', 'account_status', 'created_at'],
            'vehicles' => ['vehicle_id', 'license_plate', 'type', 'courier_username', 'model', 'max_weight_kg', 'max_vol_m3',
                           'insurance_expiry_date', 'inspection_expiry_date', 'approval_status', 'created_at'],
            'orders' => ['order_id', 'client_username', 'recipient_name', 'delivery_address', 'description', 'category',
                         'weight_kg', 'volume_m3', 'origin_lat', 'origin_lon', 'dest_lat', 'dest_lon', 'price', 'status',
                         'courier_username', 'created_at', 'accepted_at', 'picked_up_at', 'completed_at'],
        };
    }

    /** "CSV injection": text starting with = + - @ would be run as a formula by Excel. Numbers stay as they are. */
    private function safeCell(mixed $value): string
    {
        $text = $value === null ? '' : (string) $value;
        if ($text !== '' && !is_numeric($text) && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }
        return $text;
    }

    /** 'YYYY-MM-DD' that is a real date. */
    private function date(string $value, string $field): string
    {
        $value = trim($value);
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            throw new CsvRowException($field . ' must be a date like 2027-06-30');
        }
        return $value;
    }
}
