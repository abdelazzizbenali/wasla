<?php

declare(strict_types=1);

namespace Transit;

use RuntimeException;

/** Thrown for expected API failures (mapped to JSON error responses). */
class ApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public int $status = 400,
        public string $error = 'bad_request',
        public array $details = []
    ) {
        parent::__construct($message);
    }

    public static function notFound(string $what = 'Record'): self
    {
        return new self("{$what} not found", 404, 'not_found');
    }

    public static function forbidden(string $message = 'You do not have access to this resource'): self
    {
        return new self($message, 403, 'forbidden');
    }

    public static function validation(array $details, string $message = 'Validation failed'): self
    {
        return new self($message, 422, 'validation_failed', $details);
    }
}

final class Request
{
    public string $method;
    public string $path;
    public array $query;
    public array $headers;
    public array $cookies;
    public mixed $body = null;
    public ?array $user = null;
    public ?string $role = null;

    public static function capture(): self
    {
        $request = new self();
        $request->method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $request->path = '/' . trim($path, '/');
        $request->query = $_GET;
        $request->cookies = self::parseCookies();

        $headers = [];
        foreach ($_SERVER as $key => $value) {
            if (str_starts_with($key, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($key, 5)))] = $value;
            } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
                $headers[strtolower(str_replace('_', '-', $key))] = $value;
            }
        }
        $request->headers = $headers;

        $raw = file_get_contents('php://input') ?: '';
        $type = strtolower($headers['content-type'] ?? '');
        if (str_contains($type, 'application/json')) {
            $request->body = Json::decode($raw) ?? [];
        } elseif (str_contains($type, 'application/x-www-form-urlencoded')) {
            parse_str($raw, $parsed);
            $request->body = $parsed;
        } elseif (str_contains($type, 'multipart/form-data')) {
            $request->body = $_POST;
        } elseif ($raw !== '') {
            $request->body = Json::decode($raw) ?? $raw;
        }

        return $request;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        if (is_array($this->body) && array_key_exists($key, $this->body)) {
            return $this->body[$key];
        }
        return $this->query[$key] ?? $default;
    }

    public function data(): array
    {
        return is_array($this->body) ? $this->body : [];
    }

    public function query(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    /**
     * Cookies from the explicit proxy header when available.
     *
     * The php-wasm runtime reuses a single PHP process, so $_COOKIE may still
     * hold a previous request's values. The dev proxy always forwards the
     * current Cookie header (as `x-transit-cookie`, `-` when empty), which lets
     * us parse a request-scoped set instead of trusting a superglobal.
     */
    private static function parseCookies(): array
    {
        $raw = $_SERVER['HTTP_X_TRANSIT_COOKIE'] ?? null;
        if ($raw === null) {
            return $_COOKIE;
        }
        $raw = trim($raw);
        if ($raw === '' || $raw === '-') {
            return [];
        }
        $cookies = [];
        foreach (explode(';', $raw) as $pair) {
            $pair = trim($pair);
            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }
            [$name, $value] = explode('=', $pair, 2);
            $cookies[urldecode(trim($name))] = urldecode(trim($value));
        }
        return $cookies;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    public function isWrite(): bool
    {
        return in_array($this->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
    }
}

final class Response
{
    public function __construct(
        public string $body = '',
        public int $status = 200,
        public array $headers = []
    ) {
    }

    public static function json(mixed $data, int $status = 200, array $headers = []): self
    {
        return new self(Json::encode($data), $status, $headers + [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public static function error(string $message, int $status = 400, array $extra = []): self
    {
        return self::json(['error' => $extra['error'] ?? 'error', 'message' => $message] + $extra, $status);
    }

    public static function redirect(string $to, int $status = 302): self
    {
        return new self('', $status, ['Location' => $to]);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($html, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    public function cookie(string $name, string $value, array $options = []): self
    {
        $this->headers['Set-Cookie'][] = self::cookieString($name, $value, $options);
        return $this;
    }

    public static function cookieString(string $name, string $value, array $options = []): string
    {
        $expires = $options['expires'] ?? 0;
        $parts = [
            rawurlencode($name) . '=' . rawurlencode($value),
            'Path=' . ($options['path'] ?? '/'),
            'SameSite=' . ($options['samesite'] ?? 'Lax'),
        ];
        if (!empty($options['httponly'])) {
            $parts[] = 'HttpOnly';
        }
        if ($expires > 0) {
            $parts[] = 'Expires=' . gmdate('D, d M Y H:i:s', $expires) . ' GMT';
            $parts[] = 'Max-Age=' . max(0, $expires - time());
        } elseif ($expires < 0) {
            $parts[] = 'Max-Age=0';
        }
        if (!empty($options['secure'])) {
            $parts[] = 'Secure';
        }
        return implode('; ', $parts);
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $name => $value) {
                if (is_array($value)) {
                    foreach ($value as $item) {
                        header($name . ': ' . $item, false);
                    }
                } else {
                    header($name . ': ' . $value);
                }
            }
        }
        echo $this->body;
    }
}

final class Router
{
    /** @var array<int,array{method:string,pattern:string,handler:callable}> */
    private array $routes = [];

    public function add(string $method, string $pattern, callable $handler): void
    {
        $this->routes[] = ['method' => strtoupper($method), 'pattern' => $pattern, 'handler' => $handler];
    }

    public function get(string $pattern, callable $handler): void
    {
        $this->add('GET', $pattern, $handler);
    }

    public function post(string $pattern, callable $handler): void
    {
        $this->add('POST', $pattern, $handler);
    }

    public function dispatch(Request $request): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        foreach ($this->routes as $route) {
            $params = $this->match($route['pattern'], $request->path);
            if ($params === null) {
                continue;
            }
            if ($route['method'] !== $method) {
                continue;
            }
            return ($route['handler'])($request, $params);
        }

        // method not allowed?
        foreach ($this->routes as $route) {
            if ($this->match($route['pattern'], $request->path) !== null) {
                throw new ApiException('Method not allowed: ' . $request->method, 405, 'method_not_allowed');
            }
        }
        throw ApiException::notFound('Endpoint');
    }

    /** @return array<string,string>|null */
    private function match(string $pattern, string $path): ?array
    {
        $regex = preg_replace_callback('/\{(\w+)\}/', static fn($m) => '(?P<' . $m[1] . '>[^/]+)', $pattern);
        $regex = '#^' . $regex . '$#';
        if (!preg_match($regex, $path, $matches)) {
            return null;
        }
        $params = [];
        foreach ($matches as $key => $value) {
            if (!is_int($key)) {
                $params[$key] = urldecode($value);
            }
        }
        return $params;
    }
}
