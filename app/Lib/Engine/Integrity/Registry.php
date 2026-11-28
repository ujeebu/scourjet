<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

/**
 * R8: a registry id as a hard key, normalised and checked by its scheme's rules in
 * app/Config/engine/registries.json. Scheme names and formats are data, never code (R10).
 */
final class Registry
{
    /** @var array<string, array<string, mixed>>|null */
    private static ?array $schemes = null;

    /**
     * reg:<scheme>:<canonical id>, or null when the id fails its scheme or no known scheme applies. The scheme is
     * the column's; a value may also name one ("siren: 123 456 782"), which must then agree with the column's.
     */
    public static function key(string $value, string $scheme = ''): ?string
    {
        $schemes = self::schemes();
        $value = trim(Normalize::nfkc($value));
        $scheme = mb_strtolower(trim($scheme));
        if (preg_match('/^([^:\s]+)\s*:\s*(.*)$/su', $value, $m) === 1 && isset($schemes[mb_strtolower($m[1])])) {
            $named = mb_strtolower($m[1]);
            if ($scheme !== '' && $named !== $scheme) {
                return null;
            }
            $scheme = $named;
            $value = $m[2];
        }
        $def = $schemes[$scheme] ?? null;
        if ($def === null) {
            return null;
        }
        $id = str_replace(mb_str_split((string) ($def['strip'] ?? '')), '', $value);
        if ((bool) ($def['upper'] ?? true)) {
            $id = mb_strtoupper($id);
        }
        if ($id === '' || (isset($def['length']) && mb_strlen($id) !== (int) $def['length'])) {
            return null;
        }
        foreach ((array) ($def['patterns'] ?? [$def['pattern'] ?? '']) as $pattern) {
            if ((string) $pattern === '' || preg_match((string) $pattern, $id, $g) !== 1) {
                continue;
            }
            if (!self::checkDigit($id, (array) ($def['check'] ?? []))) {
                return null;
            }
            $canonical = isset($def['key'])
                ? (string) preg_replace_callback('/\{(\w+)\}/', static fn (array $k): string => (string) ($g[$k[1]] ?? ''), (string) $def['key'])
                : $id;
            return 'reg:' . $scheme . ':' . $canonical;
        }
        return null;
    }

    /** @param array<string, mixed> $check */
    private static function checkDigit(string $id, array $check): bool
    {
        if ($check === []) {
            return true;
        }
        if (preg_match('/^[0-9]+$/', $id) !== 1) {
            return false;
        }
        if (!empty($check['luhn'])) {
            $sum = 0;
            foreach (array_reverse(str_split($id)) as $i => $d) {
                $d = (int) $d * ($i % 2 === 1 ? 2 : 1);
                $sum += $d > 9 ? $d - 9 : $d;
            }
            return $sum % 10 === 0;
        }
        $weights = array_map('intval', (array) ($check['weights'] ?? []));
        $mod = (int) ($check['mod'] ?? 0);
        if ($weights === [] || $mod < 2 || strlen($id) !== count($weights) + 1) {
            return false;
        }
        $sum = 0;
        foreach ($weights as $i => $w) {
            $sum += (int) $id[$i] * $w;
        }
        return ($mod - $sum % $mod) % $mod === (int) $id[count($weights)];
    }

    /** @return array<string, array<string, mixed>> */
    private static function schemes(): array
    {
        if (self::$schemes === null) {
            $path = dirname(__DIR__, 3) . '/Config/engine/registries.json';
            $data = json_decode((string) @file_get_contents($path), true);
            if (!is_array($data) || !is_array($data['schemes'] ?? null)) {
                throw new \RuntimeException("unreadable registry schemes: $path");
            }
            self::$schemes = array_change_key_case($data['schemes'], CASE_LOWER);
        }
        return self::$schemes;
    }
}
