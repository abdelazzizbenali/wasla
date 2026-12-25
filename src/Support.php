<?php
/**
 * Small helpers shared by the whole application.
 */

declare(strict_types=1);

namespace Transit;

final class Str
{
    public static function studly(string $value): string
    {
        $value = preg_replace('/[_-]+/', ' ', $value);
        return str_replace(' ', '', ucwords((string) $value));
    }

    /** "wheelchair_accessible" → "Wheelchair accessible" */
    public static function humanize(string $value): string
    {
        $text = str_replace(['_id', '_'], ['', ' '], $value);
        $text = trim(preg_replace('/\s+/', ' ', $text));
        return ucfirst($text === '' ? $value : $text);
    }

    public static function title(string $value): string
    {
        return ucwords(str_replace(['_', '-'], ' ', $value));
    }

    /** "in_service" → "In service" */
    public static function sentence(string $value): string
    {
        $text = str_replace('_', ' ', $value);
        return ucfirst($text);
    }

    public static function plural(string $word): string
    {
        if (preg_match('/(s|x|z|ch|sh)$/i', $word)) {
            return $word . 'es';
        }
        if (preg_match('/[^aeiou]y$/i', $word)) {
            return substr($word, 0, -1) . 'ies';
        }
        return $word . 's';
    }

    public static function slug(string $value): string
    {
        $value = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $value), '-'));
        return $value === '' ? 'n-a' : $value;
    }

    public static function initials(string $first, string $last): string
    {
        return strtoupper(($first[0] ?? '') . ($last[0] ?? ''));
    }

    public static function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    public static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    public static function b64urlDecode(string $raw): string|false
    {
        return base64_decode(strtr($raw, '-_', '+/'), true);
    }
}

final class Env
{
    private static array $cache = [];

    public static function get(string $key): ?string
    {
        return self::$cache[$key] ??= ($_SERVER[$key] ?? $_ENV[$key] ?? getenv($key)) ?: null;
    }

    public static function isHttps(): bool
    {
        $https = self::get('HTTPS');
        if ($https !== null && strtolower($https) !== 'off') {
            return true;
        }
        return strtolower((string) (self::get('HTTP_X_FORWARDED_PROTO') ?? '')) === 'https';
    }
}

final class Json
{
    public static function encode(mixed $value, bool $pretty = false): string
    {
        $flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
        if ($pretty) {
            $flags |= JSON_PRETTY_PRINT;
        }
        return (string) json_encode($value, $flags);
    }

    public static function decode(?string $raw): mixed
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }
        $value = json_decode($raw, true);
        return json_last_error() === JSON_ERROR_NONE ? $value : null;
    }
}
