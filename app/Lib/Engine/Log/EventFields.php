<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Engine\Integrity\Domain;

/**
 * What a planning log line may hold, by its source (app/Config/engine/planning-log.json; the operator's rule of 2026-11-23:
 * never train on customers' requests, columns or rows):
 * - own (an admin's own search on hosted, the plan review, the harnesses): every field;
 * - customer: only the keys the file lists, at any depth (any other key is dropped with its value), and of their strings
 *   only those under the keys it lists as strings, each a short token (never free text); hosts become their registrable
 *   domain, a family's or a tool's host too, and an action's id (derived from a search's words or a page's address) one
 *   of the pass's own (the caller's pseudonym). Column types outside the file's vocabulary read "other".
 * Also the caps every line has: its strings cut at max_string_chars, its candidates at max_candidates.
 */
final class EventFields
{
    public const OWN = 'own';
    public const CUSTOMER = 'customer';

    /** A customer string: a short token, never free text. */
    private const TOKEN = '/^[A-Za-z0-9][A-Za-z0-9_.:\-]{0,99}$/';

    /** @var array<string, true> */
    private readonly array $fields;
    /** @var array<string, true> */
    private readonly array $strings;
    /** @var array<string, true> */
    private readonly array $hosts;
    /** @var array<string, true> */
    private readonly array $families;
    /** @var array<string, true> */
    private readonly array $pseudonyms;
    /** @var array<string, true> */
    private readonly array $columnTypes;
    /** @var list<string> */
    private readonly array $never;

    /** @param array<string, mixed> $config the file's contents */
    public function __construct(private readonly array $config)
    {
        $c = (array) ($config['customer'] ?? []);
        $set = static fn(string $k): array => array_fill_keys(array_values(array_map('strval', (array) ($c[$k] ?? []))), true);
        $this->fields = $set('fields');
        $this->strings = $set('strings');
        $this->hosts = $set('hosts');
        $this->families = $set('families');
        $this->pseudonyms = $set('pseudonyms');
        $this->columnTypes = $set('column_types');
        $this->never = array_values(array_map('strval', (array) ($c['never'] ?? [])));
    }

    /** @var ?self the installed file, as read */
    private static ?self $installed = null;

    public static function installed(): self
    {
        if (self::$installed === null) {
            $file = dirname(__DIR__, 3) . '/Config/engine/planning-log.json';
            $d = json_decode((string) @file_get_contents($file), true);
            if (!is_array($d)) { throw new \RuntimeException('unreadable planning log settings: ' . basename($file)); }
            self::$installed = new self($d);
        }
        return self::$installed;
    }

    public function maxLineBytes(): int { return max(1024, (int) ($this->config['max_line_bytes'] ?? 65536)); }

    public function maxStringChars(): int { return max(16, (int) ($this->config['max_string_chars'] ?? 400)); }

    public function maxCandidates(): int { return max(1, (int) ($this->config['max_candidates'] ?? 40)); }

    public function errorLinesPerPass(): int { return max(0, (int) ($this->config['error_lines_per_pass'] ?? 1)); }

    /** How sure a person's mark on a row is, as a label (a weak one). */
    public function markConfidence(): float { return (float) ($this->config['mark_confidence'] ?? 0.5); }

    /** @return list<string> the keys a customer line never holds */
    public function never(): array { return $this->never; }

    /** @return list<string> the keys a customer line may hold */
    public function customerFields(): array { return array_keys($this->fields); }

    /** @return list<string> the keys whose (token) strings a customer line keeps */
    public function customerStrings(): array { return array_keys($this->strings); }

    /**
     * A line as $source may keep it.
     *
     * @param array<string, mixed> $line
     * @param \Closure(string): string $pseudonym an action id as the pass's own
     * @return array<string, mixed>
     */
    public function filter(array $line, string $source, \Closure $pseudonym): array
    {
        return $source === self::OWN ? $line : $this->customer($line, $pseudonym);
    }

    /**
     * @param array<array-key, mixed> $a
     * @return array<array-key, mixed>
     */
    private function customer(array $a, \Closure $pseudonym, ?string $under = null): array
    {
        $list = array_is_list($a);
        $out = [];
        foreach ($a as $k => $v) {
            // A list's items are judged by the key the list is under; a map's by their own key.
            $key = $list ? $under : (string) $k;
            if ($key === null || !isset($this->fields[$key])) { continue; }
            $kept = $this->value($key, $v, $pseudonym);
            if ($kept === null && $v !== null) { continue; }
            if ($list) { $out[] = $kept; } else { $out[$k] = $kept; }
        }
        return $out;
    }

    /** A value under $key as a customer line keeps it (null: dropped). */
    private function value(string $key, mixed $v, \Closure $pseudonym): mixed
    {
        if ($v === null || is_bool($v) || is_int($v)) { return $v; }
        if (is_float($v)) { return is_finite($v) ? $v : null; }
        if (is_array($v)) { return $this->customer($v, $pseudonym, $key); }
        if (!is_string($v) || !isset($this->strings[$key])) { return null; }
        if (isset($this->pseudonyms[$key])) { return $v === '' ? '' : $pseudonym($v); }
        if ($key === 'column_type') {
            $t = strtolower(trim($v));
            return isset($this->columnTypes[$t]) ? $t : 'other';
        }
        if (isset($this->hosts[$key])) { $v = self::registrable($v); }
        elseif (isset($this->families[$key])) { $v = self::familyOf($v); }
        if ($v === '') { return ''; }
        return preg_match(self::TOKEN, $v) === 1 ? $v : null;
    }

    /** A host's registrable domain, in ASCII ('' for none). */
    public static function registrable(string $host): string
    {
        $h = strtolower(trim($host));
        if ($h === '') { return ''; }
        try {
            $r = Domain::registrable($h);
        } catch (\Throwable) {
            $r = $h;
        }
        if (preg_match('/[^\x20-\x7e]/', $r) === 1 && function_exists('idn_to_ascii')) {
            $a = idn_to_ascii($r, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);
            $r = is_string($a) ? $a : '';
        }
        return $r;
    }

    /**
     * A family's key or a tool's name with its host as its registrable domain: page:<host>, site:<host> and
     * site_search:<host>; any other (a search type and its language, a lead's pages, an answer engine) as it is.
     */
    public static function familyOf(string $key): string
    {
        $i = strpos($key, ':');
        if ($i === false) { return $key; }
        $kind = substr($key, 0, $i);
        if (!in_array($kind, ['page', 'site', 'site_search'], true)) { return $key; }
        return $kind . ':' . self::registrable(substr($key, $i + 1));
    }

    /** Tests: the file is read again. */
    public static function reset(): void
    {
        self::$installed = null;
    }
}
