<?php

declare(strict_types=1);

namespace Transit;

/**
 * REST API.
 *
 *  POST   /api/auth/login              sign in (employee or customer)
 *  POST   /api/auth/logout
 *  GET    /api/session                 current user + navigation + csrf
 *  GET    /api/tables/{table}          paginated list (?q, ?f[col], ?sort, ?page)
 *  GET    /api/tables/{table}/meta     fields, widgets, relations
 *  GET    /api/tables/{table}/{id}
 *  POST   /api/tables/{table}
 *  PATCH  /api/tables/{table}/{id}
 *  DELETE /api/tables/{table}/{id}
 *  GET    /api/lookup/{table}          searchable option list for relations
 */
final class Api
{
    public static function register(Router $router): void
    {
        // ------------------------------------------------------------- auth
        $router->post('/api/auth/login', static function (Request $request): Response {
            $email = trim((string) $request->input('email', ''));
            $password = (string) $request->input('password', '');
            if ($email === '' || $password === '') {
                throw ApiException::validation(['email' => 'Email and password are required']);
            }
            $payload = Auth::attempt($email, $password);
            if ($payload === null) {
                throw new ApiException('Invalid email or password', 401, 'invalid_credentials');
            }
            $token = Auth::sign($payload);
            $response = Response::json([
                'user' => self::sessionUser($payload),
                'csrf' => Auth::csrfToken($token),
            ]);
            $response->cookie(Auth::COOKIE, $token, [
                'httponly' => true,
                'samesite' => 'Lax',
                'expires' => time() + 60 * 60 * 12,
                'secure' => Env::isHttps(),
            ]);
            Auth::audit(self::sessionUser($payload), 'login', 'employees', $payload['uid']);
            return $response;
        });

        $router->post('/api/auth/logout', static function (Request $request): Response {
            $user = Auth::user($request);
            if ($user) {
                Auth::audit($user, 'logout', null, null);
            }
            $response = Response::json(['ok' => true]);
            return $response->cookie(Auth::COOKIE, '', ['expires' => -1, 'httponly' => true, 'samesite' => 'Lax']);
        });

        $router->get('/api/session', static function (Request $request): Response {
            $user = Auth::user($request);
            $token = $request->cookies[Auth::COOKIE] ?? '';
            return Response::json([
                'user' => $user,
                'csrf' => $user ? Auth::csrfToken($token) : null,
                'nav' => $user ? Metadata::navigation((string) $user['role']) : [],
                'groups' => Registry::GROUPS,
                'app' => self::appInfo(),
            ]);
        });

        // ------------------------------------------------------------ tables
        $router->get('/api/tables', static function (Request $request): Response {
            $user = Auth::require($request);
            return Response::json(['data' => Metadata::navigation((string) $user['role'])]);
        });

        $router->get('/api/tables/{table}/meta', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            return Response::json(['data' => Metadata::table($table, (string) $user['role'])]);
        });

