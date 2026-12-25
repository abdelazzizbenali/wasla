<?php

declare(strict_types=1);

namespace Transit;

/**
 * Purpose-built endpoints that go beyond generic CRUD: dashboards, maps,
 * timetables, the ticket inspector, wallet top-ups, refunds and support threads.
 */
final class ApiOps
{
    public static function register(Router $router): void
    {
        // ------------------------------------------------------- dashboard
        $router->get('/api/dashboard', static function (Request $request): Response {
            Auth::require($request);
            return Response::json(['data' => self::dashboard()]);
        });

        $router->get('/api/alerts/summary', static function (Request $request): Response {
            Auth::require($request);
            $active = (int) Db::scalar(
                'SELECT COUNT(*) FROM service_alerts WHERE starts_at <= ' . Db::nowExpr()
                . ' AND (ends_at IS NULL OR ends_at >= ' . Db::nowExpr() . ')',
                [],
                0
            );
            $critical = (int) Db::scalar(
                "SELECT COUNT(*) FROM service_alerts WHERE severity IN ('critical','major') AND starts_at <= " . Db::nowExpr()
                . ' AND (ends_at IS NULL OR ends_at >= ' . Db::nowExpr() . ')',
                [],
                0
            );
            return Response::json(['data' => ['active' => $active, 'critical' => $critical]]);
        });

        // ------------------------------------------------------------ maps
        $router->get('/api/map/network', static function (Request $request): Response {
            Auth::require($request);
            return Response::json(['data' => self::network()]);
        });

        $router->get('/api/map/live', static function (Request $request): Response {
            Auth::require($request);
            return Response::json(['data' => self::liveFleet()]);
        });

        // --------------------------------------------------------- network
        $router->get('/api/network/routes/{id}', static function (Request $request, array $params): Response {
            Auth::require($request);
            return Response::json(['data' => self::routeDetail((int) $params['id'])]);
        });

        $router->get('/api/network/stops/{id}', static function (Request $request, array $params): Response {
            Auth::require($request);
            return Response::json(['data' => self::stopDetail((int) $params['id'])]);
        });

        $router->get('/api/network/departures', static function (Request $request): Response {
            Auth::require($request);
            $stopId = (int) $request->query('stop_id', 0);
            return Response::json(['data' => self::departures($stopId)]);
        });

        $router->get('/api/network/timetable', static function (Request $request): Response {
            Auth::require($request);
            $routeId = (int) $request->query('route_id', 0);
            $direction = (int) $request->query('direction', 0);
            $serviceId = (int) $request->query('service_id', 0);
            return Response::json(['data' => self::timetable($routeId, $direction, $serviceId)]);
        });

        // ------------------------------------------------------- operations
        $router->post('/api/operations/validate', static function (Request $request): Response {
            $user = Auth::require($request);
            $result = self::validateTicket($request->data(), $user);
            return Response::json(['data' => $result]);
        });

        $router->post('/api/operations/topup', static function (Request $request): Response {
            $user = Auth::require($request);
            return Response::json(['data' => self::topUp($request->data(), $user)], 201);
        });

        $router->post('/api/operations/orders/{id}/pay', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            return Response::json(['data' => self::payOrder((int) $params['id'], $request->data(), $user)]);
        });

