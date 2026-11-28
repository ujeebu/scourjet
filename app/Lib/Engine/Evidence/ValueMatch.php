<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Language\TextUnits;

/**
 * Whether a value appears on a page, by rules (no model): both read the same way (fold(): lowercase, no accents; every mark
 * a space; month names in the battery's languages one token each), and then, in order:
 *
 * - a link (a url column's value, a link column's, or a value written as a URL or a domain): the page is that site, links to
 *   it, or writes its domain; on a platform (GitHub, YouTube, arXiv, a DOI) its path must be there too (the repository, the
 *   channel, the id);
 * - the whole value as a phrase (in a script written without spaces, Japanese, Chinese or Thai, anywhere in the page's run
 *   of it: "東京精密機械展は2027年6月12日に東京で開催" holds 東京精密機械展);
 * - its numbers and words: every number found among the page's numbers whatever their format, each to the precision either
 *   side wrote it in ("1.299,00 €" is "€1,299.00"; "1.2M" on the page is 1,150,000 to 1,250,000, "3.9k" 3,850 to 3,950; "12,5"
 *   is "12.50"), every word among the page's words (four words or more: at least 80% of them; currency and unit words never
 *   count); a date written 2027-06-04 or 04/06/2027 read as its day, month and year;
 * - a currency (a value that is only currency codes or signs: "GBP", "£", "US$"): one of the currencies it names among those
 *   the page writes, by code or sign (app/Config/currency_signs.json: "£989.00" shows GBP; a bare "$" any dollar);
 * - a place: a country or a city the page names in any of its names ("Germany" on a page that says "Deutschland",
 *   "Copenhagen" on one that says "København");
 * - a date (a value that writes days and nothing else: "2025-11-29T12:14:11.000Z", "29/11/2025", "4-6 June 2027"): every
 *   day it writes among the days the page writes, in any form (ISO, numbers, month names in the battery's languages, a
 *   range written with one month);
 * - a price (a price column's value, or one written with a currency): its numbers, whatever words say its basis ("ab",
 *   "from", "per 100 g", "billed yearly");
 * - a list of people's names (a column of people: authors, speakers, founders): their surnames among the page's words (all of
 *   three or fewer, 80% of more), however the page writes the given names ("J. Smith", "Smith, John");
 * - an address: its house number and most of its street words (Words::address).
 *
 * A yes or a no (a free plan, a boolean) says nothing a page can show: unchecked, never counted.
 */
final class ValueMatch
{
    public const FOUND = 'found';
    public const MISSING = 'missing';
    public const UNCHECKED = 'unchecked';

    /** Share of a long value's words a page must hold. */
    public const WORD_SHARE = 0.8;

    /** A column whose values are links (a website, a repository, an entry's own page). */
    public const LINK_COLUMN = '/website|web ?site|site ?web|sitio|\burl\b|homepage|\blink\b|enlace|\blien\b|repositor|\brepo\b|job page|channel link|page web/iu';

    /** A column whose values are prices or amounts of money. */
    private const PRICE_COLUMN = '/price|preis|prix|precio|preco|prezzo|prijs|pris\b|cost|kosten|tarif|\bfee\b|salary|salaire|gehalt|salario|\bpay\b|\bwage|\brent\b|miete|loyer|per month|monthly|\bplan\b.*\(/iu';

    /** A column whose values are people's names. */
    private const NAMES_COLUMN = '/author|autor|auteur|autore|auteurs|creator|speaker|founder|organi[sz]er|artist|performer|inventor|presenter|editors?\b|\bcast\b|\bpeople\b|members|\bhosts?\b/iu';

    /** @var ?list<string> hosts whose pages are about many things: a link to one of them is the path on it, not the host (app/Config/engine/evidence.json) */
    private static ?array $platforms = null;

