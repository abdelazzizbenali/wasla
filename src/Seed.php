<?php

declare(strict_types=1);

namespace Transit;

use PDO;

/**
 * Demo data generator.
 *
 * Builds a believable public-transport operator: an Algiers-inspired multimodal
 * network (metro, tram, buses, commuter train, ferry, cable car), staff, fleet,
 * timetables, customers, a ticket shop with real orders/payments/tickets, smart
 * cards, live vehicle positions, alerts and a support inbox.
 *
 * Everything is generated relative to "today" so the dashboards always look
 * alive. Deterministic: same seed → same data.
 */
final class Seed
{
    public const PASSWORD = 'transit2024';
    private static int $orderSeq = 0;

    public static function run(PDO $pdo, string $currency = 'DZD'): array
    {
        $existing = (int) $pdo->query('SELECT COUNT(*) FROM employees')->fetchColumn();
        if ($existing > 0) {
            return ['skipped' => true, 'reason' => 'employees table already has rows'];
        }

        mt_srand(20260101);
        $stats = ['tables' => []];

        try {
            $pdo->beginTransaction();

            self::network($stats);
            self::calendars($stats);
            self::staff($stats);
            self::fleet($stats);
            self::timetables($stats);
            self::customers($stats, $currency);
            self::fares($stats, $currency);
            self::commerce($stats, $currency);
            self::cards($stats);
            self::operations($stats);
            self::support($stats);
            self::audit($stats);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return $stats;
    }

    // =================================================================
    // helpers
    // =================================================================
    private static function insert(string $table, array $row): int
    {
        return Db::insert($table, $row);
    }

    private static function count(array &$stats, string $table, int $n = 1): void
    {
        $stats['tables'][$table] = ($stats['tables'][$table] ?? 0) + $n;
    }

    private static function pick(array $values): mixed
    {
        return $values[mt_rand(0, count($values) - 1)];
    }

    private static function chance(float $probability): bool
    {
        return mt_rand() / mt_getrandmax() < $probability;
    }

    private static function daysAgo(int $days): string
    {
        return date('Y-m-d', strtotime('-' . $days . ' days'));
    }

    private static function at(int $daysAgo, int $hour, int $minute = 0): string
    {
        return date('Y-m-d H:i:s', strtotime(self::daysAgo($daysAgo)) + $hour * 3600 + $minute * 60);
    }

    // =================================================================
    // network
    // =================================================================
    /** Stop catalogue: code => [name, type, lat, lng, zone, accessible, shelter, machine] */
    private const STOPS = [
        // metro line 1
        'M-PDM' => ['Place des Martyrs', 'station', 36.7850, 3.0620, 1, 1, 1, 1],
        'M-ABJ' => ['Ali Boumendjel', 'station', 36.7802, 3.0608, 1, 1, 1, 0],
        'M-TGP' => ['Tafourah – Grande Poste', 'station', 36.7708, 3.0585, 1, 1, 1, 1],
        'M-KBK' => ['Khélifa Boukhalfa', 'station', 36.7648, 3.0556, 1, 1, 0, 1],
        'M-1MA' => ['1er Mai', 'station', 36.7581, 3.0521, 3, 1, 0, 0],
        'M-AID' => ['Aïssat Idir', 'station', 36.7522, 3.0489, 3, 1, 0, 0],
        'M-HAM' => ['Hamma', 'station', 36.7457, 3.0459, 3, 0, 0, 0],
        'M-JDE' => ['Jardin d\'Essai', 'station', 36.7416, 3.0420, 3, 1, 1, 0],
        'M-ATL' => ['Les Ateliers', 'station', 36.7342, 3.0498, 4, 0, 0, 0],
        'M-HUD' => ['Hussein Dey', 'station', 36.7268, 3.0562, 4, 1, 1, 1],
        'M-BAC' => ['Bachdjerrah', 'station', 36.7186, 3.0702, 4, 0, 1, 0],
        'M-HEB' => ['Haï El Badr', 'terminal', 36.7098, 3.0862, 4, 1, 1, 1],
        'M-EHC' => ['El Harrach Centre', 'terminal', 36.7160, 3.1052, 4, 1, 1, 1],
        // tramway east
        'T-RUI' => ['Ruisseau', 'stop', 36.7580, 3.0700, 1, 1, 1, 1],
        'T-BAN' => ['Les Bananiers', 'stop', 36.7542, 3.0900, 4, 1, 1, 0],
        'T-BEK' => ['Bordj El Kiffan', 'stop', 36.7500, 3.1200, 4, 1, 0, 0],
        'T-UST' => ['USTHB', 'stop', 36.7146, 3.1730, 5, 1, 1, 1],
        'T-BEZ' => ['Bab Ezzouar', 'station', 36.7186, 3.1830, 5, 1, 1, 1],
        'T-DEB' => ['Dar El Beïda', 'stop', 36.7130, 3.2110, 6, 0, 1, 0],
        'T-DER' => ['Dergana', 'terminal', 36.7220, 3.2400, 6, 0, 0, 0],
        // bus 12 — west / centre / south
        'B-AEO' => ['Bab El Oued', 'terminal', 36.7900, 3.0500, 2, 1, 1, 1],
        'B-3HO' => ['Trois Horloges', 'stop', 36.7848, 3.0552, 2, 0, 0, 0],
        'B-POA' => ['Port d\'Alger', 'stop', 36.7800, 3.0640, 1, 1, 1, 0],
        'B-KOU' => ['Kouba Centre', 'stop', 36.7270, 3.0730, 3, 1, 1, 1],
        'B-USE' => ['Université de Kouba', 'stop', 36.7222, 3.0800, 3, 1, 0, 0],
        // bus 65 — coastal west
        'B-ABN' => ['Aïn Benian', 'terminal', 36.8020, 3.0300, 2, 1, 1, 1],
        'B-CHE' => ['Chéraga', 'stop', 36.7905, 3.0120, 2, 0, 1, 0],
        'B-GUY' => ['Guyotville', 'stop', 36.7950, 3.0250, 2, 0, 0, 0],
        // commuter train
        'R-AGH' => ['Agha', 'station', 36.7690, 3.0690, 1, 1, 1, 1],
        'R-ELH' => ['El Harrach Gare', 'station', 36.7182, 3.1048, 4, 1, 1, 1],
        'R-ROU' => ['Rouiba', 'station', 36.7380, 3.2800, 6, 1, 1, 1],
        'R-REG' => ['Réghaïa', 'terminal', 36.7402, 3.3400, 6, 0, 1, 0],
        // ferry
        'F-PDA' => ['Port d\'Alger (Ferry)', 'port', 36.7745, 3.0680, 1, 1, 1, 1],
        'F-TAM' => ['Tamentfoust', 'port', 36.8092, 3.2350, 6, 0, 1, 0],
        // cable car
        'C-JDE' => ['Jardin d\'Essai (Cable)', 'station', 36.7480, 3.0392, 3, 1, 1, 0],
        'C-NDA' => ['Notre-Dame d\'Afrique', 'terminal', 36.7905, 3.0345, 2, 0, 0, 0],
    ];

    private static function network(array &$stats): void
    {
        $icons = ['BUS' => 'bus', 'TRAM' => 'tram', 'METRO' => 'metro', 'TRAIN' => 'train', 'FERRY' => 'ferry', 'CABLE' => 'cable'];
        foreach ($icons as $code => $icon) {
            Db::run('UPDATE transport_modes SET icon = ? WHERE code = ?', [$icon, $code]);
        }

        $zones = [
            'Alger Centre',
            'Bab El Oued · Ouest',
            'Kouba · Sud',
            'El Harrach · Est',
            'Bab Ezzouar · Aéroport',
            'Périphérie',
        ];
        foreach ($zones as $index => $name) {
            self::insert('zones', ['name' => $name, 'description' => 'Fare zone ' . ($index + 1)]);
            self::count($stats, 'zones');
        }

        $ids = [];
        foreach (self::STOPS as $code => [$name, $type, $lat, $lng, $zone, $accessible, $shelter, $machine]) {
            $ids[$code] = self::insert('stops', [
                'code' => $code,
                'name' => $name,
                'stop_type' => $type,
                'zone_id' => $zone,
                'latitude' => $lat,
                'longitude' => $lng,
                'address' => $name . ', Alger',
                'wheelchair_accessible' => $accessible,
                'has_shelter' => $shelter,
                'has_ticket_machine' => $machine,
                'is_active' => 1,
            ]);
            self::count($stats, 'stops');
        }
        $GLOBALS['seed_stops'] = $ids;

        // platforms on the busiest interchange
        self::insert('stops', [
            'code' => 'M-TGP-P1', 'name' => 'Grande Poste — Quai 1', 'stop_type' => 'stop',
            'parent_stop_id' => $ids['M-TGP'], 'zone_id' => 1,
            'latitude' => 36.7709, 'longitude' => 3.0587, 'has_shelter' => 1, 'is_active' => 1,
        ]);
        self::count($stats, 'stops');

        $routes = [
            ['METRO', 'M1', 'Métro Ligne 1 — Place des Martyrs ↔ El Harrach Centre', '#0EA5A4', [
                'M-PDM' => 0.0, 'M-ABJ' => 0.9, 'M-TGP' => 1.7, 'M-KBK' => 2.6, 'M-1MA' => 3.7,
                'M-AID' => 4.5, 'M-HAM' => 5.5, 'M-JDE' => 6.3, 'M-ATL' => 7.4, 'M-HUD' => 8.5,
                'M-BAC' => 9.9, 'M-HEB' => 11.2, 'M-EHC' => 12.4,
            ], 34],
            ['TRAM', 'T1', 'Tramway Est — Ruisseau ↔ Dergana', '#E4572E', [
                'T-RUI' => 0.0, 'T-BAN' => 2.4, 'T-BEK' => 5.6, 'T-UST' => 11.8,
                'T-BEZ' => 13.1, 'T-DEB' => 16.4, 'T-DER' => 19.6,
            ], 26],
            ['BUS', '12', 'Bus 12 — Bab El Oued ↔ Université de Kouba', '#3D5AFE', [
                'B-AEO' => 0.0, 'B-3HO' => 1.1, 'B-POA' => 2.3, 'M-TGP' => 3.1, 'M-KBK' => 4.0,
                'T-RUI' => 5.4, 'B-KOU' => 8.2, 'B-USE' => 9.6,
            ], 18],
            ['BUS', '65', 'Bus 65 — Aïn Benian ↔ Grande Poste', '#7C4DFF', [
                'B-ABN' => 0.0, 'B-CHE' => 3.4, 'B-GUY' => 5.2, 'B-AEO' => 7.6, 'B-3HO' => 8.7, 'M-TGP' => 9.6,
            ], 20],
            ['TRAIN', 'R1', 'Train de banlieue — Agha ↔ Réghaïa', '#F59E0B', [
                'R-AGH' => 0.0, 'M-HUD' => 3.2, 'R-ELH' => 4.4, 'T-BEZ' => 11.0, 'R-ROU' => 20.4, 'R-REG' => 25.8,
            ], 62],
            ['FERRY', 'F1', 'Navette maritime — Port d\'Alger ↔ Tamentfoust', '#0EA5E9', [
                'F-PDA' => 0.0, 'F-TAM' => 14.2,
            ], 22],
            ['CABLE', 'C1', 'Téléphérique — Jardin d\'Essai ↔ Notre-Dame d\'Afrique', '#E11D48', [
                'C-JDE' => 0.0, 'C-NDA' => 4.6,
            ], 12],
        ];

        $GLOBALS['seed_routes'] = [];
        foreach ($routes as [$modeCode, $shortName, $longName, $color, $stopDistances, $speed]) {
            $modeId = (int) Db::scalar('SELECT mode_id FROM transport_modes WHERE code = ?', [$modeCode], 1);
            $routeId = self::insert('routes', [
                'mode_id' => $modeId,
                'short_name' => $shortName,
                'long_name' => $longName,
                'color' => $color,
                'text_color' => '#FFFFFF',
                'description' => $longName,
                'is_active' => 1,
            ]);
            self::count($stats, 'routes');

            $ordered = array_keys($stopDistances);
            foreach ([0, 1] as $direction) {
                $sequence = $direction === 0 ? $ordered : array_reverse($ordered);
                $total = max(array_values($stopDistances));
                foreach ($sequence as $index => $code) {
                    $distance = $direction === 0 ? $stopDistances[$code] : $total - $stopDistances[$code];
                    self::insert('route_stops', [
                        'route_id' => $routeId,
                        'direction_id' => $direction,
                        'stop_sequence' => $index + 1,
                        'stop_id' => $ids[$code],
                        'distance_from_start_km' => round($distance, 3),
                    ]);
                    self::count($stats, 'route_stops');
                }
            }

            $GLOBALS['seed_routes'][$shortName] = [
                'id' => $routeId,
                'mode' => $modeCode,
                'color' => $color,
                'stops' => $ordered,
                'distances' => $stopDistances,
                'speed' => $speed,
            ];
        }
    }

    private static function calendars(array &$stats): void
    {
        $start = date('Y-m-d', strtotime('-1 year'));
        $end = date('Y-m-d', strtotime('+2 years'));

        $definitions = [
            ['Weekdays', [1, 1, 1, 1, 1, 0, 0]],
            ['Weekend', [0, 0, 0, 0, 0, 1, 1]],
            ['Daily', [1, 1, 1, 1, 1, 1, 1]],
            ['School days', [1, 1, 1, 1, 1, 1, 0]],
        ];
        $keys = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];
        $GLOBALS['seed_services'] = [];
        foreach ($definitions as [$name, $days]) {
            $row = ['name' => $name, 'start_date' => $start, 'end_date' => $end];
            foreach ($keys as $index => $key) {
                $row[$key] = $days[$index];
            }
            $id = self::insert('service_calendars', $row);
            $GLOBALS['seed_services'][$name] = $id;
            self::count($stats, 'service_calendars');
        }

        $exceptions = [
            [date('Y-m-d', strtotime('+12 days')), 'removed', 'Weekdays'],
            [date('Y-m-d', strtotime('+13 days')), 'added', 'Weekend'],
            [date('Y-m-d', strtotime('-20 days')), 'removed', 'Weekdays'],
            [date('Y-m-d', strtotime('+40 days')), 'removed', 'School days'],
        ];
        foreach ($exceptions as [$date, $type, $service]) {
            self::insert('service_exceptions', [
                'service_id' => $GLOBALS['seed_services'][$service],
                'exception_date' => $date,
                'exception_type' => $type,
            ]);
            self::count($stats, 'service_exceptions');
        }
    }

