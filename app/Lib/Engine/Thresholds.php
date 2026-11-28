<?php

declare(strict_types=1);

namespace App\Lib\Engine;

/**
 * The engine's thresholds (spec section 10), read from app/Config/engine/thresholds.json: each one is data with its
 * measured reason, never a constant in code.
 */
final class Thresholds
{
    /** @var array<string, mixed>|null */
    private static ?array $data = null;

    /**
     * The value of "<group>.<name>".
     *
     * @throws \InvalidArgumentException when the file has no such threshold
     */
    public static function get(string $key): int|float
    {
        $data = self::$data ??= self::load();
        [$group, $name] = array_pad(explode('.', $key, 2), 2, '');
        $v = $data[$group][$name]['value'] ?? null;
        if (!is_int($v) && !is_float($v)) {
            throw new \InvalidArgumentException("no threshold $key in thresholds.json");
        }
        return $v;
    }

    /** @return array<string, mixed> */
    private static function load(): array
    {
        $path = dirname(__DIR__, 2) . '/Config/engine/thresholds.json';
        $d = json_decode((string) @file_get_contents($path), true);
        if (!is_array($d)) {
            throw new \RuntimeException("unreadable thresholds: $path");
        }
        return $d;
    }
}