    /** @return list<string> */
    private static function platforms(): array
    {
        if (self::$platforms === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/engine/evidence.json'), true);
            self::$platforms = array_values(array_filter(array_map('strval', (array) ($data['platforms'] ?? [])), 'strlen'));
        }
        return self::$platforms;
    }

    private const ADDRESS_COLUMN = '/address|adresse|direcci|morada|endere|street|calle|住所|주소/iu';

    /** Words that only say a value's currency, unit or approximation. */
    private const UNIT_WORDS = ['eur', 'euro', 'euros', 'usd', 'us', 'gbp', 'chf', 'dkk', 'sek', 'nok', 'pln', 'czk', 'jpy', 'per', 'pro', 'par', 'por', 'month', 'months',
        'mo', 'monthly', 'mes', 'mois', 'monat', 'year', 'yr', 'jahr', 'an', 'ano', 'user', 'users', 'seat', 'approx', 'approximately', 'about', 'around', 'ca', 'circa',
        'from', 'ab', 'des', 'desde', 'starting', 'at', 'k', 'm', 'mio', 'mn', 'million', 'millions', 'thousand', 'tsd', 'b', 'bn', 'billion', 'subscribers', 'abonnes',
        'abonnenten', 'suscriptores', 'stars', 'star', 'g', 'gr', 'gram', 'grams', 'kg', 'net', 'excl', 'incl', 'vat', 'tax', 'plus', 'over', 'more', 'than', 'up', 'to'];

    /** A currency written next to a figure. */
    private const CURRENCY = '/[€$£¥₹₩₺]|\b(eur|usd|gbp|chf|dkk|sek|nok|pln|czk|jpy|aud|cad|brl|mxn|inr|kr|zl|zł)\b/iu';

    /** Month names and their short forms, folded, in the battery's languages: one token each (m01 to m12). */
    private const MONTHS = [
        'm01' => ['january', 'jan', 'janvier', 'janv', 'enero', 'ene', 'janeiro', 'januar', 'janner', 'gennaio', 'januari'],
        'm02' => ['february', 'feb', 'fevrier', 'fevr', 'febrero', 'fevereiro', 'fev', 'februar', 'febbraio', 'februari'],
        'm03' => ['march', 'mars', 'marzo', 'marco', 'marz', 'maart', 'marts'],
        'm04' => ['april', 'apr', 'avril', 'avr', 'abril', 'abr', 'aprile'],
        'm05' => ['may', 'mai', 'mayo', 'maio', 'maggio', 'mei', 'maj'],
        'm06' => ['june', 'jun', 'juin', 'junio', 'junho', 'juni', 'giugno'],
        'm07' => ['july', 'jul', 'juillet', 'juil', 'julio', 'julho', 'juli', 'luglio'],
        'm08' => ['august', 'aug', 'aout', 'agosto', 'augustus'],
        'm09' => ['september', 'septembre', 'septiembre', 'setiembre', 'setembro', 'settembre'],
        'm10' => ['october', 'oct', 'octobre', 'octubre', 'outubro', 'oktober', 'okt', 'ottobre'],
        'm11' => ['november', 'nov', 'novembre', 'noviembre', 'novembro'],
        'm12' => ['december', 'dec', 'decembre', 'diciembre', 'dic', 'dezembro', 'dez', 'dezember', 'dicembre'],
    ];

    /** @var ?array<string, string> folded month word => token */
    private static ?array $monthOf = null;