    // =================================================================
    // staff
    // =================================================================
    private const FIRST_NAMES = [
        'Amine', 'Yacine', 'Nadia', 'Sofiane', 'Karim', 'Lila', 'Rachid', 'Samira', 'Mourad', 'Fatima',
        'Hocine', 'Sara', 'Djamel', 'Nabil', 'Imane', 'Toufik', 'Yasmina', 'Walid', 'Meriem', 'Adel',
        'Kenza', 'Bilal', 'Rym', 'Anis', 'Hafida', 'Zinedine', 'Assia', 'Farid', 'Nesrine', 'Islam',
    ];
    private const LAST_NAMES = [
        'Belkacem', 'Bouchareb', 'Hamdi', 'Zerrouki', 'Bensalem', 'Meziane', 'Belhadj', 'Ait Ali',
        'Cherif', 'Boudiaf', 'Amrani', 'Kaci', 'Ould Ali', 'Merabet', 'Saidi', 'Benali', 'Bouzid',
        'Haddad', 'Benkhelifa', 'Slimani', 'Taleb', 'Djelloul', 'Hassani', 'Ghezali', 'Mokrani',
    ];

    private static function staff(array &$stats): void
    {
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT);
        $roleIds = [];
        foreach (Db::all('SELECT role_id, name FROM roles') as $row) {
            $roleIds[$row['name']] = (int) $row['role_id'];
        }

