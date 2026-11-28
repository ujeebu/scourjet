<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Clock;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};

/**
 * Which keys of a page's inline script data name the schema's wanted fields, and whether a
 * value fits its field's type. The words are data (app/Config/field_synonyms.json), keyed by
 * field type, or by field name for a field stored as text; a field's own name always names it.
 *
 * - **Wanted fields:** the fields a page read can give (SchemaFields::pageReadable), less the
 *   identity. Without a schema, every type and name the synonyms list knows.
 * - **Naming:** a key names a field exactly when the key, singular or plural, is the field's
 *   name or a listed word, or when its last word is the field's name (baseSalary names salary);
 *   loosely when one of its other words is listed for the field.
 * - **A kept value fits its field's type:** a phone has 6 to 15 digits, nothing but phone
 *   characters, and is no date or timestamp; an email parses; a url is absolute; a price has a
 *   number and a currency (a symbol or an ISO 4217 code, in the value or beside it); a date
 *   parses; a number has a digit; a yes/no value is a listed word; any other (text) value is kept
 *   only under a key that names its field exactly.
 * - **Companions** (kept only beside a wanted value): currency keys (before any field match),
 *   identity keys (the synonyms list's and the schema's identity field), and link keys with an
 *   absolute URL.
 */
final class InlineKeys
{
    /** @var array<string,mixed>|null */
    private static ?array $words = null;

    /** @var list<array{check: string, own: string, terms: array<string,true>}> */
    private array $fields = [];
    /** @var array<string,true> */
    private array $identity;