    /**
     * A page read once for every value checked on it: its words, its numbers (each with the precision it is written to), the
     * days it writes, the hosts and paths it links to (and its own).
     *
     * @return array{url: string, raw: string, text: string, folded: string, apart: string, words: array<string, true>, numbers: list<array{0: float, 1: float}>, dates: array<string, true>, domains: array<string, true>, paths: list<string>}
     */
    public static function page(string $text, string $url): array
    {
        $raw = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $folded = self::fold($raw);
        // A page whose cells run together ("2Dreame L20 Ultra", "ab599,00": a table's rank, a price's "ab") is read with its
        // figures and words apart too.
        $apart = self::apart($raw);
        $foldedApart = $apart === $raw ? $folded : self::fold($apart);
        $domains = [];
        $paths = [];
        foreach ([$url, ...Words::urls($raw)] as $u) {
            $s = Words::site($u);
            if ($s === null) { continue; }
            $domains[Words::domain($s['host'])] = true;
            $domains[$s['host']] = true;
            $paths[] = rtrim($s['host'] . '/' . $s['path'], '/');
        }
        $numbers = [];
        foreach ([...self::numbers($raw, true), ...($apart === $raw ? [] : self::numbers($apart, true))] as $n) { $numbers[$n['value'] . '|' . $n['tolerance']] = [$n['value'], $n['tolerance']]; }
        $words = array_fill_keys($folded === '' ? [] : explode(' ', $folded), true) + array_fill_keys($foldedApart === '' ? [] : explode(' ', $foldedApart), true);
        // text: the page as written, for what reads whose a value is (EntityCheck: names keep their case). joined: the folded
        // page without its spaces, where it is written in a script without them (a name runs into its sentence there).
        return ['url' => $url, 'raw' => mb_strtolower($raw), 'text' => $raw, 'folded' => $folded, 'apart' => $foldedApart, 'words' => $words,
            'numbers' => array_values($numbers), 'dates' => array_fill_keys(Words::dates($raw, Words::DATE_LANGUAGES, true), true),
            'domains' => $domains, 'paths' => array_values(array_unique($paths)),
            'joined' => TextUnits::hasNoSpaceScript($folded) ? str_replace(' ', '', $folded) : '', 'currencies' => self::currencies($raw, false)];
    }

    /**
     * Whether $value (of column $column, of type $type when the schema says it: url, price, date, number...) is on $page (page()).
     *
     * @param array<string, mixed> $page
     * @return array{0: string, 1: string} the verdict (FOUND, MISSING, UNCHECKED) and the rule that gave it
     */
    public static function check(string $value, string $column, array $page, string $type = ''): array
    {
        $v = trim($value);
        $type = strtolower($type);
        if (!Words::filled($v)) { return [self::UNCHECKED, 'empty']; }
        if (in_array($type, ['boolean', 'bool'], true) || preg_match('/^(yes|no|true|false|oui|non|si|sí|sim|nao|não|ja|nein|y|n|x|✓|✔|✗|✘|none|aucun|ninguno|keiner)\.?$/iu', $v) === 1) {
            return [self::UNCHECKED, 'yes or no'];
        }
        $link = self::isLink($v, $column, $type) ? self::link($v, $page) : null;
        if ($link !== null) { return [$link ? self::FOUND : self::MISSING, 'link']; }
        foreach (self::variants($v) as $variant) {
            $f = self::fold($variant);
            if ($f !== '' && str_contains(' ' . $page['folded'] . ' ', ' ' . $f . ' ')) { return [self::FOUND, 'phrase']; }
            // A script written without spaces runs a name into its sentence: anywhere in the page's run of it.
            if ($f !== '' && ($page['joined'] ?? '') !== '' && TextUnits::hasNoSpaceScript($f) && str_contains($page['joined'], str_replace(' ', '', $f))) {
                return [self::FOUND, 'phrase'];
            }
            $fa = self::fold(self::apart($variant));
            if ($fa !== '' && str_contains(' ' . ($page['apart'] ?? $page['folded']) . ' ', ' ' . $fa . ' ')) { return [self::FOUND, 'phrase']; }
            if (self::wordsAndNumbers($variant, $page)) {
                // Found only to the precision the page abbreviates a figure to ("3.9k" for 3,912): said apart.
                return [self::FOUND, self::wordsAndNumbers($variant, $page, false) ? 'words and numbers' : 'abbreviation'];
            }
        }
        if (($named = self::currencyValue($v)) !== []) {
            $written = $page['currencies'] ?? self::currencies((string) ($page['text'] ?? $page['raw']), false);
            return array_intersect_key($named, $written) !== [] ? [self::FOUND, 'currency'] : [self::MISSING, 'not on the page'];
        }
        if (self::placeOn($v, $page)) { return [self::FOUND, 'place']; }
        if (($days = self::onlyDays($v)) !== []) {
            return array_diff($days, array_keys($page['dates'])) === [] ? [self::FOUND, 'date'] : [self::MISSING, 'not on the page'];
        }
        if (self::isPrice($v, $column, $type) && ($numbers = self::numbers($v, false)) !== [] && self::allOn($numbers, $page)) { return [self::FOUND, 'price']; }
        if (($surnames = self::surnames($v, $column)) !== []) {
            $hits = count(array_filter($surnames, static fn(string $w): bool => isset($page['words'][$w])));
            if (count($surnames) <= 3 ? $hits === count($surnames) : $hits >= self::WORD_SHARE * count($surnames) - 1e-9) { return [self::FOUND, 'names']; }
        }
        if (preg_match(self::ADDRESS_COLUMN, $column) === 1 && ($a = Words::address($v)) !== null) {
            $numbers = array_map(static fn(array $n): array => ['value' => $n['value'], 'tolerance' => 0.005, 'text' => ''], self::numbers($a['number'], false));
            $words = array_filter($a['words'], static fn(string $w): bool => isset($page['words'][self::fold($w)]));
            if ($numbers !== [] && self::allOn($numbers, $page) && count($words) * 2 >= count($a['words'])) { return [self::FOUND, 'address']; }
        }
        return [self::MISSING, 'not on the page'];
    }

