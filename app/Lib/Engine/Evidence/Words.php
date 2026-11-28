<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Entity\{CityNames, Countries, IdentityTokens};
use App\Lib\Harvester\Language\Vocabulary;

/**
 * How values and pages are read for the value checks (ValueMatch) and the battery's scorer (Test\Eval\Battery\Text, which
 * reads these): folded (lowercase, no accents, and the letters folding keeps written out: ß, ø, æ), cut into words, addresses
 * cut to a house number and street words, websites to a host and a path, the URLs a text writes, the days it writes. Rules
 * only: nothing here calls a model or the network.
 */
final class Words
{
    /** Small words of the languages the battery's requests are written in, never a name's identity. */
    public const STOPWORDS = ['the', 'a', 'an', 'of', 'and', 'de', 'del', 'della', 'di', 'da', 'do', 'dos', 'das', 'du', 'des', 'la', 'le', 'les', 'el', 'los',
        'las', 'l', 'd', 'y', 'e', 'i', 'et', 'und', 'der', 'die', 'den', 'dem', 'van', 'het', 'en', 'in', 'im', 'au', 'aux', 'al', 'og', 'och'];

    /** Street words: shared by different addresses, so never the street that makes two addresses one. */
    public const STREET_WORDS = ['rua', 'r', 'av', 'ave', 'avenue', 'avenida', 'avda', 'calle', 'c', 'carrer', 'cl', 'rue', 'street', 'st', 'road', 'rd', 'lane', 'ln',
        'place', 'pl', 'pla', 'placa', 'plaza', 'pza', 'praca', 'pc', 'largo', 'travessa', 'tv', 'ronda', 'rda', 'via', 'viale', 'vej', 'gade', 'straat', 'weg', 'allee',
        'alle', 'derb', 'boulevard', 'blvd', 'bd', 'passeig', 'pg', 'passatge', 'paseo', 'camino', 'cami', 'calcada', 'estrada', 'route', 'chemin', 'quai', 'square', 'sq',
        'terrace', 'way', 'drive', 'dr', 'court', 'ct', 'platz', 'ring', 'damm', 'ufer', 'strasse', 'str', 'andar', 'floor', 'piso', 'planta', 'local', 'loc', 'bajos',
        'baixos', 'unit', 'suite', 'ste', 'arch', 'no', 'n', 'bis', 'esq', 'dto', 'dir', 'esquerdo', 'direito', 'fl', 'building', 'edificio', 'edifici', 'address',
        'gebaude', 'haus', 'hof', 'etage', 'og', 'eg', 'bezirk', 'quartier', 'district', 'barrio', 'colonia', 'col', 'hay', 'zanka', 'rue', 'sal', 'stock'];

    /** The languages whose month names a date is read in when none is named (ICU's names, Language\Vocabulary). */
    public const DATE_LANGUAGES = ['en', 'fr', 'es', 'de', 'it', 'pt', 'nl', 'pl', 'ro', 'cs', 'sv', 'da', 'fi', 'el', 'hu'];

    /** Query parameters that only say where a click came from. */
    private const TRACKING = '/^(utm_[a-z]+|gclid|fbclid|mc_cid|mc_eid|ref_src)$/i';

