<?php
/**
 * TransitOps front controller.
 *
 * Point your web server (or `php -S`) document root here.
 */

declare(strict_types=1);

require __DIR__ . '/../src/App.php';

Transit\App::run();