    /**
     * app/Config/currency_signs.json as patterns: the ISO codes', the signs written in letters' ("kr", "dh") and the other
     * signs' (longest first: "US$" before "$"), and each sign's currencies (one, or a shared sign's several).
     *
     * @var ?array{codes: string, letters: ?string, marks: ?string, of: array<string, list<string>>}
     */
    private static ?array $currencySigns = null;

    /** @return array{codes: string, letters: ?string, marks: ?string, of: array<string, list<string>>} */
    private static function currencyPatterns(): array
    {
        if (self::$currencySigns === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/currency_signs.json'), true);
            $of = [];
            foreach ((array) ($j['signs'] ?? []) as $sign => $code) { $of[mb_strtolower((string) $sign)] = [(string) $code]; }
            foreach ((array) ($j['shared'] ?? []) as $sign => $codes) {
                $k = mb_strtolower((string) $sign);
                $of[$k] = array_values(array_unique([...($of[$k] ?? []), ...array_map('strval', (array) $codes)]));
            }
            uksort($of, static fn($a, $b): int => mb_strlen((string) $b) <=> mb_strlen((string) $a));
            $letters = [];
            $marks = [];
            foreach (array_keys($of) as $sign) {
                if (preg_match('/^\p{L}+$/u', (string) $sign) === 1) { $letters[] = preg_quote((string) $sign, '/'); } else { $marks[] = preg_quote((string) $sign, '/'); }
            }
            $codes = array_map(static fn($c): string => preg_quote((string) $c, '/'), (array) ($j['codes'] ?? []));
            self::$currencySigns = [
                'codes' => '/(?<![A-Za-z])(' . implode('|', $codes === [] ? ['(?!)'] : $codes) . ')(?![A-Za-z])/',
                // A sign written in letters is a word of its own; any other is not written after a letter ("C$" is no bare "$").
                'letters' => $letters === [] ? null : '/(?<!\p{L})(' . implode('|', $letters) . ')(?!\p{L})/iu',
                'marks' => $marks === [] ? null : '/(?<![A-Za-z])(' . implode('|', $marks) . ')/iu',
                'of' => $of,
            ];
        }
        return self::$currencySigns;
    }