        $people = [
            // email local part, first, last, role, phone, license, hire offset
            ['admin', 'Amine', 'Belkacem', 'admin', '0550 12 34 56', null, 1900],
            ['dispatch', 'Nadia', 'Hamdi', 'dispatcher', '0550 23 45 67', null, 1450],
            ['support', 'Lila', 'Meziane', 'support_agent', '0550 34 56 78', null, 980],
            ['fleet', 'Mourad', 'Cherif', 'mechanic', '0550 45 67 89', null, 1620],
            ['inspect', 'Karim', 'Bensalem', 'controller', '0550 56 78 90', null, 730],
            ['driver1', 'Sofiane', 'Zerrouki', 'driver', '0551 11 22 33', 'DZ-884211', 1240],
            ['driver2', 'Rachid', 'Belhadj', 'driver', '0551 22 33 44', 'DZ-771023', 2100],
            ['driver3', 'Hocine', 'Amrani', 'driver', '0551 33 44 55', 'DZ-662118', 640],
            ['driver4', 'Toufik', 'Benali', 'driver', '0551 44 55 66', 'DZ-559871', 380],
            ['driver5', 'Djamel', 'Ould Ali', 'driver', '0551 55 66 77', 'DZ-441287', 880],
            ['driver6', 'Farid', 'Slimani', 'driver', '0551 66 77 88', 'DZ-330177', 1500],
        ];

        $GLOBALS['seed_employees'] = [];
        $counter = 1000;
        foreach ($people as [$local, $first, $last, $role, $phone, $license, $hireDaysAgo]) {
            $counter++;
            $id = self::insert('employees', [
                'role_id' => $roleIds[$role],
                'employee_number' => 'EMP-' . $counter,
                'first_name' => $first,
                'last_name' => $last,
                'email' => $local . '@transitops.dz',
                'phone' => $phone,
                'password_hash' => $hash,
                'license_number' => $license,
                'license_expiry' => $license ? date('Y-m-d', strtotime('+' . mt_rand(20, 700) . ' days')) : null,
                'hire_date' => self::daysAgo($hireDaysAgo),
                'status' => 'active',
            ]);
            self::count($stats, 'employees');
            $GLOBALS['seed_employees'][] = ['id' => $id, 'role' => $role, 'name' => $first . ' ' . $last];
        }