    public function __construct(array $schema = [])
    {
        $w = self::words();
        $this->identity = $w['identity'];
        if ($schema === []) {
            foreach ($w['types'] as $type => $terms) {
                // No field name of its own: only the listed words name it (a bare `url` key does not).
                $this->fields[] = ['check' => (string) $type, 'own' => '', 'terms' => $terms];
            }
            return;
        }
        $readable = array_flip(SchemaFields::pageReadable($schema));
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name === '') {
                continue;
            }
            if ($role === 'identity') {
                $this->identity[self::singular(self::join($name))] = true;
                continue;
            }
            if (!isset($readable[$name])) {
                continue;
            }
            $own = self::singular(self::join($name));
            $this->fields[] = ['check' => $type, 'own' => $own, 'terms' => ($w['types'][$type] ?? []) + ($w['types'][$own] ?? [])];
        }
    }

    /**
     * The wanted field a key names: its type check, and whether the key names it exactly (see
     * the class doc); null when it names none.
     *
     * @return array{check: string, exact: bool}|null
     */
    public function match(string $key): ?array
    {
        $words = array_map([self::class, 'singular'], self::wordsOf($key));
        if ($words === []) {
            return null;
        }
        $joined = self::singular(self::join($key));
        $last = $words[count($words) - 1];
        foreach ($this->fields as $f) {
            if (($f['own'] !== '' && ($joined === $f['own'] || $last === $f['own'])) || isset($f['terms'][$joined])) {
                return ['check' => $f['check'], 'exact' => true];
            }
        }
        foreach ($this->fields as $f) {
            foreach ($words as $word) {
                if (isset($f['terms'][$word])) {
                    return ['check' => $f['check'], 'exact' => false];
                }
            }
        }
        return null;
    }

    /** The type check of the wanted field a key names, or null. */
    public function check(string $key): ?string
    {
        return $this->match($key)['check'] ?? null;
    }

    public function isIdentity(string $key): bool
    {
        return self::named($key, $this->identity);
    }

    public static function isLink(string $key): bool
    {
        return self::named($key, self::words()['link']);
    }

    public static function isCurrency(string $key): bool
    {
        return self::named($key, self::words()['currency']);
    }

    /** True for a key that holds the value of a nested amount or quantity (value, minValue …). */
    public static function isNestedValue(string $key): bool
    {
        return isset(self::words()['nested_values'][self::join($key)]);
    }

    /** @return list<string> the words that make an HTML data-* attribute's value part of the page text */
    public static function dataAttributeWords(): array
    {
        return self::words()['data_attributes'];
    }

    /**
     * True when $value fits the field type $check. $siblings are the other scalar values of the
     * object holding it (a price's currency may sit beside it); $exact: the key names the field
     * exactly (a text value is kept only then).
     *
     * @param array<string, string> $siblings key => value
     */
    public static function fits(string $check, string $value, array $siblings = [], bool $exact = true): bool
    {
        $v = trim($value);
        return match ($check) {
            'phone' => self::isPhone($v),
            'email' => (new Normalizer())->email($v) !== null,
            'url' => self::isAbsoluteUrl($v),
            'price' => preg_match('/\d/', $v) === 1 && (self::hasCurrency($v) || self::currencyBeside($siblings)),
            'date' => preg_match('/\d/', $v) === 1 && mb_strlen($v) <= 40 && !ctype_digit($v) && strtotime($v, Clock::now()) !== false,
            'number', 'integer', 'int', 'float', 'decimal' => preg_match('/\d/', $v) === 1,
            'boolean', 'bool' => in_array(mb_strtolower($v), self::words()['booleans'], true),
            default => $exact && $v !== '',
        };
    }

    /**
     * A yes/no field's value as a truth value when it is one of the words such a value may be
     * (field_synonyms.json `booleans`, `boolean_false` saying no); null for anything else (a
     * sentence the page wrote in the field's place says neither).
     */
    public static function booleanValue(string $value): ?bool
    {
        $v = mb_strtolower(trim($value));
        return in_array($v, self::words()['booleans'], true) ? !in_array($v, self::words()['boolean_false'], true) : null;
    }

    public static function isAbsoluteUrl(string $v): bool
    {
        return preg_match('~^https?://[^/\s?#]+\.[^/\s?#]+(?:[/?#]\S*)?$~i', trim($v)) === 1;
    }

    private static function isPhone(string $v): bool
    {
        $v = (string) preg_replace('/^tel:/i', '', $v);
        $digits = (string) preg_replace('/\D+/', '', $v);
        if (preg_match('~^\+?[\d\s()./-]+$~', $v) !== 1 || strlen($digits) < 6 || strlen($digits) > 15) {
            return false;
        }
        // A date (2024-03-01, 01/03/2024, 2024.03.01) or a Unix timestamp (s or ms) is no phone.
        if (preg_match('~^\s*(\d{4}[-/.]\d{1,2}[-/.]\d{1,2}|\d{1,2}[-/.]\d{1,2}[-/.]\d{4})\s*$~', $v) === 1) {
            return false;
        }
        return !(ctype_digit($v) && in_array(strlen($v), [10, 13], true) && $v[0] === '1');
    }

    private static function hasCurrency(string $v): bool
    {
        if (preg_match('/\p{Sc}/u', $v) === 1) {
            return true;
        }
        preg_match_all('/(?<![A-Za-z])[A-Z]{3}(?![A-Za-z])/', $v, $m);
        if (array_intersect($m[0], self::words()['codes']) !== []) {
            return true;
        }
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($v), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return array_intersect($words, self::words()['marks']) !== [];
    }

    /** @param array<string,string> $siblings */
    private static function currencyBeside(array $siblings): bool
    {
        foreach ($siblings as $k => $v) {
            if (self::isCurrency((string) $k) && self::hasCurrency(trim($v))) {
                return true;
            }
        }
        return false;
    }

    /** @param array<string,true> $terms */
    private static function named(string $key, array $terms): bool
    {
        if (isset($terms[self::singular(self::join($key))])) {
            return true;
        }
        foreach (self::wordsOf($key) as $w) {
            if (isset($terms[self::singular($w)])) {
                return true;
            }
        }
        return false;
    }

    /** A word without its plural ending (authors: author, categories: category). */
    private static function singular(string $w): string
    {
        if (mb_strlen($w) > 4 && str_ends_with($w, 'ies')) {
            return mb_substr($w, 0, -3) . 'y';
        }
        return mb_strlen($w) > 3 && str_ends_with($w, 's') && !str_ends_with($w, 'ss') ? mb_substr($w, 0, -1) : $w;
    }

    /** @return list<string> a key's words: split on case changes and on anything but letters and digits, lower-cased */
    private static function wordsOf(string $key): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $key)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** A key or a listed word as one lower-cased run of letters and digits. */
    private static function join(string $s): string
    {
        return implode('', self::wordsOf($s));
    }

    /** @return array<string,mixed> app/Config/field_synonyms.json, as sets of singular joined words */
    private static function words(): array
    {
        return self::$words ??= self::wordsFrom(dirname(__DIR__, 3) . '/Config/field_synonyms.json');
    }

    /**
     * The synonyms list at $path, as sets of singular joined words. A missing or unreadable list
     * is logged (pages are then read with the fields' own names only) and gives empty sets.
     *
     * @return array<string,mixed>
     */
    public static function wordsFrom(string $path): array
    {
        $raw = @file_get_contents($path);
        $json = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($json)) {
            error_log('SJ field synonyms ' . (is_string($raw) ? 'unreadable' : 'missing') . ': ' . $path . '; values are matched by field names only');
            $json = [];
        }
        $set = static fn($list): array => array_fill_keys(array_map(static fn($w): string => self::singular(self::join((string) $w)), (array) $list), true);
        $lower = static fn($list): array => array_values(array_map(static fn($w): string => mb_strtolower((string) $w), (array) $list));
        $types = [];
        foreach ((array) ($json['types'] ?? []) as $type => $list) {
            $types[mb_strtolower((string) $type)] = $set($list);
        }
        return [
            'types' => $types,
            'identity' => $set($json['identity'] ?? []),
            'link' => $set($json['link'] ?? []),
            'currency' => $set($json['currency'] ?? []),
            'nested_values' => $set($json['nested_values'] ?? []),
            'marks' => $lower($json['currency_marks'] ?? []),
            'codes' => array_values(array_map(static fn($c): string => strtoupper((string) $c), (array) ($json['currency_codes'] ?? []))),
            'booleans' => $lower($json['booleans'] ?? []),
            'boolean_false' => $lower($json['boolean_false'] ?? []),
            'data_attributes' => $lower($json['data_attributes'] ?? []),
        ];
    }
}