    /**
     * The currencies a text writes, by ISO code or sign (a shared sign any of its own: a bare "$" is any dollar, "US$" only
     * USD), each pattern read once over the text. A page's codes are read only written as codes, in capitals ("TRY" never the
     * word); a value's ($anyCase) in any case.
     *
     * @return array<string, true> code => true
     */
    private static function currencies(string $text, bool $anyCase): array
    {
        $p = self::currencyPatterns();
        $out = [];
        if (preg_match_all($p['codes'] . ($anyCase ? 'i' : ''), $text, $m) > 0) {
            foreach ($m[1] as $c) { $out[strtoupper($c)] = true; }
        }
        foreach ([$p['letters'], $p['marks']] as $re) {
            if ($re === null || (int) preg_match_all($re, $text, $m) < 1) { continue; }
            foreach ($m[1] as $sign) { foreach ($p['of'][mb_strtolower($sign)] ?? [] as $c) { $out[$c] = true; } }
        }
        return $out;
    }

    /** The currencies a value names when it is nothing but currency codes and signs ("GBP", "US$", "EUR €"); none for any other. @return array<string, true> */
    private static function currencyValue(string $v): array
    {
        $named = self::currencies($v, true);
        if ($named === []) { return []; }
        $p = self::currencyPatterns();
        $rest = (string) preg_replace(array_values(array_filter([$p['codes'] . 'i', $p['letters'], $p['marks']])), ' ', $v);
        return preg_match('/[\p{L}\p{N}]/u', $rest) === 1 ? [] : $named;
    }

    /** @var array<string, array<string, true>> a page's text hash => the countries it names (ISO codes), the last few pages */
    private static array $countriesOf = [];

    /**
     * Whether the value is a country or a city's name (Entity\Countries, Entity\CityNames) that the page names in any of its
     * names. @param array<string, mixed> $page
     */
    private static function placeOn(string $v, array $page): bool
    {
        if (mb_strlen($v) > 60 || preg_match('/\d/', $v) === 1) { return false; }
        $country = \App\Lib\Harvester\Entity\Countries::standard()->named($v);
        if ($country !== null) {
            $key = md5($page['raw']);
            if (!isset(self::$countriesOf[$key])) {
                if (count(self::$countriesOf) >= 16) { array_shift(self::$countriesOf); }
                self::$countriesOf[$key] = [];
                foreach (\App\Lib\Harvester\Entity\Countries::standard()->inText($page['raw']) as $c) { self::$countriesOf[$key][$c['code']] = true; }
                // A dotted abbreviation names its country ("U.S.", "U.S.A.", "U.K."); an undotted "us" is a word too.
                foreach (['US' => '/(?<![\p{L}.])u\.s\.(?:a\.?)?(?!\p{L})/u', 'GB' => '/(?<![\p{L}.])u\.k\.?(?!\p{L})/u'] as $code => $re) {
                    if (preg_match($re, $page['raw']) === 1) { self::$countriesOf[$key][$code] = true; }
                }
            }
            return isset(self::$countriesOf[$key][$country]);
        }
        foreach (\App\Lib\Harvester\Entity\CityNames::standard()->cityOf($v) ?? [] as $name) {
            $f = self::fold((string) $name);
            if ($f !== '' && str_contains(' ' . $page['folded'] . ' ', ' ' . $f . ' ')) { return true; }
        }
        return false;
    }

    /** Whether a value is read as a link: a url column's or a link column's that names a site, or one written as a URL or a bare domain. */
    private static function isLink(string $v, string $column, string $type): bool
    {
        if (preg_match('#^(https?://|www\.)#i', $v) === 1) { return true; }
        if (preg_match('#^[a-z0-9-]+(\.[a-z0-9-]+)*\.[a-z]{2,}(/\S*)?$#i', $v) === 1) { return true; }
        return ($type === 'url' || preg_match(self::LINK_COLUMN, $column) === 1) && !str_contains($v, ' ') && Words::site($v) !== null;
    }

