<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Harvester\Entity\Normalizer;

/**
 * Whether two readings of a value are the same value, as a refresh tells a change (goal F: change precision): the column's
 * comparable form (Entity\Normalizer: a phone's digits, a URL without its scheme, a text folded: case, accents, spaces), and
 * for a number or a price its amount ("1.299,00 €", "1299" and "1,299.00" are one amount), so a reading written another
 * way is never reported as a change.
 */
final class ValueCompare
{
    /** @param array<string, string> $types field => schema type */
    public function __construct(private readonly array $types, private readonly Normalizer $normalizer) {}

    /** @param list<array<string, mixed>> $schema */
    public static function forSchema(array $schema, mixed $location = null): self
    {
        $types = [];
        foreach ($schema as $f) {
            if (is_array($f) && is_string($f['name'] ?? null)) { $types[$f['name']] = strtolower((string) ($f['type'] ?? 'string')); }
        }
        return new self($types, Normalizer::forLocation($location));
    }

    /** The form two values of $field are compared in. */
    public function key(string $field, mixed $value): string
    {
        if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) { return ''; }
        $type = $this->types[$field] ?? 'string';
        $n = in_array($type, ['number', 'price', 'integer', 'float', 'money', 'currency'], true) || self::looksNumeric($value) ? self::amount($value) : null;
        if ($n !== null) { return 'n:' . rtrim(rtrim(number_format($n, 4, '.', ''), '0'), '.'); }
        return 's:' . $this->normalizer->comparable($type, $value);
    }

    public function same(string $field, mixed $a, mixed $b): bool
    {
        return $this->key($field, $a) === $this->key($field, $b);
    }

    /** A value that is an amount and nothing else (digits, separators, a currency sign or code). */
    private static function looksNumeric(mixed $v): bool
    {
        if (is_int($v) || is_float($v)) { return true; }
        return is_string($v) && preg_match('/^\s*(?:[A-Z]{3}|[€$£¥₹])?\s*-?[\d][\d.,\s\x{00A0}\x{202F}\']*\s*(?:[A-Z]{3}|[€$£¥₹]|EUR|USD)?\s*$/u', $v) === 1;
    }

    /** The amount a value writes ("1.299,00 €" 1299.0, "1,299.00" 1299.0, "349" 349.0), null when it writes none. */
    public static function amount(mixed $v): ?float
    {
        if (is_int($v) || is_float($v)) { return (float) $v; }
        if (!is_string($v)) { return null; }
        if (preg_match('/-?\d[\d.,\s\x{00A0}\x{202F}\']*/u', $v, $m) !== 1) { return null; }
        $s = preg_replace('/[\s\x{00A0}\x{202F}\']/u', '', $m[0]) ?? $m[0];
        $s = rtrim($s, '.,');
        $lastDot = strrpos($s, '.');
        $lastComma = strrpos($s, ',');
        if ($lastDot !== false && $lastComma !== false) {
            // Both: the later one is the decimal mark.
            $dec = $lastDot > $lastComma ? '.' : ',';
            $s = str_replace($dec === '.' ? ',' : '.', '', $s);
            $s = str_replace(',', '.', $s);
        } elseif ($lastComma !== false) {
            // A comma alone: decimals when one to two digits follow its last one, else thousands.
            $s = preg_match('/,\d{1,2}$/', $s) === 1 && substr_count($s, ',') === 1 ? str_replace(',', '.', $s) : str_replace(',', '', $s);
        } elseif ($lastDot !== false && substr_count($s, '.') > 1) {
            $s = str_replace('.', '', $s);   // 1.299.000: thousands
        } elseif ($lastDot !== false && preg_match('/^-?\d{1,3}\.\d{3}$/', $s) === 1 && !str_starts_with($s, '0')) {
            $s = str_replace('.', '', $s);   // 1.299: a German thousands mark (a price with three decimals is rarer)
        }
        return is_numeric($s) ? (float) $s : null;
    }
}
