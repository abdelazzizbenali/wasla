<?php

declare(strict_types=1);

namespace Transit;

use Throwable;

/**
 * Application bootstrap: configuration, error handling, routing, SPA shell.
 */
final class App
{
    public static array $config = [];

    public static function boot(): void
    {
        self::requires([
            'Support', 'Db', 'Registry', 'Metadata', 'Auth', 'Http', 'Repo', 'Seed', 'Api', 'ApiOps',
        ]);

        self::$config = require dirname(__DIR__) . '/config.php';

        date_default_timezone_set(self::$config['app']['timezone'] ?? 'UTC');
        ini_set('display_errors', '0');
        ini_set('log_errors', '1');
        $logDir = dirname(__DIR__) . '/var/log';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        ini_set('error_log', $logDir . '/php.log');

        set_error_handler(static function (int $severity, string $message, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $severity)) {
                return false;
            }
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        Db::boot(self::$config);
    }

    public static function requires(array|string $classes): void
    {
        foreach ((array) $classes as $class) {
            $file = __DIR__ . '/' . $class . '.php';
            if (is_file($file)) {
                require_once $file;
            }
        }
    }

    public static function run(): void
    {
        self::boot();
        // The php-wasm runtime keeps one process alive between requests, so
        // superglobals must be wiped or request N+1 inherits request N's
        // cookies, query string and body.
        register_shutdown_function([self::class, 'resetRequestState']);

        // Guard against leftover superglobals from the previous request.
        $_SERVER['QUERY_STRING'] ??= '';
        if ($_SERVER['QUERY_STRING'] === '') {
            $_GET = [];
            $_REQUEST = [];
        }
        if ((int) ($_SERVER['CONTENT_LENGTH'] ?? 0) === 0) {
            $_POST = [];
        }
        self::requires([
            'Support', 'Db', 'Registry', 'Metadata', 'Auth', 'Http', 'Repo', 'Seed', 'Api', 'ApiOps',
        ]);

        Auth::reset(); // never let a previous request's identity leak into this one

        $request = Request::capture();
        $isApi = str_starts_with($request->path, '/api/');

        try {
            if (!self::databaseIsReady()) {
                $response = self::setupPage();
            } elseif ($isApi) {
                $response = self::handleApi($request);
            } else {
                $response = self::handleShell($request);
            }
        } catch (ApiException $e) {
            $response = Response::json([
                'error' => $e->error,
                'message' => $e->getMessage(),
                'fields' => $e->details,
            ], $e->status);
        } catch (Throwable $e) {
            error_log('[transit] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
            $payload = [
                'error' => 'server_error',
                'message' => self::$config['app']['demo_mode'] ? $e->getMessage() : 'Something went wrong',
            ];
            if (self::$config['app']['demo_mode']) {
                $payload['trace'] = array_slice(explode("\n", $e->getTraceAsString()), 0, 6);
            }
            $response = $isApi ? Response::json($payload, 500) : Response::html(self::errorPage($e), 500);
        }

        self::finish($response, $request);
    }

    /** Drop every per-request global once the response is written. */
    public static function resetRequestState(): void
    {
        $_COOKIE = [];
        $_GET = [];
        $_POST = [];
        $_FILES = [];
        $_REQUEST = [];
        $_SERVER['HTTP_COOKIE'] = '';
        $_SERVER['QUERY_STRING'] = '';
        Auth::reset();
    }

    private static function finish(Response $response, Request $request): void
    {
        if (str_starts_with($request->path, '/api/')) {
            $response->headers['X-Transit-Driver'] = Db::driver();
            $response->headers['X-Response-Time'] ??= '';
        }
        if ($request->method === 'HEAD') {
            $response->body = '';
        }
        $response->send();
    }

    private static function databaseIsReady(): bool
    {
        try {
            Db::pdo();
            return true;
        } catch (Throwable $e) {
            Db::$log[] = ['sql' => 'connection failed', 'error' => $e->getMessage()];
            return false;
        }
    }

    private static function handleApi(Request $request): Response
    {
        $user = Auth::user($request);

        if (in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true)
            && $request->path !== '/api/auth/login') {
            $token = $request->cookies[Auth::COOKIE] ?? '';
            $provided = $request->header('x-csrf-token') ?? '';
            if (!$user || !$token || !hash_equals(Auth::csrfToken($token), (string) $provided)) {
                throw new ApiException('Your session expired — please sign in again', 419, 'csrf');
            }
        }

        $router = new Router();
        $router->get('/api/health', static fn(): Response => Response::json([
            'ok' => true,
            'driver' => Db::driver(),
            'tables' => count(Db::meta()),
            'time' => date('c'),
        ]));
        Api::register($router);

        return $router->dispatch($request);
    }