    /** A link's verdict on a page (true found, false missing), null when it is no site. @param array<string, mixed> $page */
    private static function link(string $v, array $page): ?bool
    {
        $s = Words::site($v);
        if ($s === null) { return null; }
        $path = trim($s['path'], '/');
        if ($path !== '' && Words::hostIn($s['host'], self::platforms())) {
            $needle = $s['host'] . '/' . $path;
            foreach ($page['paths'] as $p) {
                if ($p === $needle || str_starts_with($p, $needle . '/')) { return true; }
            }
            // The path written on the page: a repository's owner/name, a channel's @handle, an arXiv id, a DOI.
            $tail = preg_match('/(\d{4}\.\d{4,5})/', $path, $m) === 1 ? $m[1] : (string) preg_replace('#^(abs|pdf|channel|c|user|doi)/#', '', $path);
            $tail = (string) preg_replace('/v\d+$/', '', rtrim($tail, '/'));
            return $tail !== '' && str_contains($page['raw'], strtolower($tail));
        }
        $domain = Words::domain($s['host']);
        return isset($page['domains'][$domain]) || isset($page['domains'][$s['host']]) || str_contains($page['raw'], $domain);
    }

    /**
     * Every number and word of a value on the page (a number among the page's numbers to the precision either side wrote it
     * in; a word among its words; unit and currency words left out; four words or more, at least WORD_SHARE of them).
     * @param array<string, mixed> $page
     */
    private static function wordsAndNumbers(string $value, array $page, bool $pagePrecision = true): bool
    {
        $numbers = self::numbers($value, false);
        $rest = $value;
        foreach ($numbers as $n) { $rest = str_replace($n['text'], ' ', $rest); }
        $words = array_values(array_filter(explode(' ', self::fold($rest)), static fn(string $w): bool => $w !== '' && mb_strlen($w) > 1
            && !in_array($w, Words::STOPWORDS, true) && !in_array($w, self::UNIT_WORDS, true) && preg_match('/^\d+$/', $w) !== 1));
        if ($numbers === [] && $words === []) { return false; }
        if (!self::allOn($numbers, $page, $pagePrecision)) { return false; }
        if ($words === []) { return true; }
        $hits = count(array_filter($words, static fn(string $w): bool => isset($page['words'][$w])));
        return count($words) <= 3 ? $hits === count($words) : $hits >= self::WORD_SHARE * count($words) - 1e-9;
    }

    /** @param list<array{value: float, tolerance: float, text: string}> $numbers @param array<string, mixed> $page */
    private static function allOn(array $numbers, array $page, bool $pagePrecision = true): bool
    {
        foreach ($numbers as $n) {
            if (!self::numberOn($n, $page, $pagePrecision)) { return false; }
        }
        return true;
    }

    /**
     * Within the precision either side wrote it in (without $pagePrecision, the value's alone).
     * @param array{value: float, tolerance: float} $n @param array<string, mixed> $page
     */
    private static function numberOn(array $n, array $page, bool $pagePrecision = true): bool
    {
        foreach ($page['numbers'] as [$p, $tolerance]) {
            if (abs($p - $n['value']) <= ($pagePrecision ? max($n['tolerance'], $tolerance) : $n['tolerance']) + 1e-9) { return true; }
        }
        return false;
    }

