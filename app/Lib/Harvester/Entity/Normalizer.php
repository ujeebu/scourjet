<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Field;
use App\Lib\Harvester\NonSourceHosts;
use Giggsey\Locale\Locale;
use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Normalises field values into comparable keys: phones to E.164 (in the search's regions),
 * websites to a bare host, emails lowercased, places to folded tokens. Which fields carry
 * identity or place is read from the schema (`type`, `role` and name patterns), never from
 * specific field names.
 *
 * Without the phone library, phones fall back to their digits only.
 */
final class Normalizer
{
    /** A field whose name contains one of these carries a place. */
    private const LOCALITY_NAME = '/address|city|location|area|region/i';

    /** A url field named like this is the entity's own site (website, web_site, homepage, site, official_url...). */
    private const OWN_SITE_NAME = '/web|site|homepage|official/i';

    /** A url field named like this is never the entity's own site, whatever its role. */
    private const NOT_OWN_SITE_NAME = '/profile|source|listing|link|detail|(?<!home)page|^urls?$/i';

    /** An extension written after the number (ext. 12, x12, #12, ;ext=12): never part of the key. */
    private const PHONE_EXTENSION = '/\s*(?:;\s*ext=|\bext\b\.?|(?<=[\d\s])x\.?|#)\s*\d{1,6}\s*$/i';

    /** Fewer digits than this is not a phone number worth keying on. */
    private const MIN_PHONE_DIGITS = 6;

    /** @var array<string,string>|null lowercase English country name => ISO2 */
    private static ?array $countryCodes = null;

    /** @var list<string> */
    private readonly array $regions;
    /** @var list<string> */
    private readonly array $listingHosts;
    private readonly bool $phoneLibrary;

    /**
     * @param list<string> $regions ISO2 codes tried in order when parsing phones
     * @param list<string> $listingHosts hosts seen as listings in this search: never an entity's own site
     * @param bool|null $phoneLibrary null detects the library; false forces the digits-only fallback
     */
    public function __construct(array $regions = [], array $listingHosts = [], ?bool $phoneLibrary = null)
    {
        $this->regions = array_values(array_unique(array_map(static fn($r) => strtoupper((string) $r), $regions)));
        $this->listingHosts = array_values(array_filter(array_map(static fn($h) => self::bareHost((string) $h) ?? '', $listingHosts)));
        $this->phoneLibrary = ($phoneLibrary ?? true) && class_exists(PhoneNumberUtil::class);
    }

    /** @param mixed $serpLocation `sources.serp_location`: ISO2, a country name, or a list of them */
    public static function forLocation(mixed $serpLocation, array $listingHosts = [], ?bool $phoneLibrary = null): self
    {
        return new self(self::regionsFrom($serpLocation), $listingHosts, $phoneLibrary);
    }

    /**
     * ISO2 regions named by a search scope: ISO2 codes as they are, country names through the
     * ISO country list. Parts that name no country are skipped.
     *
     * @return list<string>
     */
    public static function regionsFrom(mixed $serpLocation): array
    {
        $parts = [];
        foreach ((array) $serpLocation as $item) {
            foreach (preg_split('/[,;|\/]+/', (string) $item) ?: [] as $p) {
                $p = trim($p);
                if ($p !== '') {
                    $parts[] = $p;
                }
            }
        }
        $codes = self::countryCodes();
        $out = [];
        foreach ($parts as $p) {
            if (preg_match('/^[A-Za-z]{2}$/', $p) === 1) {
                $out[] = strtoupper($p);
            } elseif (isset($codes[mb_strtolower($p)])) {
                $out[] = $codes[mb_strtolower($p)];
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The English names of the countries a search scope names (ISO2 codes or names).
     *
     * @return list<string>
     */
    public static function countryNamesOf(mixed $serpLocation): array
    {
        $byCode = array_flip(self::countryCodes());
        return array_values(array_filter(array_map(static fn(string $c): string => (string) ($byCode[$c] ?? ''), self::regionsFrom($serpLocation))));
    }

    /** @return list<string> */
    public function regions(): array
    {
        return $this->regions;
    }

    public function usesPhoneLibrary(): bool
    {
        return $this->phoneLibrary;
    }

    /**
     * E.164 when the number parses in one of the regions (or carries its country code); else
     * its digits without a leading `00` or trunk `0` (see isE164()). An extension is dropped in
     * both forms, so a switchboard line meets the number listed without it.
     */
    public function phone(mixed $value): ?string
    {
        // Digits of another script ("٠٥٢٢...", "۰۵۲۲...") are read as the digits they are.
        $raw = \App\Lib\Harvester\Language\LocaleNumbers::ascii(trim((string) (is_scalar($value) ? $value : '')));
        $raw = trim(preg_replace(self::PHONE_EXTENSION, '', $raw) ?? $raw);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        $digits = str_starts_with($digits, '00') ? substr($digits, 2) : (str_starts_with($digits, '0') ? substr($digits, 1) : $digits);
        if (strlen($digits) < self::MIN_PHONE_DIGITS) {
            return null;
        }
        if (!$this->phoneLibrary) {
            return $digits;
        }
        $util = PhoneNumberUtil::getInstance();
        $possible = null;
        foreach ($this->regions !== [] ? $this->regions : ['ZZ'] as $region) {
            try {
                $num = $util->parse($raw, $region);
            } catch (NumberParseException) {
                continue;
            }
            if ($util->isValidNumber($num)) {
                return $util->format($num, PhoneNumberFormat::E164);
            }
            if ($possible === null && $util->isPossibleNumber($num)) {
                $possible = $util->format($num, PhoneNumberFormat::E164);
            }
        }
        return $possible ?? $digits;
    }

    /** True for a phone key in E.164 form; false for the digits-only fallback form. */
    public static function isE164(string $phoneKey): bool
    {
        return str_starts_with($phoneKey, '+');
    }

    /** The site's host without `www.`; null for hosts that are never an entity's own site. */
    public function website(mixed $value): ?string
    {
        $host = self::bareHost(is_scalar($value) ? (string) $value : '');
        if ($host === null || NonSourceHosts::contains($host)) {
            return null;
        }
        foreach ($this->listingHosts as $l) {
            if ($host === $l || str_ends_with($host, '.' . $l)) {
                return null;
            }
        }
        return $host;
    }

    public function email(mixed $value): ?string
    {
        $s = mb_strtolower(trim(is_scalar($value) ? (string) $value : ''));
        $s = preg_replace('/^mailto:/', '', $s) ?? $s;
        return preg_match('/^[^@\s]+@[^@\s]+\.[^@\s]+$/', $s) === 1 ? $s : null;
    }

    /** A url reduced for equality: host without `www.`, path without trailing slash, query kept. */
    public function url(mixed $value): ?string
    {
        $s = trim(is_scalar($value) ? (string) $value : '');
        $host = self::bareHost($s);
        if ($host === null) {
            return null;
        }
        $parts = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $s) === 1 ? $s : 'http://' . $s) ?: [];
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        return $host . $path . $query;
    }

    /** The comparable form of a value of a schema type: two values are the same when these are equal. */
    public function comparable(string $type, mixed $value): string
    {
        $s = is_scalar($value) ? trim((string) $value) : (string) json_encode($value);
        return match (strtolower($type)) {
            'phone' => $this->phone($s) ?? IdentityTokens::fold($s),
            'email' => $this->email($s) ?? mb_strtolower($s),
            'url' => $this->url($s) ?? mb_strtolower($s),
            'number', 'price' => preg_replace('/\s+/', '', $s) ?? $s,
            default => IdentityTokens::fold($s),
        };
    }

    /**
     * The folded place tokens of a row's locality-bearing fields, in reading order, each once: countries and listed cities in
     * their one form (IdentityTokens::place; $asWritten: as the values write them). A number is no place (a map's coordinate
     * in a location column: 52.543846), nor a value that names several places (PlaceList::severalPlaces: a brand's branches
     * summed up in one address, "Saldanha, Av. República, and Parque das Nações").
     *
     * @return list<string>
     */
    public function localityTokens(array $fields, array $schema, bool $asWritten = false): array
    {
        $tokens = [];
        foreach (self::localityFieldNames($schema) as $name) {
            $v = $fields[$name] ?? null;
            if (is_float($v) || !is_scalar($v) || is_bool($v)) { continue; }
            $s = trim((string) $v);
            if (preg_match('/^-?\d{1,3}\.\d{4,}$/', $s) === 1 || PlaceList::severalPlaces($s)) { continue; }
            array_push($tokens, ...IdentityTokens::place($s, $asWritten));
        }
        return array_values(array_unique($tokens));
    }

    /** The identity field: the first with role `identity`, else the first field. */
    public static function identityFieldName(array $schema): ?string
    {
        $first = null;
        foreach ($schema as $f) {
            [$name, , $role] = self::describe($f);
            $first ??= $name;
            if ($role === 'identity') {
                return $name;
            }
        }
        return $first;
    }

    /**
     * The url fields that hold an entity's own site: role `contact` or a site-like name
     * (website, web_site, homepage, site, official_url). Never a bare `url`, nor a field
     * named for a profile, source, listing, link, detail or page.
     *
     * @return list<string>
     */
    public static function websiteFieldNames(array $schema): array
    {
        $urls = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = self::describe($f);
            if ($type === 'url' && $name !== '') {
                $urls[$name] = $role;
            }
        }
        $out = [];
        foreach ($urls as $name => $role) {
            $name = (string) $name;
            if (preg_match(self::NOT_OWN_SITE_NAME, $name) === 1) {
                continue;
            }
            if ($role === 'contact' || preg_match(self::OWN_SITE_NAME, $name) === 1) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * Fields that carry a place: role `location`, type `address`, or a name containing address,
     * city, location, area or region.
     *
     * @return list<string>
     */
    public static function localityFieldNames(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = self::describe($f);
            if ($name !== '' && ($role === 'location' || $type === 'address' || preg_match(self::LOCALITY_NAME, $name) === 1)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * A schema field (array or Field) as [name, type, role].
     *
     * @return array{0:string, 1:string, 2:string}
     */
    public static function describe(mixed $field): array
    {
        if ($field instanceof Field) {
            return [$field->name, strtolower($field->type), $field->role];
        }
        $f = (array) $field;
        $name = (string) ($f['name'] ?? '');
        $type = strtolower((string) ($f['type'] ?? 'string'));
        $role = strtolower((string) ($f['role'] ?? ''));
        return [$name, $type, $role !== '' ? $role : Field::inferRole($name, $type)];
    }

    private static function bareHost(string $value): ?string
    {
        $s = trim($value);
        if ($s === '' || (str_contains($s, '@') && !str_contains($s, '/'))) {
            return null;
        }
        $host = parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $s) === 1 ? $s : 'http://' . $s, PHP_URL_HOST);
        $host = strtolower(rtrim((string) $host, '.'));
        if ($host === '' || !str_contains($host, '.')) {
            return null;
        }
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** @return array<string,string> */
    private static function countryCodes(): array
    {
        if (self::$countryCodes === null) {
            self::$countryCodes = [];
            if (class_exists(Locale::class)) {
                foreach (Locale::getAllCountriesForLocale('en') as $iso => $name) {
                    if (preg_match('/^[A-Z]{2}$/', (string) $iso) === 1) {
                        self::$countryCodes[mb_strtolower((string) $name)] = (string) $iso;
                    }
                }
            }
        }
        return self::$countryCodes;
    }
}
