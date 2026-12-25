<?php
/**
 * Seed an existing database with demo data.
 *
 *   node bin/php.mjs db/seed.php
 *
 * Safe to run twice: it refuses to touch a database that already has staff.
 */

declare(strict_types=1);

require __DIR__ . '/../src/App.php';

use Transit\App;
use Transit\Db;
use Transit\Seed;

App::boot();
App::requires(['Support', 'Db', 'Registry', 'Metadata', 'Auth', 'Http', 'Repo', 'Seed']);

$started = microtime(true);
$pdo = Db::pdo();
$result = Seed::run($pdo, (string) Db::config()['app']['currency']);

if (!empty($result['skipped'])) {
    echo "seed skipped: {$result['reason']}\n";
    exit(0);
}

foreach ($result['tables'] as $table => $count) {
    printf("%-24s %5d\n", $table, $count);
}
printf("\nseeded in %.1fs — login with admin@transitops.dz / %s\n", microtime(true) - $started, Seed::PASSWORD);
