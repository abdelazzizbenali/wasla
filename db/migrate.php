<?php
/**
 * Schema + demo data provisioning.
 *
 *   node bin/php.mjs db/migrate.php            (SQLite: recreate + seed)
 *   node bin/php.mjs db/migrate.php --no-seed  (schema only)
 *
 * For MySQL: create the `transit_db` database first, then run
 *   mysql -u root -p < db/schema.mysql.sql
 * and/or point config.local.php at your server and run this script.
 */

declare(strict_types=1);

require __DIR__ . '/../src/App.php';

use Transit\App;
use Transit\Db;
use Transit\Json;
use Transit\Seed;
use Transit\Sql;

App::boot();
App::requires(['Support', 'Db', 'Registry', 'Metadata', 'Auth', 'Http', 'Repo', 'Seed']);

$args = array_merge($_SERVER['argv'] ?? [], preg_split('/\s+/', (string) getenv('TRANSIT_ARGS')) ?: []);
$seed = !in_array('--no-seed', $args, true);
$driver = Db::driver();
echo "TransitOps · migrate\n";
echo "driver: {$driver}\n";

if ($driver === 'sqlite') {
    $path = Db::config()['sqlite']['path'];
    if (is_file($path)) {
        unlink($path);
        echo "removed existing database: {$path}\n";
    }
    foreach (glob(dirname($path) . '/transit.sqlite-*') ?: [] as $wal) {
        @unlink($wal);
    }
}

// Provision the schema only — the explicit seed step below prints its stats.
$config = Db::config();
$config['app']['auto_provision'] = false;
Db::boot($config);

$started = microtime(true);
$pdo = Db::pdo();

if ($driver === 'mysql') {
    $sqlFile = __DIR__ . '/schema.mysql.sql';
    if (!is_file($sqlFile)) {
        fwrite(STDERR, "missing db/schema.mysql.sql — run node bin/php.mjs db/translate.php\n");
        exit(1);
    }
    $statements = Sql::splitStatements((string) file_get_contents($sqlFile));
    $applied = 0;
    foreach ($statements as $statement) {
        $head = strtoupper(substr(ltrim($statement), 0, 20));
        if (str_starts_with($head, 'DROP DATABASE') || str_starts_with($head, 'CREATE DATABASE') || str_starts_with($head, 'USE ')) {
            continue;
        }
        try {
            $pdo->exec($statement);
            $applied++;
        } catch (Throwable $e) {
            echo "  ! " . substr(str_replace("\n", ' ', $statement), 0, 80) . ' → ' . $e->getMessage() . "\n";
        }
    }
    echo "applied {$applied} statements to MySQL\n";
}

if ($seed) {
    $result = Seed::run($pdo, (string) Db::config()['app']['currency']);
    if (!empty($result['skipped'])) {
        echo "seed skipped: " . $result['reason'] . "\n";
    } else {
        echo "seeded:\n";
        foreach ($result['tables'] as $table => $count) {
            printf("  %-24s %5d\n", $table, $count);
        }
    }
}

Db::reset();
$counts = Db::rowCounts();
$total = array_sum($counts);
printf("\n%d tables · %d rows · %.1fs\n", count($counts), $total, microtime(true) - $started);
echo "demo login: admin@transitops.dz / " . Seed::PASSWORD . "\n";