    /** Serve the single page app shell for every non-API route. */
    private static function handleShell(Request $request): Response
    {
        $shell = __DIR__ . '/../public/shell.html';
        if (!is_file($shell)) {
            return Response::html('<h1>TransitOps</h1><p>Missing public/shell.html</p>', 500);
        }
        $html = (string) file_get_contents($shell);
        $user = Auth::user($request);
        $replacements = [
            '{{APP_NAME}}' => htmlspecialchars((string) self::$config['app']['name'], ENT_QUOTES),
            '{{OPERATOR}}' => htmlspecialchars((string) self::$config['app']['operator'], ENT_QUOTES),
            '{{CURRENCY}}' => htmlspecialchars((string) self::$config['app']['currency'], ENT_QUOTES),
            '{{VERSION}}' => '1.0.0',
            '{{DRIVER}}' => Db::driver(),
            '{{ASSET_VERSION}}' => (string) (filemtime(dirname(__DIR__) . '/public/assets/app.css') ?: time()),
            '{{BOOT_USER}}' => Json::encode($user),
        ];

        return Response::html(strtr($html, $replacements));
    }

    private static function setupPage(): Response
    {
        $error = Db::$log[0]['error'] ?? 'unknown error';
        $html = '<!doctype html><html><head><meta charset="utf-8"><title>TransitOps · setup</title>'
            . '<style>body{font-family:system-ui,-apple-system,Segoe UI,sans-serif;background:#0b1220;color:#e6edf7;'
            . 'display:grid;place-items:center;min-height:100vh;margin:0}main{max-width:680px;padding:40px;'
            . 'background:#111a2e;border:1px solid #22304d;border-radius:18px}h1{margin:0 0 8px;font-size:22px}'
            . 'code{background:#0b1220;padding:2px 6px;border-radius:6px;font-size:13px}pre{background:#0b1220;'
            . 'padding:14px;border-radius:10px;overflow:auto;font-size:12.5px;color:#9fb3d1}'
            . 'li{margin:6px 0;color:#c3d3ea}</style></head><body><main>'
            . '<h1>Database connection needed</h1>'
            . '<p style="color:#9fb3d1">TransitOps could not reach the configured database.</p>'
            . '<pre>' . htmlspecialchars($error) . '</pre>'
            . '<h3>Run the zero-config demo (SQLite)</h3><ol>'
            . '<li><code>rm -f var/transit.sqlite</code></li>'
            . '<li><code>node bin/php.mjs db/migrate.php</code></li>'
            . '<li>reload this page</li></ol>'
            . '<h3>Or connect MySQL</h3><ol>'
            . '<li><code>mysql -u root -p &lt; db/schema.mysql.sql</code></li>'
            . '<li>create <code>config.local.php</code> with driver = mysql and your credentials</li>'
            . '<li><code>node bin/php.mjs db/seed.php</code></li></ol>'
            . '</main></body></html>';
        return Response::html($html, 503);
    }

    private static function errorPage(Throwable $e): string
    {
        $message = htmlspecialchars($e->getMessage(), ENT_QUOTES);
        $trace = htmlspecialchars($e->getTraceAsString(), ENT_QUOTES);
        return '<!doctype html><html><head><meta charset="utf-8"><title>TransitOps · error</title>'
            . '<style>body{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;background:#0b1220;color:#e6edf7;'
            . 'padding:48px;line-height:1.5}h1{color:#ff8a8a;font-size:20px}pre{background:#111a2e;padding:18px;'
            . 'border-radius:12px;overflow:auto;font-size:12.5px;color:#9fb3d1}</style></head><body>'
            . '<h1>Application error</h1><pre>' . $message . "\n\n" . $trace . '</pre></body></html>';
    }
}