    /**
     * The numbers $text writes, each with the text it was read from and the precision it was written to: grouped thousands in
     * either form ("1.299,00", "1,299.00", "1 299"), a decimal comma ("12,5"), a unit after it ("1.2M", "350K", "1,5 Mio.": to
     * half its last digit, 1.2M is 1,150,000 to 1,250,000). On a page ($generous) a figure that may be read two ways ("1.234")
     * gives both, and a figure written as a count its plain reading too.
     *
     * @return list<array{value: float, tolerance: float, text: string}>
     */
    public static function numbers(string $text, bool $generous): array
    {
        $out = [];
        // A one-letter unit is read only written against its figure ("1.2M", "350K"); a word unit after a space too ("1,5 Mio.").
        $re = '/(?<![\p{L}\d.,])(\d{1,3}(?:[.,\x{00a0}\x{202f}\x{2009}\'’ ]\d{3})+(?:[.,]\d+)?|\d+(?:[.,]\d+)?)((?:k|m|mn|b|bn)\b|\s?(?:mio|tsd)\b\.?|\s?(?:million|millions|millionen|millones|thousand|billion)\b)?/iu';
        if (preg_match_all($re, $text, $m, PREG_SET_ORDER) === false) { return []; }
        foreach ($m as $hit) {
            $digits = $hit[1];
            $unit = strtolower(trim((string) ($hit[2] ?? ''), " .\u{00a0}"));
            $times = match (true) {
                $unit === '' => 1.0,
                in_array($unit, ['k', 'thousand', 'tsd'], true) => 1e3,
                in_array($unit, ['b', 'bn', 'billion'], true) => 1e9,
                default => 1e6,
            };
            foreach (self::readings($digits, $generous) as $r) {
                $decimals = str_contains($digits, '.') || str_contains($digits, ',') ? strlen((string) preg_replace('/^.*[.,]/', '', $digits)) : 0;
                $tolerance = $times > 1 ? 0.5 * $times * 10 ** -$decimals : 0.005;
                $out[] = ['value' => round($r * $times, 6), 'tolerance' => (float) $tolerance, 'text' => $hit[0]];
                if ($generous && $times > 1) { $out[] = ['value' => $r, 'tolerance' => 0.005, 'text' => $hit[0]]; }
            }
        }
        return $out;
    }

    /** The values a written figure may stand for: one, or two when its mark may be a thousands mark or a decimal one. @return list<float> */
    private static function readings(string $digits, bool $generous): array
    {
        $n = (string) preg_replace('/[\x{00a0}\x{202f}\x{2009}\'’ ]/u', '', $digits);
        if (preg_match('/^\d{1,3}([.,])\d{3}$/', $n, $m) === 1) {
            // "1.234" or "1,234": a thousand and more, or a decimal; a page gives both, a value its usual reading (thousands).
            $thousands = (float) str_replace($m[1], '', $n);
            return $generous ? [$thousands, (float) str_replace(',', '.', $n)] : [$thousands];
        }
        $x = Words::number($n);
        return $x === null ? [] : [$x];
    }

    /**
     * The days a value writes when it writes days and nothing else (a date, a datetime, a range of days written with one
     * month): every figure it writes is one of those days' day, month or year, or a time of day. [] for any other value.
     *
     * @return list<string>
     */
    private static function onlyDays(string $v): array
    {
        $days = Words::dates($v, Words::DATE_LANGUAGES, true);
        if ($days === []) { return []; }
        $parts = [];
        foreach ($days as $d) { foreach (explode('-', $d) as $p) { $parts[(int) $p] = true; } }
        $rest = (string) preg_replace('/(?<!\d)\d{1,2}:\d{2}(?::\d{2}(?:\.\d+)?)?(?!\d)/', ' ', $v);
        preg_match_all('/\d+/', $rest, $m);
        foreach ($m[0] as $figure) {
            if (!isset($parts[(int) $figure])) { return []; }
        }
        return $days;
    }

    /** A value read as a price: a price column's (its type, or its name), or one written with a currency. */
    private static function isPrice(string $v, string $column, string $type): bool
    {
        return in_array($type, ['price', 'currency', 'money'], true) || preg_match(self::PRICE_COLUMN, $column) === 1 || preg_match(self::CURRENCY, $v) === 1;
    }