        // extra crew so tables and dropdowns feel populated
        $roles = ['driver', 'driver', 'driver', 'driver', 'controller', 'support_agent', 'mechanic', 'dispatcher'];
        foreach ($roles as $role) {
            $first = self::pick(self::FIRST_NAMES);
            $last = self::pick(self::LAST_NAMES);
            $counter++;
            self::insert('employees', [
                'role_id' => $roleIds[$role],
                'employee_number' => 'EMP-' . $counter,
                'first_name' => $first,
                'last_name' => $last,
                'email' => strtolower($first . '.' . $last) . $counter . '@transitops.dz',
                'phone' => '05' . mt_rand(10, 99) . ' ' . mt_rand(100, 999) . ' ' . mt_rand(100, 999),
                'password_hash' => null,
                'license_number' => $role === 'driver' ? 'DZ-' . mt_rand(100000, 999999) : null,
                'license_expiry' => $role === 'driver' ? date('Y-m-d', strtotime('+' . mt_rand(10, 900) . ' days')) : null,
                'hire_date' => self::daysAgo(mt_rand(30, 2200)),
                'status' => self::pick(['active', 'active', 'active', 'active', 'on_leave']),
            ]);
            self::count($stats, 'employees');
        }
    }

    // =================================================================
    // fleet
    // =================================================================
    private static function fleet(array &$stats): void
    {
        $types = [
            ['METRO', 'Métro Alstom Metropolis', 'Alstom', 'Metropolis', 108, 350, 'electric', 8],
            ['TRAM', 'Citadis 402', 'Alstom', 'Citadis 402', 100, 302, 'electric', 6],
            ['BUS', 'Bus articulé 18 m', 'Mercedes-Benz', 'Citaro G', 45, 105, 'diesel', 10],
            ['BUS', 'Bus standard 12 m', 'Iveco', 'Urbanway 12', 32, 68, 'gas', 8],
            ['BUS', 'Minibus 8 m', 'Isuzu', 'Novo', 22, 24, 'diesel', 4],
            ['TRAIN', 'Autorail Coradia', 'Alstom', 'Coradia Polyvalent', 140, 150, 'electric', 3],
            ['FERRY', 'Navette maritime 150 pax', 'Chantier Naval', 'SM-150', 120, 30, 'diesel', 2],
            ['CABLE', 'Cabine téléphérique 15 pax', 'Poma', 'Vanoise', 15, 0, 'electric', 4],
        ];

        $GLOBALS['seed_types'] = [];
        $typeIds = [];
        foreach ($types as [$mode, $name, $maker, $model, $seats, $standing, $energy, $count]) {
            $modeId = (int) Db::scalar('SELECT mode_id FROM transport_modes WHERE code = ?', [$mode], 1);
            $id = self::insert('vehicle_types', [
                'mode_id' => $modeId,
                'name' => $name,
                'manufacturer' => $maker,
                'model' => $model,
                'seats' => $seats,
                'standing_places' => $standing,
                'energy' => $energy,
            ]);
            self::count($stats, 'vehicle_types');
            $GLOBALS['seed_types'][] = ['id' => $id, 'name' => $name, 'mode' => $mode, 'count' => $count, 'typeIndex' => count($GLOBALS['seed_types'])];
            $typeIds[$name] = ['id' => $id, 'mode' => $mode];
        }

        $GLOBALS['seed_vehicles'] = [];
        $fleetNo = 100;
        foreach ($GLOBALS['seed_types'] as $type) {
            for ($i = 0; $i < $type['count']; $i++) {
                $fleetNo += 7;
                $status = self::chance(0.08) ? self::pick(['maintenance', 'out_of_service']) : 'in_service';
                if (self::chance(0.03)) {
                    $status = 'retired';
                }
                $id = self::insert('vehicles', [
                    'type_id' => $type['id'],
                    'fleet_number' => sprintf('%s-%03d', substr($type['mode'], 0, 3), $fleetNo),
                    'plate_number' => 'DZ-' . mt_rand(10000, 99999) . '-' . mt_rand(100, 199),
                    'acquisition_date' => self::daysAgo(mt_rand(200, 3200)),
                    'wheelchair_accessible' => self::chance(0.75) ? 1 : 0,
                    'has_wifi' => self::chance(0.55) ? 1 : 0,
                    'has_air_conditioning' => self::chance(0.7) ? 1 : 0,
                    'status' => $status,
                    'odometer_km' => mt_rand(4000, 480000),
                ]);
                self::count($stats, 'vehicles');
                $GLOBALS['seed_vehicles'][] = [
                    'id' => $id,
                    'mode' => $type['mode'],
                    'type_id' => $type['id'],
                    'status' => $status,
                    'fleet' => sprintf('%s-%03d', substr($type['mode'], 0, 3), $fleetNo),
                ];
            }
        }

        // maintenance history
        $mechanics = array_values(array_filter($GLOBALS['seed_employees'], static fn($e) => $e['role'] === 'mechanic'));
        $types = ['preventive', 'corrective', 'inspection', 'cleaning'];
        foreach ($GLOBALS['seed_vehicles'] as $vehicle) {
            $jobs = mt_rand(1, 3);
            for ($i = 0; $i < $jobs; $i++) {
                $start = self::at(mt_rand(1, 160), mt_rand(7, 17), mt_rand(0, 59));
                $open = self::chance(0.18);
                self::insert('maintenance_records', [
                    'vehicle_id' => $vehicle['id'],
                    'performed_by' => $mechanics ? self::pick($mechanics)['id'] : null,
                    'maintenance_type' => self::pick($types),
                    'description' => self::pick([
                        'Remplacement des plaquettes de frein',
                        'Vidange et filtres',
                        'Contrôle technique périodique',
                        'Réparation climatisation',
                        'Nettoyage complet intérieur',
                        'Remplacement essuie-glaces et éclairage',
                        'Diagnostic électronique embarqué',
                    ]),
                    'cost' => mt_rand(1200, 48000),
                    'started_at' => $start,
                    'finished_at' => $open ? null : date('Y-m-d H:i:s', strtotime($start) + mt_rand(3600, 72 * 3600)),
                    'next_due_date' => date('Y-m-d', strtotime($start) + mt_rand(80, 220) * 86400),
                ]);
                self::count($stats, 'maintenance_records');
            }
        }
    }

    // =================================================================
    // timetables
    // =================================================================
    private static function timetables(array &$stats): void
    {
        $drivers = array_values(array_filter($GLOBALS['seed_employees'], static fn($e) => $e['role'] === 'driver'));
        $vehiclesByMode = [];
        foreach ($GLOBALS['seed_vehicles'] as $vehicle) {
            if ($vehicle['status'] === 'in_service') {
                $vehiclesByMode[$vehicle['mode']][] = $vehicle;
            }
        }

        $GLOBALS['seed_trips'] = [];
        foreach ($GLOBALS['seed_routes'] as $shortName => $route) {
            $stopCodes = $route['stops'];
            $distances = $route['distances'];
            $totalKm = max($distances);
            $speed = $route['speed'];

            // cumulative minutes from start of trip
            $travelMinutes = [];
            foreach ($stopCodes as $code) {
                $travelMinutes[$code] = (int) round(($distances[$code] / $speed) * 60);
            }

            $services = match ($route['mode']) {
                'BUS' => [['Weekdays', 15, 5, 23, 0], ['Weekend', 30, 6, 22, 0]],
                'METRO' => [['Weekdays', 8, 5, 23, 0], ['Weekend', 12, 6, 23, 0]],
                'TRAM' => [['Weekdays', 10, 5, 23, 0], ['Weekend', 15, 6, 23, 0]],
                'TRAIN' => [['Weekdays', 45, 5, 21, 0], ['Weekend', 90, 7, 20, 0]],
                'FERRY' => [['Daily', 120, 7, 20, 0]],
                'CABLE' => [['Daily', 20, 8, 21, 0]],
                default => [['Daily', 30, 6, 22, 0]],
            };

            foreach ($services as [$serviceName, $headway, $startHour, $endHour, $startMinute]) {
                $serviceId = $GLOBALS['seed_services'][$serviceName];
                foreach ([0, 1] as $direction) {
                    $sequence = $direction === 0 ? $stopCodes : array_reverse($stopCodes);
                    $tripMinutes = [];
                    foreach ($sequence as $code) {
                        $tripMinutes[$code] = $travelMinutes[$code];
                    }
                    if ($direction === 1) {
                        $max = max($tripMinutes);
                        foreach ($tripMinutes as $code => $value) {
                            $tripMinutes[$code] = $max - $value;
                        }
                    }

                    for ($minutes = $startHour * 60 + $startMinute; $minutes <= $endHour * 60; $minutes += $headway) {
                        $destinationCode = end($sequence);
                        $headsign = self::STOPS[$destinationCode][0];
                        $pool = $vehiclesByMode[$route['mode']] ?? [];
                        $vehicleId = $pool ? self::pick($pool)['id'] : null;
                        $driver = in_array($route['mode'], ['BUS', 'METRO', 'TRAM', 'TRAIN'], true) && $drivers
                            ? self::pick($drivers)['id'] : null;

                        $tripId = self::insert('trips', [
                            'route_id' => $route['id'],
                            'service_id' => $serviceId,
                            'direction_id' => $direction,
                            'headsign' => $headsign,
                            'vehicle_id' => $vehicleId,
                            'driver_id' => $driver,
                            'wheelchair_accessible' => self::chance(0.8) ? 1 : 0,
                            'bikes_allowed' => in_array($route['mode'], ['TRAIN', 'FERRY'], true) ? 1 : 0,
                            'is_reservable' => in_array($route['mode'], ['TRAIN', 'FERRY', 'CABLE'], true) ? 1 : 0,
                        ]);
                        self::count($stats, 'trips');

                        foreach ($sequence as $index => $code) {
                            $offset = $tripMinutes[$code];
                            $arrival = $minutes + $offset;
                            $departure = $arrival + ($index === 0 ? 0 : 0);
                            $dwell = ($index === count($sequence) - 1) ? 0 : 1;
                            self::insert('stop_times', [
                                'trip_id' => $tripId,
                                'stop_sequence' => $index + 1,
                                'stop_id' => $GLOBALS['seed_stops'][$code],
                                'arrival_time' => self::clock($arrival),
                                'departure_time' => self::clock($departure + $dwell),
                                'platform' => $route['mode'] === 'TRAIN' ? (string) mt_rand(1, 3) : null,
                            ]);
                            self::count($stats, 'stop_times');
                        }

                        $GLOBALS['seed_trips'][] = [
                            'id' => $tripId,
                            'route' => $shortName,
                            'mode' => $route['mode'],
                            'direction' => $direction,
                            'vehicle_id' => $vehicleId,
                            'departure' => self::clock($minutes),
                            'stops' => $sequence,
                        ];
                    }
                }
            }
        }
    }

    /** Minutes past midnight → HH:MM:SS (keeps 24h+ values, as GTFS does). */
    private static function clock(int $minutes): string
    {
        $minutes = max(0, $minutes);
        $hours = intdiv($minutes, 60);
        $mins = $minutes % 60;
        return sprintf('%02d:%02d:00', $hours, $mins);
    }

    // =================================================================
    // customers
    // =================================================================
    private static function customers(array &$stats, string $currency): void
    {
        $hash = password_hash(self::PASSWORD, PASSWORD_BCRYPT);
        $categories = Db::all('SELECT category_id, name FROM customer_categories');
        $languages = ['fr', 'ar', 'en'];

        $GLOBALS['seed_customers'] = [];
        for ($i = 0; $i < 64; $i++) {
            $first = self::pick(self::FIRST_NAMES);
            $last = self::pick(self::LAST_NAMES);
            $category = self::pick($categories);
            $status = self::chance(0.86) ? 'active' : self::pick(['pending', 'suspended', 'closed']);
            $createdDaysAgo = mt_rand(0, 200);

            $id = self::insert('customers', [
                'category_id' => (int) $category['category_id'],
                'email' => strtolower($first . '.' . $last) . $i . '@mail.dz',
                'password_hash' => $hash,
                'first_name' => $first,
                'last_name' => $last,
                'phone' => '05' . mt_rand(10, 99) . ' ' . mt_rand(100, 999) . ' ' . mt_rand(100, 999),
                'birth_date' => date('Y-m-d', strtotime('-' . mt_rand(6000, 22000) . ' days')),
                'preferred_language' => self::pick($languages),
                'accepts_marketing' => self::chance(0.4) ? 1 : 0,
                'status' => $status,
                'email_verified_at' => $status === 'active' ? self::at($createdDaysAgo, mt_rand(8, 20)) : null,
                'category_verified_at' => $category['name'] !== 'Adult' && $status === 'active'
                    ? self::at($createdDaysAgo, mt_rand(9, 18)) : null,
                'last_login_at' => self::at(mt_rand(0, 25), mt_rand(6, 22)),
                'created_at' => self::at($createdDaysAgo, mt_rand(6, 23)),
            ]);
            self::count($stats, 'customers');
            $GLOBALS['seed_customers'][] = ['id' => $id, 'name' => $first . ' ' . $last, 'status' => $status];

            if (self::chance(0.7)) {
                self::insert('customer_addresses', [
                    'customer_id' => $id,
                    'label' => self::pick(['Home', 'Work', 'Parents']),
                    'street' => mt_rand(1, 120) . ' ' . self::pick(['Rue Didouche Mourad', 'Boulevard Zirout Youcef', 'Rue Larbi Ben M\'hidi', 'Avenue Pasteur', 'Rue Hassiba Ben Bouali']),
                    'city' => self::pick(['Alger Centre', 'Bab El Oued', 'Kouba', 'El Harrach', 'Bab Ezzouar', 'Hydra']),
                    'postal_code' => '16' . mt_rand(100, 999),
                    'country' => 'Algérie',
                    'is_default' => 1,
                ]);
                self::count($stats, 'customer_addresses');
            }

            if (self::chance(0.55)) {
                $type = self::pick(['card', 'card', 'mobile_wallet', 'bank_transfer']);
                self::insert('payment_methods', [
                    'customer_id' => $id,
                    'method_type' => $type,
                    'provider' => $type === 'card' ? self::pick(['CIB', 'Visa', 'Mastercard']) : self::pick(['BaridiMob', 'BNA', 'CPA']),
                    'provider_token' => 'tok_' . bin2hex(random_bytes(6)),
                    'last4' => $type === 'card' ? (string) mt_rand(1000, 9999) : null,
                    'expiry_month' => $type === 'card' ? mt_rand(1, 12) : null,
                    'expiry_year' => $type === 'card' ? mt_rand(2027, 2031) : null,
                    'is_default' => 1,
                ]);
                self::count($stats, 'payment_methods');
            }

            if (self::chance(0.5)) {
                $route = self::pick(Db::all('SELECT route_id FROM routes'))['route_id'];
                self::insert('favorites', ['customer_id' => $id, 'route_id' => $route]);
                self::count($stats, 'favorites');
            }

            if (self::chance(0.3)) {
                $stop = self::pick(array_values($GLOBALS['seed_stops']));
                self::insert('favorites', ['customer_id' => $id, 'stop_id' => $stop]);
                self::count($stats, 'favorites');
            }

            if (self::chance(0.45)) {
                self::insert('notifications', [
                    'customer_id' => $id,
                    'type' => self::pick(['alert', 'promo', 'account', 'ticket']),
                    'title' => self::pick(['Service disruption on M1', 'Welcome to TransitOps', 'Your monthly pass renews soon', 'New tram timetable']),
                    'message' => self::pick([
                        'Metro line 1 is running with a 10 minute delay due to maintenance works.',
                        'Your subscription renews automatically on the 1st. Update your payment method if needed.',
                        'Night service extended on weekends for the summer season.',
                        'Thanks for travelling with us — rate your last trip in the app.',
                    ]),
                    'is_read' => self::chance(0.4) ? 1 : 0,
                    'created_at' => self::at(mt_rand(0, 30), mt_rand(7, 21)),
                ]);
                self::count($stats, 'notifications');
            }
        }
    }

    // =================================================================
    // fares
    // =================================================================
    private static function fares(array &$stats, string $currency): void
    {
        $prices = [
            'SINGLE' => [50, 90, null],
            'RETURN' => [90, null, 1],
            'MULTI10' => [400, null, 365],
            'DAY' => [150, null, 1],
            'WEEK' => [800, null, 7],
            'MONTH' => [2500, null, 30],
            'YEAR' => [25000, null, 365],
        ];
        foreach ($prices as $code => [$price]) {
            Db::run(
                'UPDATE fare_products SET base_price = ?, is_zone_based = ?, is_active = 1 WHERE code = ?',
                [$price, in_array($code, ['SINGLE', 'RETURN', 'MULTI10'], true) ? 1 : 0, $code]
            );
        }

        // zone-based single fare matrix
        $singleId = (int) Db::scalar("SELECT product_id FROM fare_products WHERE code = 'SINGLE'", [], 1);
        $zones = array_map(static fn($z) => (int) $z['zone_id'], Db::all('SELECT zone_id FROM zones ORDER BY zone_id'));
        foreach ($zones as $from) {
            foreach ($zones as $to) {
                $hops = abs($from - $to);
                self::insert('zone_fares', [
                    'product_id' => $singleId,
                    'origin_zone_id' => $from,
                    'destination_zone_id' => $to,
                    'price' => 50 + $hops * 25,
                ]);
                self::count($stats, 'zone_fares');
            }
        }

        $promos = [
            ['SUMMER26', 'Summer promotion — 20% off all passes', 'percent', 20, self::at(20, 0), self::at(-40, 23, 59), 500],
            ['STUDENT10', 'Student discount code', 'percent', 10, self::at(60, 0), self::at(-120, 23, 59), 2000],
            ['WELCOME50', 'Welcome offer: 50 DZD off your first order', 'fixed', 50, self::at(90, 0), self::at(-60, 23, 59), null],
        ];
        foreach ($promos as [$code, $description, $type, $value, $from, $until, $maxUses]) {
            self::insert('promotions', [
                'code' => $code,
                'description' => $description,
                'discount_type' => $type,
                'discount_value' => $value,
                'valid_from' => $from,
                'valid_until' => $until,
                'max_uses' => $maxUses,
                'used_count' => mt_rand(0, 120),
                'is_active' => 1,
            ]);
            self::count($stats, 'promotions');
        }
    }

    // =================================================================
    // orders / tickets / payments
    // =================================================================
    private static function commerce(array &$stats, string $currency): void
    {
        $products = Db::all('SELECT * FROM fare_products');
        $productById = [];
        foreach ($products as $product) {
            $productById[(int) $product['product_id']] = $product;
        }
        $stops = array_values($GLOBALS['seed_stops']);
        $activeCustomers = array_values(array_filter($GLOBALS['seed_customers'], static fn($c) => $c['status'] === 'active'));
        $trips = $GLOBALS['seed_trips'];

        for ($i = 0; $i < 150; $i++) {
            $daysAgo = (int) floor(pow(mt_rand(0, 100) / 100, 1.5) * 45);
            $createdAt = self::at($daysAgo, mt_rand(6, 22), mt_rand(0, 59));
            $customer = self::chance(0.82) ? self::pick($activeCustomers) : null;
            $status = self::chance(0.8) ? 'paid' : self::pick(['pending', 'cancelled', 'failed', 'refunded']);
            if ($daysAgo >= 40 && self::chance(0.3)) {
                $status = 'paid';
            }

            $lines = [];
            $subtotal = 0.0;
            $lineCount = mt_rand(1, 3);
            for ($j = 0; $j < $lineCount; $j++) {
                $product = $productById[self::pick(array_keys($productById))];
                $quantity = 1;
                if (in_array($product['product_type'], ['single', 'return'], true) && self::chance(0.3)) {
                    $quantity = mt_rand(2, 4);
                }
                $price = (float) $product['base_price'];
                $subtotal += $price * $quantity;
                $lines[] = ['product' => $product, 'quantity' => $quantity, 'price' => $price];
            }

            $promo = null;
            $discount = 0.0;
            if (self::chance(0.18)) {
                $promo = self::pick(Db::all('SELECT * FROM promotions WHERE is_active = 1') ?: [null]);
                if ($promo) {
                    $discount = $promo['discount_type'] === 'percent'
                        ? round($subtotal * ((float) $promo['discount_value'] / 100), 2)
                        : (float) $promo['discount_value'];
                    $discount = min($discount, $subtotal);
                }
            }

            self::$orderSeq++;
            $orderId = self::insert('orders', [
                'order_number' => sprintf('ORD-%s-%04d', date('Y'), self::$orderSeq),
                'customer_id' => $customer['id'] ?? null,
                'guest_email' => $customer === null ? 'guest' . self::$orderSeq . '@mail.dz' : null,
                'promo_id' => $promo['promo_id'] ?? null,
                'currency_code' => $currency,
                'subtotal' => round($subtotal, 2),
                'discount_total' => $discount,
                'total' => round($subtotal - $discount, 2),
                'status' => $status,
                'channel' => self::pick(['web', 'mobile_app', 'mobile_app', 'kiosk', 'counter']),
                'created_at' => $createdAt,
            ]);
            self::count($stats, 'orders');

            $ticketIds = [];
            foreach ($lines as $line) {
                for ($q = 0; $q < $line['quantity']; $q++) {
                    $product = $line['product'];
                    $ticketStatus = match ($status) {
                        'paid' => self::pick(['active', 'active', 'used', 'expired', 'issued']),
                        'refunded' => 'refunded',
                        'cancelled', 'failed' => 'cancelled',
                        default => 'issued',
                    };
                    $validFrom = null;
                    $validUntil = null;
                    $rides = null;
                    if ($status === 'paid' && $product['validity_days']) {
                        $validFrom = date('Y-m-d H:i:s', strtotime($createdAt) + mt_rand(60, 7200));
                        $validUntil = date('Y-m-d H:i:s', strtotime($validFrom) + (int) $product['validity_days'] * 86400);
                    }
                    if ($status === 'paid' && $product['max_rides']) {
                        $rides = max(1, (int) $product['max_rides'] - mt_rand(0, 3));
                    }
                    $isReserved = in_array($product['product_type'], ['single', 'return'], true) && self::chance(0.25);
                    $trip = $isReserved ? self::pick($trips) : null;

                    $ticketId = self::insert('tickets', [
                        'order_id' => $orderId,
                        'product_id' => $product['product_id'],
                        'customer_id' => $customer['id'] ?? null,
                        'card_id' => null,
                        'qr_code' => Str::uuid(),
                        'origin_stop_id' => self::chance(0.6) ? self::pick($stops) : null,
                        'destination_stop_id' => self::chance(0.5) ? self::pick($stops) : null,
                        'trip_id' => $trip['id'] ?? null,
                        'seat_number' => $trip && self::chance(0.8) ? (string) mt_rand(1, 60) . self::pick(['A', 'B', 'C', 'D']) : null,
                        'travel_date' => $trip ? date('Y-m-d', strtotime($createdAt) + mt_rand(0, 3) * 86400) : null,
                        'valid_from' => $validFrom,
                        'valid_until' => $validUntil,
                        'rides_remaining' => $rides,
                        'price_paid' => $line['price'],
                        'status' => $ticketStatus,
                        'created_at' => $createdAt,
                    ]);
                    self::count($stats, 'tickets');
                    $ticketIds[] = $ticketId;
                }
            }

            if (in_array($status, ['paid', 'refunded'], true)) {
                $paidAt = date('Y-m-d H:i:s', strtotime($createdAt) + mt_rand(30, 900));
                $paymentId = self::insert('payments', [
                    'order_id' => $orderId,
                    'method_id' => null,
                    'payment_type' => self::pick(['card', 'card', 'mobile_wallet', 'cash', 'smart_card_balance', 'bank_transfer']),
                    'amount' => round($subtotal - $discount, 2),
                    'currency_code' => $currency,
                    'status' => 'succeeded',
                    'gateway_reference' => 'GW-' . strtoupper(bin2hex(random_bytes(4))),
                    'paid_at' => $paidAt,
                    'created_at' => $createdAt,
                ]);
                self::count($stats, 'payments');

                if ($status === 'refunded' && $ticketIds) {
                    self::insert('refunds', [
                        'payment_id' => $paymentId,
                        'ticket_id' => $ticketIds[0],
                        'amount' => round($subtotal - $discount, 2),
                        'reason' => self::pick(['Trip cancelled by the operator', 'Duplicate purchase', 'Customer request']),
                        'status' => self::pick(['requested', 'approved', 'processed']),
                        'processed_by' => self::pick($GLOBALS['seed_employees'])['id'],
                        'created_at' => date('Y-m-d H:i:s', strtotime($paidAt) + 3600),
                    ]);
                    self::count($stats, 'refunds');
                }
            } elseif ($status === 'failed') {
                self::insert('payments', [
                    'order_id' => $orderId,
                    'payment_type' => 'card',
                    'amount' => round($subtotal - $discount, 2),
                    'currency_code' => $currency,
                    'status' => 'failed',
                    'gateway_reference' => 'GW-' . strtoupper(bin2hex(random_bytes(4))),
                    'created_at' => $createdAt,
                ]);
                self::count($stats, 'payments');
            }
        }

        // a few pending refunds on recent payments, for the workflow UI
        $recentPayments = Db::all("SELECT * FROM payments WHERE status = 'succeeded' ORDER BY payment_id DESC LIMIT 3");
        foreach ($recentPayments as $index => $payment) {
            $ticket = Db::one('SELECT * FROM tickets WHERE order_id = ? LIMIT 1', [$payment['order_id']]);
            self::insert('refunds', [
                'payment_id' => $payment['payment_id'],
                'ticket_id' => $ticket['ticket_id'] ?? null,
                'amount' => round((float) $payment['amount'] * 0.5, 2),
                'reason' => $index === 0 ? 'Train cancelled — passenger requested refund' : 'Wrong fare product purchased',
                'status' => 'requested',
                'created_at' => date('Y-m-d H:i:s', strtotime('-1 day') + $index * 3600),
            ]);
            self::count($stats, 'refunds');
        }
    }

    // =================================================================
    // smart cards
    // =================================================================
    private static function cards(array &$stats): void
    {
        $customers = array_values(array_filter($GLOBALS['seed_customers'], static fn($c) => $c['status'] === 'active'));
        $GLOBALS['seed_cards'] = [];

        for ($i = 0; $i < 42; $i++) {
            $customer = self::pick($customers);
            $balance = round(mt_rand(0, 60) * 50 + mt_rand(0, 99) / 100, 2);
            $status = self::chance(0.85) ? 'active' : self::pick(['inactive', 'blocked', 'lost']);
            $issued = self::at(mt_rand(20, 700), mt_rand(8, 18));
            $cardId = self::insert('smart_cards', [
                'customer_id' => $customer['id'],
                'card_number' => 'DZ' . mt_rand(10000000, 99999999),
                'balance' => $balance,
                'status' => $status,
                'issued_at' => $issued,
                'expires_at' => date('Y-m-d', strtotime($issued) + 5 * 365 * 86400),
            ]);
            self::count($stats, 'smart_cards');
            $GLOBALS['seed_cards'][] = ['id' => $cardId, 'balance' => $balance, 'customer_id' => $customer['id']];

            // ledger: a couple of top-ups and fares, walking the balance backwards
            $running = $balance;
            $entries = [];
            $moments = mt_rand(3, 6);
            for ($m = 0; $m < $moments; $m++) {
                $daysAgo = mt_rand(0, 35);
                if (self::chance(0.55)) {
                    $amount = self::pick([500, 1000, 1000, 2000, 5000]);
                    $entries[] = ['type' => 'topup', 'amount' => $amount, 'daysAgo' => $daysAgo, 'reference' => 'KIOSK-' . mt_rand(1000, 9999)];
                } else {
                    $amount = self::pick([50, 50, 90, 150]);
                    $entries[] = ['type' => 'fare', 'amount' => -$amount, 'daysAgo' => $daysAgo, 'reference' => 'STOP-' . mt_rand(100, 999)];
                }
            }
            usort($entries, static fn($a, $b) => $b['daysAgo'] <=> $a['daysAgo']);
            foreach ($entries as $entry) {
                $running = max(0, round($running + $entry['amount'], 2));
                self::insert('card_transactions', [
                    'card_id' => $cardId,
                    'tx_type' => $entry['type'],
                    'amount' => $entry['amount'],
                    'balance_after' => $running,
                    'reference' => $entry['reference'],
                    'created_at' => self::at($entry['daysAgo'], mt_rand(7, 21), mt_rand(0, 59)),
                ]);
                self::count($stats, 'card_transactions');
            }
        }

        // subscriptions
        $passes = Db::all("SELECT * FROM fare_products WHERE product_type IN ('month_pass','week_pass','year_pass')");
        $methods = Db::all('SELECT method_id, customer_id FROM payment_methods');
        for ($i = 0; $i < 26; $i++) {
            $customer = self::pick($customers);
            $product = self::pick($passes);
            $start = self::daysAgo(mt_rand(0, 300));
            self::insert('subscriptions', [
                'customer_id' => $customer['id'],
                'product_id' => $product['product_id'],
                'method_id' => $methods ? self::pick($methods)['method_id'] : null,
                'start_date' => $start,
                'next_renewal_date' => date('Y-m-d', strtotime($start . ' +1 month')),
                'status' => self::chance(0.82) ? 'active' : self::pick(['paused', 'cancelled', 'expired']),
                'created_at' => $start . ' 09:00:00',
            ]);
            self::count($stats, 'subscriptions');
        }
    }

    // =================================================================
    // validations / alerts / positions
    // =================================================================
    private static function operations(array &$stats): void
    {
        $validVehicles = array_values(array_filter($GLOBALS['seed_vehicles'], static fn($v) => $v['status'] === 'in_service'));
        $stops = array_values($GLOBALS['seed_stops']);

        // tap validations over the last 14 days
        $random = Db::driver() === 'mysql' ? 'RAND()' : 'RANDOM()';
        $candidates = Db::all(
            "SELECT ticket_id, status, rides_remaining FROM tickets WHERE status IN ('active','used','issued')
              ORDER BY " . $random . ' LIMIT 260'
        );

        foreach ($candidates as $index => $ticket) {
            $taps = mt_rand(1, 3);
            for ($t = 0; $t < $taps; $t++) {
                $daysAgo = mt_rand(0, 13);
                $hour = mt_rand(6, 22);
                if ($daysAgo === 0) {
                    // never seed a tap in the future — "last scans" must read as history
                    $currentHour = (int) date('G');
                    if ($currentHour < 6) {
                        $daysAgo = 1;
                    } else {
                        $hour = mt_rand(6, $currentHour);
                    }
                }
                $rejected = self::chance(0.06);
                self::insert('validations', [
                    'ticket_id' => $ticket['ticket_id'],
                    'stop_id' => self::pick($stops),
                    'vehicle_id' => self::pick($validVehicles)['id'],
                    'validation_type' => self::chance(0.9) ? 'entry' : 'inspection',
                    'result' => $rejected ? 'rejected' : 'accepted',
                    'reject_reason' => $rejected ? self::pick(['Expired ticket', 'Already validated', 'Not valid on this line']) : null,
                    'validated_at' => self::at($daysAgo, $hour, mt_rand(0, 59)),
                ]);
                self::count($stats, 'validations');
            }
        }

        // service alerts
        $alerts = [
            ['METRO', 'M1', 'critical', 'maintenance', 'Metro line 1 — reduced service between 1er Mai and Hussein Dey',
                'Track maintenance works require single-track operation. Trains every 15 minutes instead of 8.', -2, 6],
            ['TRAM', 'T1', 'major', 'technical', 'Tramway — signal failure at Bab Ezzouar',
                'Technical teams are on site. Expect delays up to 20 minutes on both directions.', -1, 3],
            ['BUS', '12', 'minor', 'event', 'Bus 12 — detour around Grande Poste',
                'Road closed for a cultural event. Stops "Grande Poste" and "Ruisseau" are relocated 150m away.', -1, 2],
            ['FERRY', 'F1', 'info', 'weather', 'Ferry — possible cancellation in case of strong wind',
                'Weather warning for the bay of Algiers. Check the app before travelling.', 0, 1],
            ['TRAIN', 'R1', 'major', 'strike', 'Commuter train — reduced timetable on Friday',
                'A staff meeting will reduce the number of departures in the afternoon.', 2, 4],
            ['CABLE', 'C1', 'info', 'maintenance', 'Cable car — annual safety inspection',
                'The cable car is closed all day for the yearly inspection.', 8, 9],
        ];
        $dispatcher = array_values(array_filter($GLOBALS['seed_employees'], static fn($e) => $e['role'] === 'dispatcher'))[0]['id'] ?? null;
        foreach ($alerts as [$mode, $route, $severity, $cause, $title, $description, $startOffset, $endOffset]) {
            $modeId = (int) Db::scalar('SELECT mode_id FROM transport_modes WHERE code = ?', [$mode], 1);
            self::insert('service_alerts', [
                'mode_id' => $modeId,
                'route_id' => $GLOBALS['seed_routes'][$route]['id'] ?? null,
                'stop_id' => null,
                'severity' => $severity,
                'cause' => $cause,
                'title' => $title,
                'description' => $description,
                'starts_at' => date('Y-m-d H:i:s', strtotime(($startOffset >= 0 ? '+' : '') . $startOffset . ' days')),
                'ends_at' => date('Y-m-d H:i:s', strtotime(($endOffset >= 0 ? '+' : '') . $endOffset . ' days')),
                'created_by' => $dispatcher,
            ]);
            self::count($stats, 'service_alerts');
        }

        // live positions: 18 vehicles, a fix every 4 minutes for the last 40 minutes
        $liveVehicles = array_slice($validVehicles, 0, 18);
        $now = time();
        foreach ($liveVehicles as $vehicle) {
            $tripPool = array_values(array_filter($GLOBALS['seed_trips'], static fn($t) => $t['vehicle_id'] === $vehicle['id']));
            $trip = $tripPool ? $tripPool[0] : self::pick($GLOBALS['seed_trips']);
            $route = $GLOBALS['seed_routes'][$trip['route']];
            $points = array_map(static fn($code) => self::STOPS[$code], $route['stops']);

            $lat = $points[0][2];
            $lng = $points[0][3];
            $delay = self::chance(0.75) ? mt_rand(0, 60) : mt_rand(120, 600);
            for ($f = 9; $f >= 0; $f--) {
                $progress = (9 - $f) / 9;
                $segments = count($points) - 1;
                $pos = $progress * $segments;
                $from = $points[(int) floor($pos)];
                $to = $points[min((int) ceil($pos), count($points) - 1)];
                $fraction = $pos - floor($pos);
                $lat = $from[2] + ($to[2] - $from[2]) * $fraction;
                $lng = $from[3] + ($to[3] - $from[3]) * $fraction;

                self::insert('vehicle_positions', [
                    'vehicle_id' => $vehicle['id'],
                    'trip_id' => $trip['id'],
                    'latitude' => round($lat + (mt_rand(-300, 300) / 100000), 6),
                    'longitude' => round($lng + (mt_rand(-300, 300) / 100000), 6),
                    'speed_kmh' => self::pick([0, 12.5, 24.0, 31.5, 42.0, 55.5, 63.0]),
                    'occupancy' => self::pick(['empty', 'many_seats', 'few_seats', 'few_seats', 'standing_only', 'full']),
                    'delay_seconds' => $delay + mt_rand(-30, 30),
                    'recorded_at' => date('Y-m-d H:i:s', $now - $f * 240),
                ]);
                self::count($stats, 'vehicle_positions');
            }
        }
    }

    // =================================================================
    // support & lost property
    // =================================================================
    private static function support(array &$stats): void
    {
        $agents = array_values(array_filter($GLOBALS['seed_employees'], static fn($e) => $e['role'] === 'support_agent'));
        $customers = array_values(array_filter($GLOBALS['seed_customers'], static fn($c) => $c['status'] === 'active'));

        $threads = [
            ['complaint', 'Overcrowded metro at 1er Mai every morning', 'high', 'in_progress',
                'Every morning around 8am the metro arriving at 1er Mai is completely full. I have been unable to board twice this week.'],
            ['refund', 'Refund request for cancelled tram trip', 'normal', 'open',
                'My tram was cancelled at Bab Ezzouar yesterday and I had to take a taxi. I would like a refund for the ticket.'],
            ['suggestion', 'Add a night bus between Grande Poste and Bab Ezzouar', 'low', 'open',
                'Many students finish late. A night line would be very useful on weekends.'],
            ['technical', 'QR code not recognised by the validator', 'high', 'waiting_customer',
                'I bought a ticket on the app but the validator at Hussein Dey rejects it. I attach the ticket number.'],
            ['account', 'Cannot change my password', 'normal', 'resolved',
                'The reset email never arrives. Can you check my account?'],
            ['complaint', 'Bus 65 skipped my stop', 'normal', 'open',
                'The 7:15 bus on Monday did not stop at Chéraga even though there were passengers waiting.'],
            ['refund', 'Double charge on my smart card top-up', 'urgent', 'in_progress',
                'I topped up 2000 DZD at the kiosk but my bank shows two transactions.'],
            ['suggestion', 'Real-time display at Kouba Centre', 'low', 'closed',
                'It would be great to have a screen with the next departures at Kouba Centre.'],
            ['complaint', 'Air conditioning not working on bus 12', 'normal', 'resolved',
                'Very warm inside the articulated bus yesterday afternoon.'],
            ['technical', 'Smart card blocked after top-up', 'high', 'open',
                'My card shows blocked after I topped it up at the machine at Grande Poste.'],
        ];

        foreach ($threads as $index => [$category, $subject, $priority, $status, $body]) {
            $customer = self::pick($customers);
            $agent = $agents ? self::pick($agents) : null;
            $created = self::at(mt_rand(0, 25), mt_rand(7, 20), mt_rand(0, 59));
            $supportId = self::insert('support_tickets', [
                'customer_id' => $customer['id'],
                'contact_email' => null,
                'category' => $category,
                'subject' => $subject,
                'route_id' => self::chance(0.5) ? self::pick(array_values($GLOBALS['seed_routes']))['id'] : null,
                'related_ticket_id' => null,
                'priority' => $priority,
                'status' => $status,
                'assigned_to' => in_array($status, ['open'], true) ? null : ($agent['id'] ?? null),
                'created_at' => $created,
                'closed_at' => in_array($status, ['resolved', 'closed'], true) ? date('Y-m-d H:i:s', strtotime($created) + mt_rand(3600, 86400)) : null,
            ]);
            self::count($stats, 'support_tickets');

            self::insert('support_messages', [
                'support_id' => $supportId,
                'sender_type' => 'customer',
                'employee_id' => null,
                'body' => $body,
                'created_at' => $created,
            ]);
            self::count($stats, 'support_messages');

            if ($status !== 'open' && $agent) {
                self::insert('support_messages', [
                    'support_id' => $supportId,
                    'sender_type' => 'employee',
                    'employee_id' => $agent['id'],
                    'body' => self::pick([
                        'Thank you for your message — our operations team is looking into it.',
                        'We have forwarded your report to the line manager. We will keep you updated.',
                        'We are sorry for the inconvenience. A refund has been initiated.',
                        'Could you please confirm the date and time of the trip so we can check the validator logs?',
                    ]),
                    'created_at' => date('Y-m-d H:i:s', strtotime($created) + mt_rand(600, 7200)),
                ]);
                self::count($stats, 'support_messages');
            }
        }

        $items = [
            ['Black leather backpack with a laptop', 'found', 'Lost & found office — Grande Poste', 4],
            ['Set of keys with a blue keyring', 'found', 'Lost & found office — El Harrach', 9],
            ['Children\'s red jacket, size 8', 'claimed', 'Lost & found office — Grande Poste', 14],
            ['Wireless earbuds in a white case', 'found', 'Depot — Bab Ezzouar', 2],
            ['Folder with university documents', 'found', 'Lost & found office — Kouba', 6],
            ['Umbrella, transparent', 'disposed', 'Depot — Bab El Oued', 40],
        ];
        foreach ($items as [$description, $status, $location, $daysAgo]) {
            self::insert('lost_items', [
                'description' => $description,
                'found_vehicle_id' => self::chance(0.5) ? self::pick($GLOBALS['seed_vehicles'])['id'] : null,
                'found_stop_id' => self::pick(array_values($GLOBALS['seed_stops'])),
                'found_at' => self::at($daysAgo, mt_rand(7, 22)),
                'stored_location' => $location,
                'status' => $status,
                'claimed_by_customer_id' => $status === 'claimed' ? self::pick($customers)['id'] : null,
                'claimed_at' => $status === 'claimed' ? self::at($daysAgo - 2, 12) : null,
            ]);
            self::count($stats, 'lost_items');
        }
    }

    private static function audit(array &$stats): void
    {
        $admin = array_values(array_filter($GLOBALS['seed_employees'], static fn($e) => $e['role'] === 'admin'))[0] ?? null;
        $actions = [
            ['login', 'employees'],
            ['update', 'routes'],
            ['create', 'service_alerts'],
            ['delete', 'support_messages'],
            ['validate', 'tickets'],
            ['update', 'fare_products'],
        ];
        foreach ($actions as [$action, $entity]) {
            self::insert('audit_log', [
                'actor_type' => 'employee',
                'actor_id' => $admin['id'] ?? 1,
                'action' => $action,
                'entity' => $entity,
                'entity_id' => (string) mt_rand(1, 40),
                'details' => Json::encode(['source' => 'seed', 'ip' => '10.0.0.' . mt_rand(2, 250)]),
                'ip_address' => '10.0.0.' . mt_rand(2, 250),
                'created_at' => self::at(mt_rand(0, 10), mt_rand(8, 19)),
            ]);
            self::count($stats, 'audit_log');
        }
    }
}
