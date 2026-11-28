<?php

declare(strict_types=1);

namespace App\Lib\Engine\Integrity;

use App\Lib\Engine\Contract\ColumnSpec;
use App\Lib\Engine\Contract\PersonGuard;
use App\Lib\Harvester\Validators\MaskedValue;

/**
 * R1: a value is only kept if it appears on the page it claims to come from.
 * R2: a link is only kept if the page actually contains it.
 * R3: a placeholder is not a value, and a name alone is not a row.
 * R8: identity hard keys.
 */
final class Integrity
{
    private const CONTACT = ['phone', 'email', 'url'];

    /**
     * Whether $value appears on the page, compared after normalisation for its type. $region (ISO 3166 alpha-2, the
     * contract's) is the hint national phone numbers are read with; with '' only numbers written with + are read as
     * E.164, and any other phone must show the same digits.
     */
    public static function onPage(string $value, string $type, PageSnapshot $p, string $region = ''): bool
    {
        $needle = Normalize::value($value, $type);
        if ($needle === '') {
            return false;
        }
        return match ($type) {
            'phone' => self::phoneOnPage($value, $p->text, $region),
            'url' => self::urlOnPage($needle, $p),
            'email' => self::wholeToken($needle, Normalize::value($p->text, $type), true),
            'number' => self::wholeToken($needle, Normalize::value($p->text, $type), false, true),
            default => self::wholeToken($needle, Normalize::value($p->text, $type), false),
        };
    }

    public static function linkOnPage(string $url, PageSnapshot $p): bool
    {
        $needle = Normalize::url($url);
        if ($needle === '') {
            return false;
        }
        foreach ($p->links as $link) {
            if (Normalize::url($link) === $needle) {
                return true;
            }
        }
        return false;
    }

    /** R3: a masked or cut value is not a value. */
    public static function placeholder(string $value, string $type, bool $identity = false): bool
    {
        return MaskedValue::is($value, $type, $identity);
    }

    /**
     * R3: a row needs at least one real value outside the identity fields; a name alone is not a row.
     *
     * @param array<string, string> $fields field => value
     * @param list<string> $identityFields
     */
    public static function isRow(array $fields, array $identityFields): bool
    {
        foreach ($fields as $field => $value) {
            if (in_array($field, $identityFields, true)) {
                continue;
            }
            if (trim($value) !== '' && !self::placeholder($value, 'string')) {
                return true;
            }
        }
        return false;
    }

    /**
     * R8: keys that identify an entity on their own: domain:, phone:<E.164> and reg:<scheme>:<id>. A field keys only
     * through its contract column (its type, and for a registry id its scheme); a column about a person (PersonGuard:
     * typed person or role, flagged, or person-named) never keys: people stay out of the shared graph, its keys included. A value that does not parse gives no key.
     *
     * @param array<string, string> $fields column name => value
     * @param list<ColumnSpec> $columns the contract's columns
     * @param string $region ISO 3166 alpha-2, the contract's: the hint national phone numbers are read with ('' none)
     * @param list<string> $sharedDomains registrable domains known to serve several entities
     * @param list<string> $sharedPhones phones known to serve several entities (a directory's or a publisher's line)
     * @return list<string>
     */
    public static function hardKeys(array $fields, array $columns, string $region = '', array $sharedDomains = [], array $sharedPhones = []): array
    {
        $byName = [];
        foreach ($columns as $c) {
            $byName[$c->name] = $c;
        }
        $people = PersonGuard::default();
        $keys = [];
        foreach ($fields as $field => $value) {
            $c = $byName[(string) $field] ?? null;
            if ($c === null || $people->isPersonColumn($c)) {
                continue;
            }
            $value = trim($value);
            if ($value === '' || self::placeholder($value, $c->type)) {
                continue;
            }
            $key = match ($c->type) {
                'url' => self::domainKey($value, $sharedDomains),
                'phone' => self::phoneKey($value, $region, $sharedPhones),
                'registry_id' => Registry::key($value, $c->registry),
                default => null,
            };
            if ($key !== null) {
                $keys[$key] = true;
            }
        }
        return array_keys($keys);
    }