    /**
     * The surnames of a list of people's names, a value of a column of people (authors, speakers, founders): ("Ziyu Gong,
     * Yihua Huang"; "Huang, Yizheng; Huang, Jimmy"; "A. Smith and B. Jones"), each name's last word (or the part before its
     * comma, written surname first), folded; "et al." left out. [] for any other value or column.
     *
     * @return list<string>
     */
    private static function surnames(string $v, string $column): array
    {
        if (preg_match(self::NAMES_COLUMN, $column) !== 1 || preg_match('/\d|https?:/', $v) === 1) { return []; }
        $s = trim((string) preg_replace('/\bet\.?\s*al\b\.?/iu', ' ', $v));
        $surnameFirst = str_contains($s, ';') && preg_match('/^[^;,]+,[^;,]+(;[^;,]+,[^;,]+)+$/u', $s) === 1;
        $items = $surnameFirst || str_contains($s, ';') ? preg_split('/\s*;\s*/u', $s) : preg_split('/\s*(?:,|\band\b|\bund\b|\bet\b|\by\b|&)\s*/iu', $s);
        $items = array_values(array_filter(array_map('trim', $items ?: []), 'strlen'));
        $out = [];
        foreach ($items as $item) {
            if ($surnameFirst) {
                [$surname] = explode(',', $item, 2);
                $words = array_values(array_filter(Words::words($surname), static fn(string $w): bool => mb_strlen($w) > 1));
                if ($words === []) { return []; }
                $out[] = self::fold((string) end($words));
                continue;
            }
            $words = Words::words((string) preg_replace('/[^\p{L}\s\'’-]+/u', ' ', $item));
            $long = array_values(array_filter($words, static fn(string $w): bool => mb_strlen($w) > 1));
            if ($long === [] || count($words) > 5) { return []; }
            $out[] = self::fold((string) end($long));
        }
        return array_values(array_filter($out, static fn(string $w): bool => $w !== ''));
    }

    /**
     * The ways a value may be written on a page: itself, and a date written with numbers as its day, month name and year
     * ("2027-06-04" and "04/06/2027" as "4 June 2027"; a day and month that could swap, both ways).
     *
     * @return list<string>
     */
    private static function variants(string $v): array
    {
        $names = ['', 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
        $out = [$v];
        if (preg_match('/\b(\d{4})-(\d{1,2})-(\d{1,2})\b/', $v, $m) === 1 && (int) $m[2] >= 1 && (int) $m[2] <= 12) {
            $out[] = str_replace($m[0], (int) $m[3] . ' ' . $names[(int) $m[2]] . ' ' . $m[1], $v);
        }
        if (preg_match('/\b(\d{1,2})[\/.](\d{1,2})[\/.](\d{4})\b/', $v, $m) === 1) {
            [$a, $b] = [(int) $m[1], (int) $m[2]];
            if ($b >= 1 && $b <= 12) { $out[] = str_replace($m[0], "$a {$names[$b]} {$m[3]}", $v); }
            if ($a >= 1 && $a <= 12 && $a !== $b) { $out[] = str_replace($m[0], "$b {$names[$a]} {$m[3]}", $v); }
        }
        return $out;
    }

    /** $text with a space between a figure and a letter it is written against ("2Dreame" is "2 Dreame", "L20" is "L 20"). */
    private static function apart(string $text): string
    {
        return (string) preg_replace('/(?<=\p{L})(?=\p{N})|(?<=\p{N})(?=\p{L})/u', ' ', $text);
    }

    /** $text folded (Words::fold), every mark a space, each month name one token (m01 to m12). */
    public static function fold(string $text): string
    {
        if (self::$monthOf === null) {
            self::$monthOf = [];
            foreach (self::MONTHS as $token => $words) { foreach ($words as $w) { self::$monthOf[$w] = $token; } }
        }
        $f = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', Words::fold($text)));
        if ($f === '') { return ''; }
        $words = explode(' ', $f);
        foreach ($words as $i => $w) { if (isset(self::$monthOf[$w])) { $words[$i] = self::$monthOf[$w]; } }
        return implode(' ', $words);
    }
}
