<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use RuntimeException;

/**
 * R8: a host's registrable domain by the Public Suffix List (ICANN and private sections), so
 * tenants of a shared suffix stay distinct and a country suffix is not mistaken for a name.
 */
final class Domain
{
    private const DEFAULT_LIST = __DIR__ . '/../../../Config/engine/public_suffix_list.dat';

    /** @var array<string, array<string, true>> list path => rule => true (rules keep a leading * or !) */
    private static array $rules = [];

    public static function registrable(string $host, ?string $listPath = null): string
    {
        $host = trim($host);
        if ($host === '' || str_contains($host, ':') || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }
        $h = mb_strtolower(rtrim($host, '.'));
        if (str_contains($h, 'xn--') && function_exists('idn_to_utf8')) {
            $u = idn_to_utf8($h, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $h = is_string($u) && $u !== '' ? $u : $h;
        }
        $labels = explode('.', $h);
        $n = count($labels);
        if ($n < 2) {
            return $h;
        }
        $suffixLen = self::suffixLength($labels, self::rules($listPath ?? self::DEFAULT_LIST));
        if ($n <= $suffixLen) {
            return $h;
        }
        return implode('.', array_slice($labels, -($suffixLen + 1)));
    }

    /** True when the host is itself a public suffix (an IP or a single label is not one). */
    public static function isPublicSuffix(string $host, ?string $listPath = null): bool
    {
        $h = mb_strtolower(rtrim(trim($host), '.'));
        $labels = explode('.', $h);
        if ($h === '' || count($labels) < 2 || filter_var($h, FILTER_VALIDATE_IP) !== false) {
            return false;
        }
        return count($labels) <= self::suffixLength($labels, self::rules($listPath ?? self::DEFAULT_LIST));
    }

    /**
     * @param list<string> $labels
     * @param array<string, true> $rules
     */
    private static function suffixLength(array $labels, array $rules): int
    {
        $n = count($labels);
        for ($i = 0; $i < $n; $i++) {
            if (isset($rules['!' . implode('.', array_slice($labels, $i))])) {
                return $n - $i - 1;
            }
        }
        for ($i = 0; $i < $n; $i++) {
            $rest = array_slice($labels, $i);
            if (isset($rules[implode('.', $rest)]) || isset($rules['*.' . implode('.', array_slice($rest, 1))])) {
                return $n - $i;
            }
        }
        return 1; // the implied * rule
    }

    /** @return array<string, true> */
    private static function rules(string $path): array
    {
        if (isset(self::$rules[$path])) {
            return self::$rules[$path];
        }
        $lines = is_readable($path) ? file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) {
            throw new RuntimeException("Public suffix list missing or unreadable: $path");
        }
        $rules = [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '//')) {
                continue;
            }
            $rules[mb_strtolower(preg_split('/\s+/', $line)[0])] = true;
        }
        return self::$rules[$path] = $rules;
    }
}
