<?php
/**
 * TransitOps — application configuration.
 *
 * Defaults run the “zero-config demo”: SQLite file database in var/, seeded
 * with a realistic Algiers network on first boot.
 *
 * Production (MySQL): copy config.local.php.example → config.local.php and set
 * driver = mysql, or export the TRANSIT_DB_* environment variables.
 */

declare(strict_types=1);

$env = static fn(string $key, ?string $fallback = null): ?string => getenv($key) !== false ? getenv($key) : $fallback;

$config = [
    // 'sqlite' (demo / single-file) or 'mysql' (production, uses transit_db.sql)
    'driver' => $env('TRANSIT_DB_DRIVER', 'sqlite'),

    'sqlite' => [
        'path' => $env('TRANSIT_SQLITE_PATH', __DIR__ . '/var/transit.sqlite'),
    ],

    'mysql' => [
        'host'     => $env('TRANSIT_DB_HOST', '127.0.0.1'),
        'port'     => (int) $env('TRANSIT_DB_PORT', '3306'),
        'database' => $env('TRANSIT_DB_NAME', 'transit_db'),
        'user'     => $env('TRANSIT_DB_USER', 'root'),
        'password' => $env('TRANSIT_DB_PASS', ''),
        'charset'  => 'utf8mb4',
    ],

    'app' => [
        'name'      => 'TransitOps',
        'operator'  => 'ETUSA · Algiers Public Transport',
        'currency'  => $env('TRANSIT_CURRENCY', 'DZD'),
        'timezone'  => $env('TRANSIT_TIMEZONE', 'Africa/Algiers'),
        'locale'    => 'en',
        // auto-create + seed the SQLite database when it is missing
        'auto_provision' => true,
        'demo_mode' => true,
        'page_size' => 25,
    ],
];

// Optional local overrides (never committed).
foreach ([__DIR__ . '/config.local.php', dirname(__DIR__) . '/config.local.php'] as $local) {
    if (is_file($local)) {
        $override = require $local;
        if (is_array($override)) {
            $config = array_replace_recursive($config, $override);
        }
        break;
    }
}

return $config;