        $router->post('/api/operations/refunds/{id}/decision', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            return Response::json(['data' => self::decideRefund((int) $params['id'], $request->data(), $user)]);
        });

        $router->get('/api/operations/support/{id}', static function (Request $request, array $params): Response {
            Auth::require($request);
            return Response::json(['data' => self::supportThread((int) $params['id'])]);
        });

        $router->post('/api/operations/support/{id}/messages', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            return Response::json(['data' => self::reply((int) $params['id'], $request->data(), $user)], 201);
        });

        $router->add('PATCH', '/api/operations/support/{id}', static function (Request $request, array $params): Response {
            $user = Auth::require($request);
            if (!Registry::can((string) $user['role'], 'support_tickets', 'write')) {
                throw ApiException::forbidden();
            }
            $data = array_intersect_key($request->data(), array_flip(['status', 'priority', 'assigned_to']));
            if ($data) {
                Db::update('support_tickets', $data, ['support_id' => (int) $params['id']]);
                if (($data['status'] ?? '') === 'closed') {
                    Db::update('support_tickets', ['closed_at' => date('Y-m-d H:i:s')], ['support_id' => (int) $params['id']]);
                }
            }
            return Response::json(['data' => self::supportThread((int) $params['id'])]);
        });

        // ---------------------------------------------------------- reports
        $router->get('/api/reports/overview', static function (Request $request): Response {
            Auth::require($request);
            $days = max(7, min(365, (int) $request->query('days', 30)));
            return Response::json(['data' => self::reports($days)]);
        });

        // ------------------------------------------------------- meta/labels
        $router->get('/api/labels', static function (Request $request): Response {
            Auth::require($request);
            $tables = array_keys(Db::meta());
            return Response::json(['data' => $tables]);
        });
    }

    // =================================================================
    // dashboard
    // =================================================================
    public static function dashboard(): array
    {
        $today = date('Y-m-d');
        $config = Db::config();
        $currency = $config['app']['currency'] ?? 'DZD';

        $revenueToday = (float) Db::scalar(
            "SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='succeeded' AND " . Db::dayExpr('paid_at') . ' = ?',
            [$today],
            0
        );
        $revenueYesterday = (float) Db::scalar(
            "SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='succeeded' AND " . Db::dayExpr('paid_at') . ' = ?',
            [date('Y-m-d', strtotime('-1 day'))],
            0
        );
        $revenue30 = (float) Db::scalar(
            "SELECT COALESCE(SUM(amount),0) FROM payments WHERE status='succeeded' AND " . Db::dayExpr('paid_at') . ' >= ?',
            [Db::daysAgo(30)],
            0
        );

        $series = Db::all(
            "SELECT " . Db::dayExpr('paid_at') . ' AS day, COALESCE(SUM(amount),0) AS revenue, COUNT(*) AS payments
               FROM payments WHERE status = \'succeeded\' AND ' . Db::dayExpr('paid_at') . ' >= ?
              GROUP BY ' . Db::dayExpr('paid_at') . ' ORDER BY day',
            [Db::daysAgo(29)]
        );

        $validationsSeries = Db::all(
            'SELECT ' . Db::dayExpr('validated_at') . ' AS day, COUNT(*) AS total
               FROM validations WHERE ' . Db::dayExpr('validated_at') . ' >= ? GROUP BY ' . Db::dayExpr('validated_at') . ' ORDER BY day',
            [Db::daysAgo(29)]
        );

        $fleetStatus = self::groupCount('vehicles', 'status');
        $modeSplit = Db::all(
            'SELECT m.code, m.name, COUNT(v.validation_id) AS total
               FROM validations v
               JOIN vehicles ve ON ve.vehicle_id = v.vehicle_id
               JOIN vehicle_types vt ON vt.type_id = ve.type_id
               JOIN transport_modes m ON m.mode_id = vt.mode_id
              WHERE v.validated_at >= ? AND v.result = \'accepted\'
              GROUP BY m.code, m.name ORDER BY total DESC',
            [Db::daysAgo(30)]
        );
        if (!$modeSplit) {
            $modeSplit = Db::all(
                'SELECT m.code, m.name, COUNT(r.route_id) AS total
                   FROM transport_modes m LEFT JOIN routes r ON r.mode_id = m.mode_id
                  GROUP BY m.code, m.name ORDER BY total DESC'
            );
        }

        $productMix = Db::all(
            'SELECT p.name, p.product_type, COUNT(t.ticket_id) AS tickets, COALESCE(SUM(t.price_paid),0) AS revenue
               FROM fare_products p LEFT JOIN tickets t ON t.product_id = p.product_id
              GROUP BY p.product_id, p.name, p.product_type ORDER BY tickets DESC LIMIT 6'
        );

        $activeAlerts = Db::all(
            "SELECT a.alert_id, a.title, a.severity, a.cause, a.starts_at, a.ends_at, r.short_name AS route_short,
                    m.code AS mode_code
               FROM service_alerts a
               LEFT JOIN routes r ON r.route_id = a.route_id
               LEFT JOIN transport_modes m ON m.mode_id = a.mode_id
              WHERE a.starts_at <= " . Db::nowExpr() . " AND (a.ends_at IS NULL OR a.ends_at >= " . Db::nowExpr() . ")
              ORDER BY CASE a.severity WHEN 'critical' THEN 0 WHEN 'major' THEN 1 WHEN 'minor' THEN 2 ELSE 3 END, a.starts_at DESC
              LIMIT 6"
        );

        $live = self::liveFleet();
        $inService = (int) Db::scalar("SELECT COUNT(*) FROM vehicles WHERE status = 'in_service'", [], 0);
        $delayed = count(array_filter($live['vehicles'], static fn($v) => (int) $v['delay_seconds'] > 90));

        $kpis = [
            'revenue_today' => $revenueToday,
            'revenue_delta' => $revenueYesterday > 0 ? (($revenueToday - $revenueYesterday) / $revenueYesterday) * 100 : null,
            'revenue_30d' => $revenue30,
            'tickets_today' => (int) Db::scalar('SELECT COUNT(*) FROM tickets WHERE ' . Db::dayExpr('created_at') . ' = ?', [$today], 0),
            'validations_today' => (int) Db::scalar('SELECT COUNT(*) FROM validations WHERE ' . Db::dayExpr('validated_at') . ' = ?', [$today], 0),
            'active_alerts' => (int) Db::scalar(
                'SELECT COUNT(*) FROM service_alerts WHERE starts_at <= ' . Db::nowExpr() . ' AND (ends_at IS NULL OR ends_at >= ' . Db::nowExpr() . ')',
                [],
                0
            ),
            'vehicles_in_service' => $inService,
            'vehicles_tracked' => count($live['vehicles']),
            'vehicles_delayed' => $delayed,
            'open_support' => (int) Db::scalar("SELECT COUNT(*) FROM support_tickets WHERE status IN ('open','in_progress','waiting_customer')", [], 0),
            'customers_total' => (int) Db::scalar('SELECT COUNT(*) FROM customers', [], 0),
            'customers_new_7d' => (int) Db::scalar('SELECT COUNT(*) FROM customers WHERE created_at >= ?', [Db::daysAgo(7)], 0),
            'cards_balance' => (float) Db::scalar('SELECT COALESCE(SUM(balance),0) FROM smart_cards', [], 0),
            'open_maintenance' => (int) Db::scalar('SELECT COUNT(*) FROM maintenance_records WHERE finished_at IS NULL', [], 0),
            'currency' => $currency,
        ];

        $upcomingMaintenance = Db::all(
            'SELECT mr.maintenance_id, mr.maintenance_type, mr.started_at, mr.next_due_date, mr.cost,
                    v.fleet_number, vt.name AS vehicle_type
               FROM maintenance_records mr
               JOIN vehicles v ON v.vehicle_id = mr.vehicle_id
               JOIN vehicle_types vt ON vt.type_id = v.type_id
              WHERE mr.finished_at IS NULL OR (mr.next_due_date IS NOT NULL AND mr.next_due_date <= ?)
              ORDER BY mr.finished_at IS NULL DESC, mr.next_due_date ASC LIMIT 6',
            [date('Y-m-d', strtotime('+30 days'))]
        );

        $recentOrders = Db::all(
            'SELECT o.order_id, o.order_number, o.total, o.status, o.channel, o.created_at,
                    ' . Db::concat(['c.first_name', 'c.last_name']) . ' AS customer_name
               FROM orders o LEFT JOIN customers c ON c.customer_id = o.customer_id
              ORDER BY o.created_at DESC LIMIT 6'
        );

        // ridership is attributed to lines through the stops where taps happened
        $topRoutes = Db::all(
            'SELECT r.route_id, r.short_name, r.long_name, r.color, m.code AS mode_code,
                    COUNT(DISTINCT v.validation_id) AS taps
               FROM routes r
               JOIN transport_modes m ON m.mode_id = r.mode_id
               LEFT JOIN route_stops rs ON rs.route_id = r.route_id AND rs.direction_id = 0
               LEFT JOIN validations v ON v.stop_id = rs.stop_id AND v.validated_at >= ? AND v.result = \'accepted\'
              GROUP BY r.route_id, r.short_name, r.long_name, r.color, m.code
              ORDER BY taps DESC LIMIT 5',
            [Db::daysAgo(7)]
        );

        $supportByStatus = self::groupCount('support_tickets', 'status');

        return [
            'kpis' => $kpis,
            'series' => ['revenue' => $series, 'validations' => $validationsSeries],
            'fleet_status' => $fleetStatus,
            'mode_split' => $modeSplit,
            'product_mix' => $productMix,
            'alerts' => $activeAlerts,
            'live' => $live,
            'upcoming_maintenance' => $upcomingMaintenance,
            'recent_orders' => $recentOrders,
            'top_routes' => $topRoutes,
            'support' => $supportByStatus,
            'generated_at' => date('c'),
        ];
    }

    private static function groupCount(string $table, string $column): array
    {
        $rows = Db::all(
            'SELECT ' . Db::qi($column) . ' AS label, COUNT(*) AS total FROM ' . Db::qi($table)
            . ' GROUP BY ' . Db::qi($column) . ' ORDER BY total DESC'
        );
        return array_map(static fn($row) => [
            'label' => (string) ($row['label'] ?? 'unknown'),
            'total' => (int) $row['total'],
        ], $rows);
    }

    // =================================================================
    // maps
    // =================================================================
    public static function network(): array
    {
        $stops = Db::all(
            'SELECT s.stop_id, s.name, s.code, s.stop_type, s.latitude, s.longitude, s.wheelchair_accessible,
                    z.name AS zone,
                    (SELECT GROUP_CONCAT(DISTINCT m.code) FROM route_stops rs
                       JOIN routes r ON r.route_id = rs.route_id
                       JOIN transport_modes m ON m.mode_id = r.mode_id
                      WHERE rs.stop_id = s.stop_id) AS modes
               FROM stops s LEFT JOIN zones z ON z.zone_id = s.zone_id
              WHERE s.is_active = 1'
        );

        $routes = Db::all(
            'SELECT r.route_id, r.short_name, r.long_name, r.color, r.text_color, m.code AS mode
               FROM routes r JOIN transport_modes m ON m.mode_id = r.mode_id WHERE r.is_active = 1
              ORDER BY m.mode_id, r.short_name'
        );

        $routeStops = Db::all(
            'SELECT rs.route_id, rs.direction_id, rs.stop_sequence, s.stop_id, s.name, s.latitude, s.longitude
               FROM route_stops rs JOIN stops s ON s.stop_id = rs.stop_id
              WHERE rs.direction_id = 0 ORDER BY rs.route_id, rs.stop_sequence'
        );

        $grouped = [];
        foreach ($routeStops as $row) {
            $grouped[$row['route_id']][] = [
                'stop_id' => (int) $row['stop_id'],
                'name' => $row['name'],
                'lat' => (float) $row['latitude'],
                'lng' => (float) $row['longitude'],
                'sequence' => (int) $row['stop_sequence'],
            ];
        }
        foreach ($routes as &$route) {
            $route['route_id'] = (int) $route['route_id'];
            $route['stops'] = $grouped[$route['route_id']] ?? [];
        }
        unset($route);

        return [
            'stops' => array_map(static fn($s) => [
                'id' => (int) $s['stop_id'],
                'name' => $s['name'],
                'code' => $s['code'],
                'type' => $s['stop_type'],
                'lat' => (float) $s['latitude'],
                'lng' => (float) $s['longitude'],
                'accessible' => (int) $s['wheelchair_accessible'] === 1,
                'zone' => $s['zone'],
                'modes' => $s['modes'] ? explode(',', (string) $s['modes']) : [],
            ], $stops),
            'routes' => $routes,
            'center' => self::mapCenter($stops),
        ];
    }

    private static function mapCenter(array $stops): array
    {
        if (!$stops) {
            return ['lat' => 36.7538, 'lng' => 3.0588, 'zoom' => 12];
        }
        $lat = array_sum(array_column($stops, 'latitude')) / count($stops);
        $lng = array_sum(array_column($stops, 'longitude')) / count($stops);
        return ['lat' => round((float) $lat, 4), 'lng' => round((float) $lng, 4), 'zoom' => 12];
    }

    public static function liveFleet(): array
    {
        $rows = Db::all(
            'SELECT vp.position_id, vp.latitude, vp.longitude, vp.speed_kmh, vp.occupancy, vp.delay_seconds, vp.recorded_at,
                    v.vehicle_id, v.fleet_number, v.plate_number, vt.name AS vehicle_type, m.code AS mode_code,
                    r.short_name AS route_short, r.color AS route_color, t.headsign, t.trip_id,
                    ' . Db::concat(['e.first_name', 'e.last_name']) . ' AS driver_name
               FROM vehicle_positions vp
               JOIN vehicles v ON v.vehicle_id = vp.vehicle_id
               JOIN vehicle_types vt ON vt.type_id = v.type_id
               JOIN transport_modes m ON m.mode_id = vt.mode_id
               LEFT JOIN trips t ON t.trip_id = vp.trip_id
               LEFT JOIN routes r ON r.route_id = t.route_id
               LEFT JOIN employees e ON e.employee_id = t.driver_id
              WHERE vp.recorded_at >= ?
              ORDER BY vp.recorded_at DESC
              LIMIT 400',
            [Db::daysAgo(2)]
        );

        // keep only the most recent fix per vehicle
        $latest = [];
        foreach ($rows as $row) {
            $id = (int) $row['vehicle_id'];
            if (!isset($latest[$id])) {
                $latest[$id] = [
                    'vehicle_id' => $id,
                    'fleet_number' => $row['fleet_number'],
                    'plate_number' => $row['plate_number'],
                    'vehicle_type' => $row['vehicle_type'],
                    'mode' => $row['mode_code'],
                    'route' => $row['route_short'],
                    'route_color' => $row['route_color'],
                    'headsign' => $row['headsign'],
                    'trip_id' => $row['trip_id'] === null ? null : (int) $row['trip_id'],
                    'driver' => $row['driver_name'],
                    'lat' => (float) $row['latitude'],
                    'lng' => (float) $row['longitude'],
                    'speed' => (float) $row['speed_kmh'],
                    'occupancy' => $row['occupancy'],
                    'delay_seconds' => (int) $row['delay_seconds'],
                    'recorded_at' => $row['recorded_at'],
                ];
            }
        }

        $vehicles = array_values($latest);
        $lat = $vehicles ? array_sum(array_column($vehicles, 'lat')) / count($vehicles) : 36.7538;
        $lng = $vehicles ? array_sum(array_column($vehicles, 'lng')) / count($vehicles) : 3.0588;

        return [
            'vehicles' => $vehicles,
            'center' => ['lat' => round($lat, 4), 'lng' => round($lng, 4)],
            'updated_at' => date('c'),
        ];
    }

    // =================================================================
    // network details
    // =================================================================
    public static function routeDetail(int $routeId): array
    {
        $route = Db::one(
            'SELECT r.*, m.code AS mode_code, m.name AS mode_name
               FROM routes r JOIN transport_modes m ON m.mode_id = r.mode_id WHERE r.route_id = ?',
            [$routeId]
        );
        if (!$route) {
            throw ApiException::notFound('Route');
        }

        $stopsByDirection = [];
        foreach ([0, 1] as $direction) {
            $stopsByDirection[$direction] = Db::all(
                'SELECT rs.stop_sequence, rs.distance_from_start_km, s.stop_id, s.name, s.code, s.latitude, s.longitude,
                        s.wheelchair_accessible, z.name AS zone
                   FROM route_stops rs
                   JOIN stops s ON s.stop_id = rs.stop_id
                   LEFT JOIN zones z ON z.zone_id = s.zone_id
                  WHERE rs.route_id = ? AND rs.direction_id = ?
                  ORDER BY rs.stop_sequence',
                [$routeId, $direction]
            );
        }

        $trips = Db::all(
            'SELECT t.trip_id, t.direction_id, t.headsign, t.service_id, sc.name AS service_name,
                    v.fleet_number, MIN(st.departure_time) AS first_departure, MAX(st.arrival_time) AS last_arrival,
                    COUNT(st.stop_id) AS stop_count
               FROM trips t
               JOIN service_calendars sc ON sc.service_id = t.service_id
               LEFT JOIN vehicles v ON v.vehicle_id = t.vehicle_id
               LEFT JOIN stop_times st ON st.trip_id = t.trip_id
              WHERE t.route_id = ?
              GROUP BY t.trip_id, t.direction_id, t.headsign, t.service_id, sc.name, v.fleet_number
              ORDER BY t.direction_id, first_departure
              LIMIT 200',
            [$routeId]
        );

        $services = Db::all('SELECT service_id, name FROM service_calendars ORDER BY service_id');

        $ridership = Db::all(
            'SELECT ' . Db::dayExpr('v.validated_at') . ' AS day, COUNT(DISTINCT v.validation_id) AS total
               FROM validations v
               JOIN route_stops rs ON rs.stop_id = v.stop_id AND rs.direction_id = 0
              WHERE rs.route_id = ? AND v.validated_at >= ? AND v.result = \'accepted\'
              GROUP BY ' . Db::dayExpr('v.validated_at') . ' ORDER BY day',
            [$routeId, Db::daysAgo(14)]
        );

        return [
            'route' => $route + [
                'route_id' => (int) $route['route_id'],
                'stops' => $stopsByDirection[0],
            ],
            'directions' => $stopsByDirection,
            'trips' => $trips,
            'services' => $services,
            'ridership' => $ridership,
        ];
    }

    public static function stopDetail(int $stopId): array
    {
        $stop = Db::one(
            'SELECT s.*, z.name AS zone_name FROM stops s LEFT JOIN zones z ON z.zone_id = s.zone_id WHERE s.stop_id = ?',
            [$stopId]
        );
        if (!$stop) {
            throw ApiException::notFound('Stop');
        }
        $routes = Db::all(
            'SELECT DISTINCT r.route_id, r.short_name, r.long_name, r.color, r.text_color, m.code AS mode
               FROM route_stops rs JOIN routes r ON r.route_id = rs.route_id
               JOIN transport_modes m ON m.mode_id = r.mode_id
              WHERE rs.stop_id = ? ORDER BY m.code, r.short_name',
            [$stopId]
        );
        $throughput = Db::all(
            'SELECT ' . Db::dayExpr('validated_at') . ' AS day, COUNT(*) AS total
               FROM validations WHERE stop_id = ? AND validated_at >= ? GROUP BY ' . Db::dayExpr('validated_at') . ' ORDER BY day',
            [$stopId, Db::daysAgo(14)]
        );

        return [
            'stop' => $stop + ['stop_id' => (int) $stop['stop_id']],
            'routes' => $routes,
            'departures' => self::departures($stopId),
            'throughput' => $throughput,
        ];
    }

    /** Next departures board for a stop (weekday service resolved in PHP). */
    public static function departures(int $stopId, int $limit = 14): array
    {
        $dow = strtolower(date('l'));
        $today = date('Y-m-d');
        $now = date('H:i:s');

        $rows = Db::all(
            'SELECT st.departure_time, st.arrival_time, st.platform, st.stop_sequence,
                    t.trip_id, t.headsign, t.direction_id,
                    r.route_id, r.short_name, r.long_name, r.color, r.text_color, m.code AS mode,
                    sc.name AS service_name
               FROM stop_times st
               JOIN trips t ON t.trip_id = st.trip_id
               JOIN routes r ON r.route_id = t.route_id
               JOIN transport_modes m ON m.mode_id = r.mode_id
               JOIN service_calendars sc ON sc.service_id = t.service_id
              WHERE st.stop_id = ?
                AND sc.' . Db::qi($dow) . ' = 1
                AND ? BETWEEN sc.start_date AND sc.end_date
              ORDER BY st.departure_time
              LIMIT 400',
            [$stopId, $today]
        );

        $upcoming = [];
        $later = [];
        foreach ($rows as $row) {
            $time = substr((string) $row['departure_time'], 0, 8);
            $minutes = self::minutesUntil($time, $now);
            if ($minutes === null) {
                continue;
            }
            // departures earlier today are already gone → they belong to
            // tomorrow's first service, which is worth showing as a fallback
            $day = 'today';
            if ($minutes < -2) {
                $day = 'tomorrow';
                $minutes += 24 * 60;
            }
            $entry = [
                'route' => $row['short_name'],
                'route_id' => (int) $row['route_id'],
                'long_name' => $row['long_name'],
                'color' => $row['color'],
                'text_color' => $row['text_color'],
                'mode' => $row['mode'],
                'headsign' => $row['headsign'],
                'departure_time' => $time,
                'minutes' => $minutes,
                'day' => $day,
                'platform' => $row['platform'],
                'trip_id' => (int) $row['trip_id'],
            ];
            if ($day === 'today') {
                if (count($upcoming) >= $limit) {
                    continue;
                }
                $upcoming[] = $entry;
            } elseif (count($later) < $limit) {
                $later[] = $entry;
            }
        }
        if (!$upcoming) {
            $upcoming = $later;
        }

        return [
            'stop_id' => $stopId,
            'generated_at' => date('c'),
            'service_day' => $dow,
            'departures' => $upcoming,
            'total_today' => count($rows),
        ];
    }

    private static function minutesUntil(string $time, string $now): ?int
    {
        $parts = explode(':', $time);
        if (count($parts) < 2) {
            return null;
        }
        $target = ((int) $parts[0]) * 60 + (int) $parts[1];
        $currentParts = explode(':', $now);
        $current = ((int) $currentParts[0]) * 60 + (int) $currentParts[1];
        return $target - $current;
    }

    public static function timetable(int $routeId, int $direction, int $serviceId): array
    {
        if ($routeId <= 0) {
            throw ApiException::validation(['route_id' => 'A route is required']);
        }
        $services = Db::all('SELECT service_id, name FROM service_calendars ORDER BY service_id');
        $serviceId = $serviceId ?: (int) ($services[0]['service_id'] ?? 0);

        $stops = Db::all(
            'SELECT rs.stop_sequence, s.stop_id, s.name, s.code
               FROM route_stops rs JOIN stops s ON s.stop_id = rs.stop_id
              WHERE rs.route_id = ? AND rs.direction_id = ? ORDER BY rs.stop_sequence',
            [$routeId, $direction]
        );

        $trips = Db::all(
            'SELECT t.trip_id, t.headsign FROM trips t WHERE t.route_id = ? AND t.direction_id = ? AND t.service_id = ?
              ORDER BY t.trip_id LIMIT 120',
            [$routeId, $direction, $serviceId]
        );

        $times = [];
        if ($trips) {
            $ids = array_column($trips, 'trip_id');
            $in = implode(',', array_fill(0, count($ids), '?'));
            $rows = Db::all(
                'SELECT trip_id, stop_sequence, arrival_time, departure_time FROM stop_times
                  WHERE trip_id IN (' . $in . ') ORDER BY trip_id, stop_sequence',
                $ids
            );
            foreach ($rows as $row) {
                $times[(int) $row['trip_id']][(int) $row['stop_sequence']] = [
                    'arrival' => substr((string) $row['arrival_time'], 0, 5),
                    'departure' => substr((string) $row['departure_time'], 0, 5),
                ];
            }
        }

        return [
            'route_id' => $routeId,
            'direction' => $direction,
            'service_id' => $serviceId,
            'services' => $services,
            'stops' => $stops,
            'trips' => array_map(static fn($trip) => [
                'trip_id' => (int) $trip['trip_id'],
                'headsign' => $trip['headsign'],
                'times' => $times[(int) $trip['trip_id']] ?? [],
            ], $trips),
        ];
    }

    // =================================================================
    // operations
    // =================================================================
    public static function validateTicket(array $data, array $user): array
    {
        $code = trim((string) ($data['qr_code'] ?? $data['ticket_id'] ?? ''));
        if ($code === '') {
            throw ApiException::validation(['qr_code' => 'Scan or type a ticket code']);
        }

        $ticket = Db::one(
            'SELECT t.*, p.name AS product_name, p.validity_minutes
               FROM tickets t JOIN fare_products p ON p.product_id = t.product_id
              WHERE t.qr_code = ? OR t.ticket_id = ? LIMIT 1',
            [$code, (int) $code]
        );
        if (!$ticket) {
            return ['result' => 'rejected', 'reason' => 'not_found', 'message' => 'Unknown ticket code'];
        }

        $now = date('Y-m-d H:i:s');
        $reason = null;
        if (in_array($ticket['status'], ['expired'], true) || ($ticket['valid_until'] && $ticket['valid_until'] < $now)) {
            $reason = 'expired';
        } elseif (in_array($ticket['status'], ['used', 'cancelled', 'refunded'], true)) {
            $reason = $ticket['status'];
        } elseif ($ticket['rides_remaining'] !== null && (int) $ticket['rides_remaining'] <= 0) {
            $reason = 'no_rides_left';
        }

        $validationId = Db::insert('validations', [
            'ticket_id' => $ticket['ticket_id'],
            'stop_id' => $data['stop_id'] ?? null ?: null,
            'vehicle_id' => $data['vehicle_id'] ?? null ?: null,
            'validation_type' => in_array($data['validation_type'] ?? 'entry', ['entry', 'exit', 'inspection'], true)
                ? $data['validation_type'] : 'entry',
            'result' => $reason === null ? 'accepted' : 'rejected',
            'reject_reason' => $reason === null ? null : ucfirst(str_replace('_', ' ', $reason)),
            'validated_at' => $now,
        ]);

        if ($reason === null) {
            // first tap of a single ticket starts its validity window
            if ($ticket['valid_from'] === null && $ticket['valid_until'] === null && !empty($ticket['validity_minutes'])) {
                Db::update('tickets', [
                    'valid_from' => $now,
                    'valid_until' => date('Y-m-d H:i:s', strtotime('+' . (int) $ticket['validity_minutes'] . ' minutes')),
                    'status' => 'active',
                ], ['ticket_id' => $ticket['ticket_id']]);
            } elseif ($ticket['status'] === 'issued') {
                Db::update('tickets', ['status' => 'active'], ['ticket_id' => $ticket['ticket_id']]);
            }
        }

        $fresh = Db::one(
            'SELECT t.*, p.name AS product_name FROM tickets t JOIN fare_products p ON p.product_id = t.product_id
              WHERE t.ticket_id = ?',
            [$ticket['ticket_id']]
        );

        Auth::audit($user, 'validate', 'tickets', $ticket['ticket_id'], ['result' => $reason ?? 'accepted', 'validation_id' => $validationId]);

        return [
            'result' => $reason === null ? 'accepted' : 'rejected',
            'reason' => $reason,
            'message' => $reason === null
                ? 'Valid ticket — enjoy your ride'
                : 'Rejected: ' . str_replace('_', ' ', $reason),
            'validation_id' => $validationId,
            'ticket' => Repo::serializeRow(Db::table('tickets'), $fresh),
        ];
    }

    public static function topUp(array $data, array $user): array
    {
        $cardId = (int) ($data['card_id'] ?? 0);
        $amount = (float) ($data['amount'] ?? 0);
        if ($cardId <= 0 || $amount <= 0) {
            throw ApiException::validation(['amount' => 'A positive amount is required']);
        }
        $card = Db::one('SELECT * FROM smart_cards WHERE card_id = ?', [$cardId]);
        if (!$card) {
            throw ApiException::notFound('Card');
        }
        if (in_array($card['status'], ['blocked', 'lost', 'expired'], true)) {
            throw new ApiException('Card is ' . $card['status'] . ' and cannot be topped up', 409, 'card_inactive');
        }

        return Db::transaction(static function () use ($card, $amount, $data, $user) {
            $balance = round((float) $card['balance'] + $amount, 2);
            $updates = ['balance' => $balance];
            if ($card['status'] === 'inactive') {
                $updates['status'] = 'active';
            }
            Db::update('smart_cards', $updates, ['card_id' => $card['card_id']]);

            $txId = Db::insert('card_transactions', [
                'card_id' => $card['card_id'],
                'tx_type' => 'topup',
                'amount' => $amount,
                'balance_after' => $balance,
                'reference' => $data['reference'] ?? ('TOPUP-' . strtoupper(bin2hex(random_bytes(3)))),
            ]);

            if (!empty($card['customer_id'])) {
                Db::insert('notifications', [
                    'customer_id' => $card['customer_id'],
                    'type' => 'payment',
                    'title' => 'Card topped up',
                    'message' => sprintf('Your card %s was topped up with %s. New balance: %s.',
                        $card['card_number'], number_format($amount, 2), number_format($balance, 2)),
                ]);
            }

            Auth::audit($user, 'topup', 'smart_cards', $card['card_id'], ['amount' => $amount, 'balance' => $balance]);

            return [
                'transaction_id' => $txId,
                'card_id' => (int) $card['card_id'],
                'balance' => $balance,
                'amount' => $amount,
            ];
        });
    }

    public static function payOrder(int $orderId, array $data, array $user): array
    {
        $order = Db::one('SELECT * FROM orders WHERE order_id = ?', [$orderId]);
        if (!$order) {
            throw ApiException::notFound('Order');
        }
        if ($order['status'] === 'paid') {
            throw new ApiException('This order is already paid', 409, 'already_paid');
        }

        $type = in_array($data['payment_type'] ?? 'card', ['card', 'bank_transfer', 'mobile_wallet', 'cash', 'smart_card_balance'], true)
            ? $data['payment_type'] : 'card';

        return Db::transaction(static function () use ($order, $type, $user) {
            $paymentId = Db::insert('payments', [
                'order_id' => $order['order_id'],
                'method_id' => $data['method_id'] ?? null ?: null,
                'payment_type' => $type,
                'amount' => $order['total'],
                'currency_code' => $order['currency_code'],
                'status' => 'succeeded',
                'gateway_reference' => 'GW-' . strtoupper(bin2hex(random_bytes(4))),
                'paid_at' => date('Y-m-d H:i:s'),
            ]);

            Db::update('orders', ['status' => 'paid'], ['order_id' => $order['order_id']]);

            $activated = 0;
            foreach (Db::all('SELECT * FROM tickets WHERE order_id = ?', [$order['order_id']]) as $ticket) {
                $product = Db::one('SELECT * FROM fare_products WHERE product_id = ?', [$ticket['product_id']]);
                $updates = ['status' => 'active'];
                if ($product) {
                    if (!empty($product['validity_days'])) {
                        $updates['valid_from'] = date('Y-m-d H:i:s');
                        $updates['valid_until'] = date('Y-m-d H:i:s', strtotime('+' . (int) $product['validity_days'] . ' days'));
                    }
                    if (!empty($product['validity_minutes']) && $ticket['travel_date']) {
                        $updates['valid_from'] = $ticket['travel_date'] . ' 00:00:00';
                        $updates['valid_until'] = date('Y-m-d H:i:s', strtotime($ticket['travel_date'] . ' +' . (int) $product['validity_minutes'] . ' minutes'));
                    }
                    if (!empty($product['max_rides'])) {
                        $updates['rides_remaining'] = (int) $product['max_rides'];
                    }
                }
                Db::update('tickets', $updates, ['ticket_id' => $ticket['ticket_id']]);
                $activated++;
            }

            if (!empty($order['customer_id'])) {
                Db::insert('notifications', [
                    'customer_id' => $order['customer_id'],
                    'type' => 'ticket',
                    'title' => 'Payment received',
                    'message' => sprintf('Order %s is paid — %d ticket(s) are ready to use.', $order['order_number'], $activated),
                ]);
            }

            Auth::audit($user, 'pay', 'orders', $order['order_id'], ['payment_id' => $paymentId, 'amount' => $order['total']]);

            return [
                'order' => Repo::find('orders', (string) $order['order_id']),
                'payment_id' => $paymentId,
                'tickets_activated' => $activated,
            ];
        });
    }

    public static function decideRefund(int $refundId, array $data, array $user): array
    {
        $status = (string) ($data['status'] ?? '');
        if (!in_array($status, ['requested', 'approved', 'rejected', 'processed'], true)) {
            throw ApiException::validation(['status' => 'Choose approved, rejected or processed']);
        }
        $refund = Db::one('SELECT * FROM refunds WHERE refund_id = ?', [$refundId]);
        if (!$refund) {
            throw ApiException::notFound('Refund');
        }

        return Db::transaction(static function () use ($refund, $status, $user, $data) {
            $updates = ['status' => $status, 'processed_by' => $user['id'] ?? null];
            if (!empty($data['reason'])) {
                $updates['reason'] = $data['reason'];
            }
            Db::update('refunds', $updates, ['refund_id' => $refund['refund_id']]);

            if ($status === 'processed' && !empty($refund['ticket_id'])) {
                Db::update('tickets', ['status' => 'refunded'], ['ticket_id' => $refund['ticket_id']]);
                $payment = Db::one('SELECT * FROM payments WHERE payment_id = ?', [$refund['payment_id']]);
                if ($payment) {
                    $order = Db::one('SELECT * FROM orders WHERE order_id = ?', [$payment['order_id']]);
                    if ($order) {
                        $refunded = (float) Db::scalar(
                            "SELECT COALESCE(SUM(amount),0) FROM refunds WHERE payment_id = ? AND status = 'processed'",
                            [$refund['payment_id']],
                            0
                        );
                        $orderStatus = $refunded >= (float) $order['total'] ? 'refunded' : 'partially_refunded';
                        Db::update('orders', ['status' => $orderStatus], ['order_id' => $order['order_id']]);
                    }
                }
            }

            Auth::audit($user, 'refund_' . $status, 'refunds', $refund['refund_id']);

            return Repo::find('refunds', (string) $refund['refund_id']);
        });
    }

    public static function supportThread(int $supportId): array
    {
        $ticket = Db::one(
            'SELECT s.*, r.short_name AS route_short, r.color AS route_color,
                    ' . Db::concat(['c.first_name', 'c.last_name']) . ' AS customer_name,
                    c.email AS customer_email, c.phone AS customer_phone,
                    ' . Db::concat(['e.first_name', 'e.last_name']) . ' AS assignee_name
               FROM support_tickets s
               LEFT JOIN customers c ON c.customer_id = s.customer_id
               LEFT JOIN routes r ON r.route_id = s.route_id
               LEFT JOIN employees e ON e.employee_id = s.assigned_to
              WHERE s.support_id = ?',
            [$supportId]
        );
        if (!$ticket) {
            throw ApiException::notFound('Support ticket');
        }

        $messages = Db::all(
            'SELECT m.*, ' . Db::concat(['e.first_name', 'e.last_name']) . ' AS employee_name
               FROM support_messages m LEFT JOIN employees e ON e.employee_id = m.employee_id
              WHERE m.support_id = ? ORDER BY m.created_at',
            [$supportId]
        );

        return ['ticket' => $ticket, 'messages' => $messages];
    }

    public static function reply(int $supportId, array $data, array $user): array
    {
        $body = trim((string) ($data['body'] ?? ''));
        if ($body === '') {
            throw ApiException::validation(['body' => 'Write a message first']);
        }
        $ticket = Db::one('SELECT * FROM support_tickets WHERE support_id = ?', [$supportId]);
        if (!$ticket) {
            throw ApiException::notFound('Support ticket');
        }

        $isEmployee = ($user['type'] ?? '') === 'employee';
        Db::insert('support_messages', [
            'support_id' => $supportId,
            'sender_type' => $isEmployee ? 'employee' : 'customer',
            'employee_id' => $isEmployee ? ($user['id'] ?? null) : null,
            'body' => $body,
        ]);

        $status = $ticket['status'];
        if ($isEmployee && in_array($status, ['open'], true)) {
            $status = 'in_progress';
        }
        if ($isEmployee && ($data['status'] ?? '') && in_array($data['status'], ['open', 'in_progress', 'waiting_customer', 'resolved', 'closed'], true)) {
            $status = $data['status'];
        }
        $updates = ['status' => $status];
        if (!$ticket['assigned_to'] && $isEmployee) {
            $updates['assigned_to'] = $user['id'] ?? null;
        }
        Db::update('support_tickets', $updates, ['support_id' => $supportId]);

        if (!empty($ticket['customer_id']) && $isEmployee) {
            Db::insert('notifications', [
                'customer_id' => $ticket['customer_id'],
                'type' => 'support',
                'title' => 'New reply to "' . $ticket['subject'] . '"',
                'message' => $body,
            ]);
        }

        Auth::audit($user, 'support_reply', 'support_tickets', $supportId);
        return self::supportThread($supportId);
    }

    // =================================================================
    // reports
    // =================================================================
    public static function reports(int $days): array
    {
        $from = Db::daysAgo($days - 1);

        $revenue = Db::all(
            "SELECT " . Db::dayExpr('paid_at') . " AS day, COALESCE(SUM(amount),0) AS revenue, COUNT(*) AS payments
               FROM payments WHERE status = 'succeeded' AND " . Db::dayExpr('paid_at') . ' >= ?
              GROUP BY ' . Db::dayExpr('paid_at') . ' ORDER BY day',
            [$from]
        );

        // Revenue by mode: attribute each order to the mode its tickets actually
        // travel on (trip → route → mode), falling back to the origin stop's
        // lines, then to the fare product's nominal mode. Aggregating payments
        // per order keeps a multi-ticket order from being counted several times.
        $paid = Db::all(
            "SELECT p.order_id, COALESCE(SUM(p.amount),0) AS amount
               FROM payments p
              WHERE p.status = 'succeeded' AND " . Db::dayExpr('p.paid_at') . ' >= ?
              GROUP BY p.order_id',
            [$from]
        );
        $modes = Db::all('SELECT mode_id, code, name FROM transport_modes');
        $modeById = [];
        foreach ($modes as $mode) {
            $modeById[(int) $mode['mode_id']] = $mode;
        }
        $orderMode = [];
        if ($paid) {
            $orderIds = array_map(static fn ($row) => (int) $row['order_id'], $paid);
            $in = implode(',', array_fill(0, count($orderIds), '?'));
            $byTrip = Db::all(
                "SELECT t.order_id, r.mode_id, COUNT(*) AS hits
                   FROM tickets t
                   JOIN trips tr ON tr.trip_id = t.trip_id
                   JOIN routes r ON r.route_id = tr.route_id
                  WHERE t.order_id IN ($in)
                  GROUP BY t.order_id, r.mode_id ORDER BY hits DESC",
                $orderIds
            );
            foreach ($byTrip as $row) {
                $orderMode[(int) $row['order_id']] ??= (int) $row['mode_id'];
            }
            $byStop = Db::all(
                "SELECT t.order_id, r.mode_id, COUNT(*) AS hits
                   FROM tickets t
                   JOIN route_stops rs ON rs.stop_id = t.origin_stop_id AND rs.direction_id = 0
                   JOIN routes r ON r.route_id = rs.route_id
                  WHERE t.order_id IN ($in)
                  GROUP BY t.order_id, r.mode_id ORDER BY hits DESC",
                $orderIds
            );
            foreach ($byStop as $row) {
                $orderMode[(int) $row['order_id']] ??= (int) $row['mode_id'];
            }
            $byDest = Db::all(
                "SELECT t.order_id, r.mode_id, COUNT(*) AS hits
                   FROM tickets t
                   JOIN route_stops rs ON rs.stop_id = t.destination_stop_id AND rs.direction_id = 0
                   JOIN routes r ON r.route_id = rs.route_id
                  WHERE t.order_id IN ($in)
                  GROUP BY t.order_id, r.mode_id ORDER BY hits DESC",
                $orderIds
            );
            foreach ($byDest as $row) {
                $orderMode[(int) $row['order_id']] ??= (int) $row['mode_id'];
            }
            $byProduct = Db::all(
                "SELECT t.order_id, fp.mode_id, COUNT(*) AS hits
                   FROM tickets t
                   JOIN fare_products fp ON fp.product_id = t.product_id
                  WHERE t.order_id IN ($in) AND fp.mode_id IS NOT NULL
                  GROUP BY t.order_id, fp.mode_id ORDER BY hits DESC",
                $orderIds
            );
            foreach ($byProduct as $row) {
                $orderMode[(int) $row['order_id']] ??= (int) $row['mode_id'];
            }
        }
        $modeTotals = [];
        foreach ($paid as $row) {
            $mode = $modeById[$orderMode[(int) $row['order_id']] ?? 0] ?? null;
            $code = $mode['code'] ?? 'OTHER';
            $modeTotals[$code] ??= ['code' => $code, 'name' => $mode['name'] ?? 'Network-wide', 'revenue' => 0.0, 'payments' => 0];
            $modeTotals[$code]['revenue'] += (float) $row['amount'];
            $modeTotals[$code]['payments']++;
        }
        usort($modeTotals, static fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        $byMode = array_map(static function (array $row): array {
            $row['revenue'] = round($row['revenue'], 2);
            return $row;
        }, array_values($modeTotals));

        $byRoute = Db::all(
            'SELECT r.short_name, r.long_name, r.color, COUNT(DISTINCT v.validation_id) AS taps
               FROM routes r
               LEFT JOIN route_stops rs ON rs.route_id = r.route_id AND rs.direction_id = 0
               LEFT JOIN validations v ON v.stop_id = rs.stop_id AND v.validated_at >= ? AND v.result = \'accepted\'
              GROUP BY r.route_id, r.short_name, r.long_name, r.color ORDER BY taps DESC LIMIT 8',
            [$from]
        );

        $hours = Db::all(
            'SELECT ' . Db::hourExpr('validated_at') . ' AS hour, COUNT(*) AS total
               FROM validations WHERE validated_at >= ? GROUP BY ' . Db::hourExpr('validated_at') . ' ORDER BY hour',
            [$from]
        );

        $paymentTypes = Db::all(
            "SELECT payment_type, COUNT(*) AS total, COALESCE(SUM(amount),0) AS revenue
               FROM payments WHERE status = 'succeeded' AND " . Db::dayExpr('paid_at') . ' >= ?
              GROUP BY payment_type ORDER BY revenue DESC',
            [$from]
        );

        $byCategory = Db::all(
            'SELECT cc.name, COUNT(c.customer_id) AS customers
               FROM customer_categories cc LEFT JOIN customers c ON c.category_id = cc.category_id
              GROUP BY cc.category_id, cc.name ORDER BY customers DESC'
        );

        $fleetCosts = Db::all(
            'SELECT vt.name AS vehicle_type, COUNT(mr.maintenance_id) AS jobs, COALESCE(SUM(mr.cost),0) AS cost
               FROM vehicle_types vt LEFT JOIN vehicles v ON v.type_id = vt.type_id
               LEFT JOIN maintenance_records mr ON mr.vehicle_id = v.vehicle_id
              GROUP BY vt.type_id, vt.name ORDER BY cost DESC'
        );

        $totals = [
            'revenue' => array_sum(array_map(static fn($r) => (float) $r['revenue'], $revenue)),
            'payments' => array_sum(array_map(static fn($r) => (int) $r['payments'], $revenue)),
            'tickets' => (int) Db::scalar('SELECT COUNT(*) FROM tickets WHERE created_at >= ?', [$from . ' 00:00:00'], 0),
            'validations' => (int) Db::scalar('SELECT COUNT(*) FROM validations WHERE validated_at >= ?', [$from . ' 00:00:00'], 0),
            'refunds' => (float) Db::scalar("SELECT COALESCE(SUM(amount),0) FROM refunds WHERE status = 'processed'", [], 0),
            'maintenance_cost' => (float) Db::scalar('SELECT COALESCE(SUM(cost),0) FROM maintenance_records', [], 0),
            'days' => $days,
            'currency' => Db::config()['app']['currency'] ?? 'DZD',
        ];

        return [
            'totals' => $totals,
            'revenue' => $revenue,
            'by_mode' => $byMode,
            'by_route' => $byRoute,
            'hours' => $hours,
            'payment_types' => $paymentTypes,
            'by_category' => $byCategory,
            'fleet_costs' => $fleetCosts,
        ];
    }
}
