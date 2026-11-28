<?php
namespace App\Lib\Harvester\Reveal;

/**
 * What a reveal captured, safe to keep: each response's address without its query or fragment
 * (signatures, tokens), and every value under a secret-named key (token, auth, session, csrf,
 * secret, password, key, signature) masked, in parsed JSON and in raw text. The reveal script
 * redacts the same way; this is applied again to whatever a driver hands back.
 */
final class Redaction
{
    public const MASK = '[redacted]';
    private const SECRET_KEY = '/token|auth|session|csrf|xsrf|secret|passw|signature|apikey|api_key|(^|[_-])key($|[_-])/i';
    private const MAX_DEPTH = 20;

    /** @param list<array<string,mixed>> $captured @return list<array<string,mixed>> */
    public static function captured(array $captured): array
    {
        $out = [];
        foreach ($captured as $c) {
            if (is_string($c['url'] ?? null)) {
                $c['url'] = self::url($c['url']);
            }
            if (array_key_exists('json', $c)) {
                $c['json'] = self::value($c['json'], 0);
            }
            if (is_string($c['text'] ?? null)) {
                $c['text'] = self::text($c['text']);
            }
            $out[] = $c;
        }
        return $out;
    }

    public static function url(string $url): string
    {
        return (string) preg_replace('/[?#].*$/s', '', $url);
    }

    public static function secretKey(string $key): bool
    {
        return preg_match(self::SECRET_KEY, $key) === 1;
    }

    private static function value(mixed $v, int $depth): mixed
    {
        if (!is_array($v) || $depth > self::MAX_DEPTH) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $x) {
            $out[$k] = is_string($k) && self::secretKey($k) ? self::MASK : self::value($x, $depth + 1);
        }
        return $out;
    }

    private static function text(string $t): string
    {
        return (string) preg_replace_callback('/("([^"\\\\]{1,80})"\s*:\s*)("(?:[^"\\\\]|\\\\.)*"|[^,}\]\s]+)/',
            static fn(array $m): string => self::secretKey($m[2]) ? $m[1] . '"' . self::MASK . '"' : $m[0], $t);
    }
}