        $router->get('/api/tables/{table}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            $result = Repo::paginate($table, $request);
            $result['meta']['definition'] = Metadata::table($table, (string) $user['role']);
            return Response::json($result);
        });

        $router->get('/api/tables/{table}/{id}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            return Response::json(['data' => Repo::find($table, (string) $params['id'])]);
        });

        $router->post('/api/tables/{table}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            Auth::requireWriteRole((string) $user['role'], $table);
            $created = Repo::create($table, $request->data(), $user);
            return Response::json(['data' => $created], 201);
        });

        $router->add('PATCH', '/api/tables/{table}/{id}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            Auth::requireWriteRole((string) $user['role'], $table);
            $updated = Repo::update($table, (string) $params['id'], $request->data(), $user);
            return Response::json(['data' => $updated]);
        });

        $router->add('PUT', '/api/tables/{table}/{id}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            Auth::requireWriteRole((string) $user['role'], $table);
            $updated = Repo::update($table, (string) $params['id'], $request->data(), $user);
            return Response::json(['data' => $updated]);
        });

        $router->add('DELETE', '/api/tables/{table}/{id}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            $table = self::guardTable((string) $params['table'], (string) $user['role']);
            Auth::requireWriteRole((string) $user['role'], $table);
            Repo::delete($table, (string) $params['id'], $user);
            return Response::json(['ok' => true]);
        });

        // ------------------------------------------------------------ lookup
        $router->get('/api/lookup/{table}', static function (Request $request, array $params): Response {
            Auth::require($request);
            $table = (string) $params['table'];
            if (!isset(Db::meta()[$table])) {
                throw ApiException::notFound('Table');
            }
            $query = trim((string) $request->query('q', ''));
            $limit = (int) $request->query('limit', 25);
            return Response::json(['data' => Repo::options($table, $query, $limit)]);
        });

        // ------------------------------------------------------- global bits
        $router->get('/api/counts', static function (Request $request): Response {
            $user = Auth::require($request);
            $counts = [];
            foreach (Db::rowCounts() as $table => $count) {
                if (Registry::can((string) $user['role'], $table, 'read')) {
                    $counts[$table] = $count;
                }
            }
            return Response::json(['data' => $counts]);
        });

        $router->get('/api/search', static function (Request $request): Response {
            Auth::require($request);
            $query = trim((string) $request->query('q', ''));
            if (mb_strlen($query) < 2) {
                return Response::json(['data' => []]);
            }
            return Response::json(['data' => Search::global($query)]);
        });

        ApiOps::register($router);
    }

    public static function appInfo(): array
    {
        $config = Db::config();
        return [
            'name' => $config['app']['name'] ?? 'TransitOps',
            'operator' => $config['app']['operator'] ?? '',
            'currency' => $config['app']['currency'] ?? 'DZD',
            'timezone' => $config['app']['timezone'] ?? 'UTC',
            'driver' => Db::driver(),
            'version' => '1.0.0',
        ];
    }

    public static function sessionUser(array $payload): array
    {
        if (($payload['typ'] ?? 'employee') === 'employee') {
            $row = Db::one(
                'SELECT e.employee_id AS id, e.first_name, e.last_name, e.email, e.employee_number,
                        r.name AS role, r.role_id, e.status
                   FROM employees e JOIN roles r ON r.role_id = e.role_id WHERE e.employee_id = ?',
                [$payload['uid']]
            );
            if ($row) {
                $row['type'] = 'employee';
                $row['name'] = $row['first_name'] . ' ' . $row['last_name'];
                return $row;
            }
        }
        $row = Db::one(
            'SELECT c.customer_id AS id, c.first_name, c.last_name, c.email, c.status, cat.name AS category
               FROM customers c JOIN customer_categories cat ON cat.category_id = c.category_id
              WHERE c.customer_id = ?',
            [$payload['uid']]
        );
        if ($row) {
            $row['type'] = 'customer';
            $row['role'] = 'customer';
            $row['name'] = $row['first_name'] . ' ' . $row['last_name'];
        }
        return $row ?? ['id' => 0, 'name' => 'Unknown', 'role' => 'guest', 'type' => 'employee'];
    }

    /** Validate the table name and role access, return the (safe) table name. */
    public static function guardTable(string $table, string $role): string
    {
        if (!preg_match('/^[a-z_]+$/', $table) || !isset(Db::meta()[$table])) {
            throw ApiException::notFound('Table');
        }
        if (!Registry::can($role, $table, 'read')) {
            throw ApiException::forbidden('Your role (' . $role . ') cannot access ' . $table);
        }
        return $table;
    }
}

/** Cross-entity search used by the ⌘K palette. */
final class Search
{
    private const TARGETS = [
        'stops' => ['stop_id', ['name', 'code'], 'pin', 'Stop'],
        'routes' => ['route_id', ['short_name', 'long_name'], 'route', 'Route'],
        'vehicles' => ['vehicle_id', ['fleet_number', 'plate_number'], 'bus', 'Vehicle'],
        'customers' => ['customer_id', ['first_name', 'last_name', 'email'], 'user', 'Customer'],
        'employees' => ['employee_id', ['first_name', 'last_name', 'email'], 'users', 'Employee'],
        'orders' => ['order_id', ['order_number'], 'receipt', 'Order'],
        'tickets' => ['ticket_id', ['qr_code'], 'qr', 'Ticket'],
        'smart_cards' => ['card_id', ['card_number'], 'wallet', 'Card'],
        'support_tickets' => ['support_id', ['subject'], 'headset', 'Support'],
        'service_alerts' => ['alert_id', ['title'], 'alert', 'Alert'],
    ];

    public static function global(string $query): array
    {
        $results = [];
        foreach (self::TARGETS as $table => [$pk, $columns, $icon, $label]) {
            if (!isset(Db::meta()[$table])) {
                continue;
            }
            $where = implode(' OR ', array_map(static fn($c) => Db::qi($c) . ' LIKE ?', $columns));
            $params = array_fill(0, count($columns), '%' . $query . '%');
            $rows = Db::all(
                'SELECT ' . Db::qi($pk) . ' AS id, ' . Db::concat($columns) . ' AS title FROM ' . Db::qi($table)
                . ' WHERE ' . $where . ' LIMIT 5',
                $params
            );
            foreach ($rows as $row) {
                $results[] = [
                    'table' => $table,
                    'id' => (string) $row['id'],
                    'title' => (string) $row['title'],
                    'label' => $label,
                    'icon' => $icon,
                ];
            }
        }
        return $results;
    }
}