    /** $text folded: lowercase, no accents, ß ø æ œ written out, every run of spaces one space. */
    public static function fold(string $text): string
    {
        $t = IdentityTokens::fold($text);
        $t = strtr($t, ['ß' => 'ss', 'ø' => 'o', 'æ' => 'ae', 'œ' => 'oe', 'ł' => 'l', 'đ' => 'd', 'þ' => 'th', 'ð' => 'd', 'ı' => 'i', 'º' => ' ', 'ª' => ' ']);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** The folded words of $text, in order. @return list<string> */
    public static function words(string $text): array
    {
        $f = self::fold($text);
        return $f === '' ? [] : array_values(array_filter(explode(' ', $f), 'strlen'));
    }

    /** Whether a cell holds a value: not empty, not a placeholder ("-", "n/a", "unknown"). */
    public static function filled(mixed $v): bool
    {
        if (is_array($v)) { return $v !== []; }
        $s = self::fold((string) $v);
        return $s !== '' && !in_array($s, ['n a', 'na', 'none', 'null', 'unknown', 'not available', 'not found', 'tbd', 'tba', 'non communique', 'nc', '?'], true)
            && preg_match('/^[\s\-\x{2013}\x{2014}_.?]*$/u', (string) $v) !== 1;
    }

    /**
     * An address cut to what tells it apart: its house number (the first number that is no postcode) and its street words (no
     * street-type word, no small word, none of $drop: the place's names). Null without a number or a street word.
     *
     * @param array<string, true> $drop
     * @return ?array{number: string, words: list<string>}
     */
    public static function address(string $address, array $drop = []): ?array
    {
        $a = self::fold($address);
        if ($a === '') { return null; }
        // A country's or a city's name is every address's there: never what makes two addresses one.
        $a = trim(str_replace(self::placeNames(), ' ', ' ' . $a . ' '));
        // Postcodes: the UK's (N4 2HA), Portugal's (1170-058), five-digit ones (08007, 10405); plus codes (9V29+X9R).
        $a = (string) preg_replace(['/\b[a-z]{1,2}\d[a-z\d]? \d[a-z]{2}\b/u', '/\b\d{4}-\d{3}\b/u', '/\b\d{5}\b/u', '/\b[23456789cfghjmpqrvwx]{4,8}\+[23456789cfghjmpqrvwx]{2,3}\b/u'], ' ', $a);
        $words = explode(' ', trim((string) preg_replace('/\s+/u', ' ', $a)));
        $number = null;
        $street = [];
        foreach ($words as $w) {
            if ($w === '') { continue; }
            if ($number === null && preg_match('/^\d{1,4}[a-z]?$/u', $w) === 1) { $number = (string) preg_replace('/^0+(?=\d)/', '', $w); continue; }
            if (preg_match('/\d/', $w) === 1 || mb_strlen($w) < 3) { continue; }
            // German street forms: "uhlandstr" and "uhlandstrasse" are one street.
            $w = (string) preg_replace('/(?<=\p{L})str$/u', 'strasse', $w);
            if (in_array($w, self::STREET_WORDS, true) || in_array($w, self::STOPWORDS, true) || isset($drop[$w])) { continue; }
            $street[] = $w;
        }
        return $number !== null && $street !== [] ? ['number' => $number, 'words' => array_values(array_unique($street))] : null;
    }

    /** @var ?list<string> every country and city name the app knows, folded, each between spaces, the longest first */
    private static ?array $placeNames = null;

    /** @return list<string> */
    private static function placeNames(): array
    {
        if (self::$placeNames === null) {
            $names = array_map(static fn($n): string => ' ' . self::fold((string) $n) . ' ', [...array_keys(Countries::standard()->nameForms()),
                ...array_keys(CityNames::standard()->nameForms())]);
            usort($names, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            self::$placeNames = array_values(array_unique(array_filter($names, static fn(string $n): bool => trim($n) !== '')));
        }
        return self::$placeNames;
    }

    /** A website cut to its host (no www.) and its path (no query, no trailing slash, no language-only path); null for none. @return ?array{host: string, path: string} */
    public static function site(string $url): ?array
    {
        $u = trim($url);
        if ($u === '') { return null; }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $u) !== 1) { $u = 'http://' . $u; }
        $p = parse_url($u);
        if (!is_array($p)) { return null; }
        $host = strtolower((string) ($p['host'] ?? ''));
        if ($host === '' || !str_contains($host, '.')) { return null; }
        $host = (string) preg_replace('/^www\d?\./', '', $host);
        $path = strtolower(trim((string) ($p['path'] ?? ''), '/'));
        $path = (string) preg_replace('#(^|/)(index|default|home)\.(html?|php|aspx?)$#', '', $path);
        if (preg_match('#^[a-z]{2}(-[a-z]{2})?$#', $path) === 1) { $path = ''; }
        return ['host' => $host, 'path' => $path];
    }

    /** The registrable part of a host: its last two labels, three under a two-level suffix (co.uk, com.br). */
    public static function domain(string $host): string
    {
        $labels = explode('.', strtolower($host));
        $n = count($labels);
        if ($n <= 2) { return strtolower($host); }
        $two = $labels[$n - 2] . '.' . $labels[$n - 1];
        $twoLevel = in_array($labels[$n - 2], ['co', 'com', 'org', 'net', 'ac', 'gov', 'edu', 'or', 'ne', 'go'], true) && strlen($labels[$n - 1]) === 2;
        return $twoLevel ? $labels[$n - 3] . '.' . $two : $two;
    }