    /**
     * No key from an IP, a single label, a bare public suffix, a shared host (social, link,
     * directory, site builder) or a domain learned to be shared: a missed merge costs less than
     * a false one.
     *
     * @param list<string> $sharedDomains
     */
    private static function domainKey(string $value, array $sharedDomains): ?string
    {
        $host = parse_url(preg_match('#^[a-z][a-z0-9+.\-]*://#i', $value) ? $value : 'http://' . $value, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));
        if (!str_contains($host, '.') || filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) !== false
            || SharedHosts::is($host) || Domain::isPublicSuffix($host)) {
            return null;
        }
        $domain = Domain::registrable($host);
        if ($domain === '' || SharedHosts::is($domain) || in_array($domain, array_map('strtolower', $sharedDomains), true)) {
            return null;
        }
        return 'domain:' . $domain;
    }

    /** @param list<string> $sharedPhones */
    private static function phoneKey(string $value, string $region, array $sharedPhones): ?string
    {
        $e164 = Normalize::e164($value, $region);
        if ($e164 === null) {
            return null;
        }
        foreach ($sharedPhones as $shared) {
            if (Normalize::e164((string) $shared, $region) === $e164) {
                return null;
            }
        }
        return 'phone:' . $e164;
    }

    /**
     * The URL of the page holding most of the row's values. On a tie, the page holding the
     * name and then the most contact fields wins.
     *
     * @param array<string, array{0: string, 1: string, 2: PageSnapshot}> $values field => [value, type, page]
     * @param string $region the contract's region, for national phone numbers (see onPage)
     */
    public static function rowSource(array $values, string $region = ''): string
    {
        $score = [];
        foreach ($values as [$value, $type, $page]) {
            if (!self::onPage($value, $type, $page, $region)) {
                continue;
            }
            $s = $score[$page->url] ?? ['count' => 0, 'name' => 0, 'contact' => 0];
            $s['count']++;
            $s['name'] += $type === 'name' ? 1 : 0;
            $s['contact'] += in_array($type, self::CONTACT, true) ? 1 : 0;
            $score[$page->url] = $s;
        }
        $best = '';
        $bestKey = null;
        foreach ($score as $url => $s) {
            $key = [$s['count'], min(1, $s['name']), $s['contact']];
            if ($bestKey === null || $key > $bestKey) {
                $best = (string) $url;
                $bestKey = $key;
            }
        }
        return $best;
    }

    /**
     * Boundary-aware substring test: the match must not be part of a longer token.
     * Text needs a non-letter/digit on each side. An email also treats . - _ + @ as address
     * characters, except a trailing dot that ends a sentence. A number also treats a dot or a
     * comma between digits as part of the number (15 is not in 3.15, 15,5 or 1,015), and a dot
     * or comma that ends a sentence or a list as a boundary.
     */
    private static function wholeToken(string $needle, string $hay, bool $email, bool $number = false): bool
    {
        $word = '\p{L}\p{N}';
        $before = '';
        $after = '';
        if (preg_match('/^[' . $word . ']/u', $needle)) {
            $before = $email ? '(?<![' . $word . '@\-_+.])' : '(?<![' . $word . '])';
            if ($number && preg_match('/^\p{N}/u', $needle)) {
                $before .= '(?<!\p{N}[.,])';
            }
        }
        if (preg_match('/[' . $word . ']$/u', $needle)) {
            $after = $email ? '(?![' . $word . '@\-_+])(?!\.[' . $word . '])' : '(?![' . $word . '])';
            if ($number && preg_match('/\p{N}$/u', $needle)) {
                $after .= '(?![.,]\p{N})';
            }
        }
        return preg_match('/' . $before . preg_quote($needle, '/') . $after . '/u', $hay) === 1;
    }

    /**
     * The page's number runs (digits with separators, an optional leading +), after NFKC and the digit mapping, each
     * compared with the value as one line (Normalize::samePhone). Two numbers written next to each other with only
     * separators between them read as one run and match neither: it fails closed.
     */
    private static function phoneOnPage(string $value, string $text, string $region): bool
    {
        $text = strtr(Normalize::nfkc($text), Normalize::DIGITS);
        if (!preg_match_all('/\+?\d(?:[\s.\-()\x{00A0}\x{202F}]*\d)*/u', $text, $m)) {
            return false;
        }
        foreach ($m[0] as $run) {
            if (Normalize::samePhone($value, $run, $region)) {
                return true;
            }
        }
        return false;
    }

    private static function urlOnPage(string $needle, PageSnapshot $p): bool
    {
        if (self::linkOnPage($needle, $p)) {
            return true;
        }
        foreach (preg_split('/\s+/u', $p->text, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $token) {
            if (Normalize::url(rtrim($token, '.,;:!?)>]\'"')) === $needle) {
                return true;
            }
        }
        return false;
    }
}
