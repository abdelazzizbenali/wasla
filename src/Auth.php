<?php

declare(strict_types=1);

namespace Transit;

/**
 * Stateless authentication.
 *
 * Sessions are signed cookies (HMAC-SHA256) so the app needs no session table
 * and behaves identically on PHP-FPM, the built-in server and PHP-in-wasm.
 */
final class Auth
{
    public const COOKIE = 'transit_session';
    public const CSRF = 'transit_csrf';
    private const TTL = 60 * 60 * 12;      // 12h

    private static ?array $resolved = null;
    private static ?string $key = null;

    public static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $config = Db::config();
        if (!empty($config['app']['secret'])) {
            return self::$key = (string) $config['app']['secret'];
        }
        $file = dirname(__DIR__) . '/var/app.key';
        if (!is_file($file)) {
            $dir = dirname($file);
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            @file_put_contents($file, bin2hex(random_bytes(32)));
        }
        return self::$key = trim((string) @file_get_contents($file)) ?: 'transit-dev-key';
    }

    public static function sign(array $payload): string
    {
        $payload['exp'] = $payload['exp'] ?? time() + self::TTL;
        $json = Json::encode($payload);
        $mac = hash_hmac('sha256', $json, self::key(), true);
        return Str::b64url($json) . '.' . Str::b64url($mac);
    }

    public static function verify(?string $token): ?array
    {
        if (!$token || !str_contains($token, '.')) {
            return null;
        }
        [$body, $mac] = explode('.', $token, 2);
        $json = Str::b64urlDecode($body);
        $signature = Str::b64urlDecode($mac);
        if ($json === false || $signature === false) {
            return null;
        }
        if (!hash_equals(hash_hmac('sha256', $json, self::key(), true), $signature)) {
            return null;
        }
        $payload = Json::decode($json);
        if (!is_array($payload) || ($payload['exp'] ?? 0) < time()) {
            return null;
        }
        return $payload;
    }

    /** Drop request-scoped state (the worker is long-lived under some SAPIs). */
    public static function reset(): void
    {
        self::$resolved = null;
    }

    /** Resolve the signed-in principal for this request. */
    public static function user(Request $request): ?array
    {
        if (self::$resolved !== null) {
            return self::$resolved ?: null;
        }
        $payload = self::verify($request->cookies[self::COOKIE] ?? null);
        if ($payload === null) {
            self::$resolved = [];
            return null;
        }

        $user = null;
        if (($payload['typ'] ?? '') === 'employee') {
            $row = Db::one(
                'SELECT e.employee_id AS id, e.first_name, e.last_name, e.email, e.status, e.employee_number,
                        r.name AS role, r.role_id
                   FROM employees e JOIN roles r ON r.role_id = e.role_id
                  WHERE e.employee_id = ?',
                [$payload['uid'] ?? 0]
            );
            if ($row && $row['status'] === 'active') {
                $user = $row + ['type' => 'employee', 'name' => $row['first_name'] . ' ' . $row['last_name']];
            }
        } else {
            $row = Db::one(
                'SELECT c.customer_id AS id, c.first_name, c.last_name, c.email, c.status, cat.name AS category
                   FROM customers c JOIN customer_categories cat ON cat.category_id = c.category_id
                  WHERE c.customer_id = ?',
                [$payload['uid'] ?? 0]
            );
            if ($row && in_array($row['status'], ['active', 'pending'], true)) {
                $user = $row + ['type' => 'customer', 'role' => 'customer', 'name' => $row['first_name'] . ' ' . $row['last_name']];
            }
        }

        self::$resolved = $user ?? [];
        if ($user) {
            $request->user = $user;
            $request->role = $user['role'];
        }
        return $user;
    }

    public static function attempt(string $email, string $password): ?array
    {
        $email = strtolower(trim($email));

        $employee = Db::one(
            'SELECT e.*, r.name AS role_name FROM employees e JOIN roles r ON r.role_id = e.role_id WHERE LOWER(e.email) = ?',
            [$email]
        );
        if ($employee && !empty($employee['password_hash']) && password_verify($password, $employee['password_hash'])) {
            if ($employee['status'] !== 'active') {
                throw new ApiException('This account is not active (' . Str::sentence($employee['status']) . ')', 403, 'inactive');
            }
            return [
                'typ' => 'employee',
                'uid' => (int) $employee['employee_id'],
                'role' => $employee['role_name'],
            ];
        }

        $customer = Db::one('SELECT * FROM customers WHERE LOWER(email) = ?', [$email]);
        if ($customer && password_verify($password, (string) $customer['password_hash'])) {
            if (!in_array($customer['status'], ['active', 'pending'], true)) {
                throw new ApiException('This account is suspended', 403, 'inactive');
            }
            Db::update('customers', ['last_login_at' => date('Y-m-d H:i:s')], ['customer_id' => $customer['customer_id']]);
            return ['typ' => 'customer', 'uid' => (int) $customer['customer_id'], 'role' => 'customer'];
        }

        return null;
    }

    public static function require(Request $request): array
    {
        $user = self::user($request);
        if (!$user) {
            throw new ApiException('Please sign in to continue', 401, 'unauthenticated');
        }
        return $user;
    }

    public static function requireWriteRole(string $role, string $table): void
    {
        if (!Registry::can($role, $table, 'write')) {
            throw ApiException::forbidden('Your role (' . $role . ') cannot modify ' . $table);
        }
    }

    public static function csrfToken(string $sessionToken): string
    {
        return Str::b64url(hash_hmac('sha256', 'csrf|' . $sessionToken, self::key(), true));
    }

    public static function audit(?array $user, string $action, ?string $entity = null, mixed $entityId = null, array $details = []): void
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        try {
            Db::insert('audit_log', [
                'actor_type' => $user ? ($user['type'] === 'employee' ? 'employee' : 'customer') : 'system',
                'actor_id' => $user['id'] ?? null,
                'action' => $action,
                'entity' => $entity,
                'entity_id' => $entityId === null ? null : (string) $entityId,
                'details' => $details ? Json::encode($details) : null,
                'ip_address' => $ip,
            ]);
        } catch (\Throwable) {
            // auditing must never break a request
        }
    }
}