    /** Whether $host is one of $hosts: the same, a subdomain of one, or one written as a bare label ("airbnb": any airbnb.*). @param list<string> $hosts */
    public static function hostIn(string $host, array $hosts): bool
    {
        $h = (string) preg_replace('/^www\d?\./', '', strtolower($host));
        foreach ($hosts as $e) {
            $e = strtolower(trim($e));
            if ($e === '') { continue; }
            if (!str_contains($e, '.')) {
                if (in_array($e, explode('.', $h), true)) { return true; }
                continue;
            }
            if ($h === $e || str_ends_with($h, '.' . $e)) { return true; }
        }
        return false;
    }

    /**
     * A cited URL cleaned: a markdown link's target, no angle brackets or quotes around it, no fragment, no tracking parameters,
     * a scheme when it was written without one. Null when it is no web URL.
     */
    public static function cleanUrl(string $raw): ?string
    {
        $u = trim($raw);
        if (preg_match('/\]\(\s*<?([^)\s>]+)>?\s*\)/', $u, $m) === 1) { $u = $m[1]; }
        $u = trim($u, " \t\n\r\0\x0B<>\"'`.,;");
        if ($u === '' || preg_match('/\s/', $u) === 1) { return null; }
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $u) !== 1) {
            if (preg_match('#^(www\.)?[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}(/|$)#i', $u) !== 1) { return null; }
            $u = 'https://' . $u;
        }
        $p = parse_url($u);
        if (!is_array($p) || !in_array(strtolower((string) ($p['scheme'] ?? '')), ['http', 'https'], true) || !str_contains((string) ($p['host'] ?? ''), '.')) { return null; }
        $query = '';
        if (isset($p['query']) && $p['query'] !== '') {
            $keep = array_filter(explode('&', $p['query']), static fn(string $kv): bool => $kv !== '' && preg_match(self::TRACKING, (string) explode('=', $kv, 2)[0]) !== 1);
            $query = $keep !== [] ? '?' . implode('&', $keep) : '';
        }
        return strtolower((string) $p['scheme']) . '://' . strtolower((string) $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '') . ($p['path'] ?? '') . $query;
    }

    /** Every web URL $text writes (markdown links' targets and bare URLs), cleaned, in order, once each. @return list<string> */
    public static function urls(string $text): array
    {
        preg_match_all('#https?://[^\s<>"\'`)\]]+#i', $text, $m);
        $out = [];
        foreach ($m[0] as $u) {
            $c = self::cleanUrl($u);
            if ($c !== null) { $out[$c] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** Whether $url is a Google Maps place or search: a provider's record, never a page a value can be read on. */
    public static function isMaps(string $url): bool
    {
        $h = (string) preg_replace('/^www\d?\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
        $path = (string) parse_url($url, PHP_URL_PATH);
        return preg_match('/^maps\.google\.[a-z.]+$/', $h) === 1 || $h === 'maps.app.goo.gl' || $h === 'g.page'
            || (preg_match('/^google\.[a-z.]+$/', $h) === 1 && str_starts_with($path, '/maps')) || ($h === 'goo.gl' && str_starts_with($path, '/maps'));
    }

    /**
     * The first number $text writes, read in either decimal form ("1.299,00 €", "€1,299.00", "12", "25 EUR"); null for none.
     */
    public static function number(string $text): ?float
    {
        if (preg_match('/\d[\d.,\s\x{00a0}\x{202f}]*/u', $text, $m) !== 1) { return null; }
        $n = (string) preg_replace('/[\s\x{00a0}\x{202f}]+/u', '', rtrim($m[0], '.,'));
        if (preg_match('/^\d{1,3}(\.\d{3})+(,\d+)?$/', $n) === 1) { $n = str_replace(['.', ','], ['', '.'], $n); }
        elseif (preg_match('/^\d{1,3}(,\d{3})+(\.\d+)?$/', $n) === 1) { $n = str_replace(',', '', $n); }
        elseif (preg_match('/^\d+,\d{1,2}$/', $n) === 1) { $n = str_replace(',', '.', $n); }
        else { $n = str_replace(',', '', $n); }
        return is_numeric($n) ? (float) $n : null;
    }

    /** @var array<string, array{0: array<string, int>, 1: string}> languages => [month word => month, alternation] */
    private static array $monthsOf = [];

    /**
     * The days (Y-m-d) $text writes: ISO days (a datetime's day too: "2025-11-29T12:14:11Z"); a numeric day whose order it tells
     * (its day past 12, or written with dots, day first), never one only a country would tell (05/02/2027); a day with its
     * month written by name in $languages or English ("15 February 2027", "February 15, 2027", "15. Februar 2027", "15 de
     * febrero de 2027", "Nov 29, 2025"). With $ranges, every day of a range written with one month ("4-6 June 2027", "June
     * 4-6, 2027", "4 au 6 juin 2027") too. In order, each once.
     *
     * @param list<string> $languages
     * @return list<string>
     */
    public static function dates(string $text, array $languages = self::DATE_LANGUAGES, bool $ranges = false): array
    {
        $out = [];
        $add = static function (int $y, int $m, int $d) use (&$out): void {
            if ($y >= 1900 && $m >= 1 && $m <= 12 && $d >= 1 && checkdate($m, $d, $y)) { $out[sprintf('%04d-%02d-%02d', $y, $m, $d)] = true; }
        };
        preg_match_all('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', $text, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) { $add((int) $x[1], (int) $x[2], (int) $x[3]); }
        preg_match_all('#(?<![\d/.-])(\d{1,2})([./-])(\d{1,2})([./-])(\d{4})(?![\d/.-])#', $text, $mm, PREG_SET_ORDER);
        foreach ($mm as $x) {
            [$a, $b, $y] = [(int) $x[1], (int) $x[3], (int) $x[5]];
            if ($a > 12 || ($x[2] === '.' && $x[4] === '.') || $a === $b) { $add($y, $b, $a); } elseif ($b > 12) { $add($y, $a, $b); }
        }
        [$months, $name] = self::monthNames($languages);
        if ($months !== []) {
            $folded = mb_strtolower($text);
            if (class_exists(\Normalizer::class) && is_string($n = \Normalizer::normalize($folded, \Normalizer::FORM_D))) { $folded = (string) preg_replace('/\p{Mn}+/u', '', $n); }
            $to = '\s*(?:-|\x{2013}|\x{2014}|to|au|al|a|bis|ate|tot|til)\s*';
            if ($ranges) {
                preg_match_all('/(?<!\d)(\d{1,2})(?:st|nd|rd|th|er|º|°|\.)?' . $to . '(\d{1,2})(?:st|nd|rd|th|er|º|°|\.)?\s*(?:de\s+)?' . $name . '(?![\p{L}])[\s,]*(?:de\s+)?(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
                foreach ($mm as $x) { for ($d = (int) $x[1]; $d <= (int) $x[2] && $d - (int) $x[1] < 31; $d++) { $add((int) $x[4], $months[$x[3]], $d); } }
                preg_match_all('/(?<![\p{L}])' . $name . '\s+(\d{1,2})(?:st|nd|rd|th)?' . $to . '(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
                foreach ($mm as $x) { for ($d = (int) $x[2]; $d <= (int) $x[3] && $d - (int) $x[2] < 31; $d++) { $add((int) $x[4], $months[$x[1]], $d); } }
            }
            preg_match_all('/(?<!\d)(\d{1,2})(?:st|nd|rd|th|er|º|°|\.)?\s*(?:de\s+)?' . $name . '(?![\p{L}])[\s,]*(?:de\s+)?(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
            foreach ($mm as $x) { $add((int) $x[3], $months[$x[2]], (int) $x[1]); }
            preg_match_all('/(?<![\p{L}])' . $name . '\s+(\d{1,2})(?:st|nd|rd|th)?,?\s+(\d{4})(?!\d)/u', $folded, $mm, PREG_SET_ORDER);
            foreach ($mm as $x) { $add((int) $x[3], $months[$x[1]], (int) $x[2]); }
        }
        return array_map('strval', array_keys($out));
    }

    /** @param list<string> $languages @return array{0: array<string, int>, 1: string} month word => month, and the words as one regex group */
    private static function monthNames(array $languages): array
    {
        $key = implode(',', $languages);
        if (!isset(self::$monthsOf[$key])) {
            $months = [];
            foreach (array_unique([...$languages, 'en']) as $l) { $months += Vocabulary::months((string) $l); }
            $names = array_map('strval', array_keys($months));
            usort($names, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            self::$monthsOf[$key] = [$months, '(' . implode('|', array_map(static fn(string $n): string => preg_quote($n, '/'), $names)) . ')\.?'];
        }
        return self::$monthsOf[$key];
    }
}
