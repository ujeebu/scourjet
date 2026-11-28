<?php
namespace App\Test\Eval\Battery;

use App\Lib\Engine\Evidence\Words;

/**
 * How the battery's scorer reads values: folded (lowercase, no accents, and the letters folding keeps written out: ß, ø, æ),
 * cut into words, names split from their branch or venue part, addresses cut to a house number and street words, websites to
 * a host and a path, Maps places to their id. Rules only: nothing here calls a model or the network. The readings the value
 * checks share (folding, addresses, sites, numbers, days) are the app's (Engine\Evidence\Words), read the same way here.
 */
final class Text
{
    /** Small words of the languages the battery's requests are written in, never a name's identity. */
    public const STOPWORDS = Words::STOPWORDS;

    /** Company forms, never a company's identity. */
    public const LEGAL = ['gmbh', 'ag', 'kg', 'co', 'ltd', 'limited', 'llc', 'inc', 'corp', 'plc', 'sl', 'slu', 'sa', 'sas', 'sasu', 'sarl', 'srl', 'spa', 'bv',
        'nv', 'ab', 'oy', 'as', 'aps', 'lda', 'mbh', 'ohg', 'ug', 'kk', 'labs'];

    /** Street words: shared by different addresses, so never the street that makes two addresses one. */
    public const STREET_WORDS = Words::STREET_WORDS;

    /** Hosts that give a page about many entities, never one entity's own website. */
    public const PLATFORMS = ['facebook.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com', 'tiktok.com', 'youtube.com', 'linktr.ee', 'google.com',
        'maps.google.com', 'goo.gl', 'g.page', 'business.site', 'sites.google.com', 'wixsite.com', 'crunchbase.com', 'tripadvisor.com', 'yelp.com', 'booking.com',
        'airbnb.com', 'expedia.com', 'hotels.com', 'agoda.com', 'wanderlog.com', 'eventbrite.com', 'meetup.com', 'tracxn.com', 'dealroom.co', 'pitchbook.com',
        'wikipedia.org', 'thefork.com', 'opentable.com', 'treatwell.com', 'fresha.com', 'classpass.com', 'doctolib.fr', 'dabadoc.com'];

    /** $text folded: lowercase, no accents, ß ø æ œ written out, every run of spaces one space. */
    public static function fold(string $text): string
    {
        return Words::fold($text);
    }

    /** The folded words of $text, in order. @return list<string> */
    public static function words(string $text): array
    {
        return Words::words($text);
    }

    /** Whether folded $text names folded $phrase: as whole words, or anywhere for a script written without spaces (CJK, Hangul). */
    public static function names(string $foldedText, string $foldedPhrase): bool
    {
        if ($foldedPhrase === '') { return false; }
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}\p{Hangul}\p{Arabic}]/u', $foldedPhrase) === 1) {
            return mb_strpos(str_replace(' ', '', $foldedText), str_replace(' ', '', $foldedPhrase)) !== false;
        }
        return str_contains(' ' . $foldedText . ' ', ' ' . $foldedPhrase . ' ');
    }

    /**
     * A name cut into its identity and its branch or venue part ("Impact Hub Lisbon - Baixa Chiado": impact hub, baixa chiado;
     * "Restaurant Marchal at Hotel D'Angleterre": marchal, hotel d angleterre), each as folded words without the words in $drop
     * (the kind's own words, its place's names, company forms, small words). A part in brackets is left out ("(AMI)"). When
     * dropping leaves the identity empty ("Yoga Studio Barcelona"), it keeps every word but the small ones.
     *
     * @param array<string, true> $drop folded words to leave out
     * @return array{base: string, branch: string}
     */
    public static function nameParts(string $name, array $drop): array
    {
        $s = (string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $name);
        $parts = preg_split('/\s+(?:\||\x{2013}|\x{2014}|-|\x{00b7}|\x{2022}|@|at|by|chez)\s+|\s*[|\x{2013}\x{2014}\x{2022}\x{00b7}]\s*/iu', $s, 2) ?: [$s];
        $keep = static function (string $part) use ($drop): array {
            return array_values(array_filter(self::words($part), static fn(string $w): bool => !isset($drop[$w]) && !in_array($w, self::STOPWORDS, true) && !in_array($w, self::LEGAL, true)));
        };
        $base = $keep($parts[0]);
        if ($base === []) {
            $base = array_values(array_filter(self::words($parts[0]), static fn(string $w): bool => !in_array($w, self::STOPWORDS, true)));
        }
        return ['base' => implode(' ', $base), 'branch' => implode(' ', isset($parts[1]) ? $keep($parts[1]) : [])];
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
        return Words::address($address, $drop);
    }

    /** Whether two addresses (address()) are one: the same house number on a street word they share. */
    public static function sameAddress(?array $a, ?array $b): bool
    {
        return $a !== null && $b !== null && $a['number'] === $b['number'] && array_intersect($a['words'], $b['words']) !== [];
    }

    /** A website cut to its host (no www.) and its path (no query, no trailing slash, no language-only path); null for none. @return ?array{host: string, path: string} */
    public static function site(string $url): ?array
    {
        return Words::site($url);
    }

    /**
     * The hosts rows of three names or more give as their website when the host is the name of at most one of them: a
     * directory's placeholder (dasoertliche.de's dtme.de), never a chain's own site (climbingdistrict.uk, avilaspaces.com).
     *
     * @param list<array{0: string, 1: string}> $rows each row's name and website
     * @return array<string, true>
     */
    public static function placeholderHosts(array $rows): array
    {
        $by = [];
        foreach ($rows as [$name, $url]) {
            $s = self::site($url);
            if ($s !== null) { $by[$s['host']][self::fold($name)] = true; }
        }
        $out = [];
        foreach ($by as $host => $names) {
            if (count($names) < 3) { continue; }
            $label = (string) preg_replace('/[^a-z0-9]/', '', explode('.', self::domain((string) $host))[0]);
            $related = 0;
            foreach (array_keys($names) as $n) {
                foreach (explode(' ', (string) $n) as $w) {
                    $w = (string) preg_replace('/[^a-z0-9]/', '', $w);
                    if (strlen($w) >= 4 && $label !== '' && (str_contains($label, $w) || str_contains($w, $label))) { $related++; break; }
                }
            }
            if ($related <= 1) { $out[(string) $host] = true; }
        }
        return $out;
    }

    /** The registrable part of a host: its last two labels, three under a two-level suffix (co.uk, com.br). */
    public static function domain(string $host): string
    {
        return Words::domain($host);
    }

    /** Whether $host is one of $hosts: the same, a subdomain of one, or one written as a bare label ("airbnb": any airbnb.*). @param list<string> $hosts */
    public static function hostIn(string $host, array $hosts): bool
    {
        return Words::hostIn($host, $hosts);
    }

    /** The Maps places a row's sources name (their cid or place id). @param list<string> $urls @return list<string> */
    public static function mapsPlaces(array $urls): array
    {
        $out = [];
        foreach ($urls as $u) {
            if (preg_match('/[?&](?:cid|ludocid)=(\d{5,})/', $u, $m) === 1) { $out[] = 'cid:' . $m[1]; }
            if (preg_match('/[?&]place_id=([A-Za-z0-9_-]{10,})/', $u, $m) === 1) { $out[] = 'pid:' . $m[1]; }
        }
        return array_values(array_unique($out));
    }

    /** The languages whose month names the scorer reads in a date when a case names none (ICU's names, Language\Vocabulary). */
    public const DATE_LANGUAGES = Words::DATE_LANGUAGES;

    /**
     * The days (Y-m-d) $text writes: ISO days; a numeric day whose order it tells (its day past 12, or written with dots, day
     * first), never one only a country would tell (05/02/2027); a day with its month written by name in $languages or English
     * ("15 February 2027", "February 15, 2027", "15. Februar 2027", "15 de febrero de 2027"). In order, each once.
     *
     * @param list<string> $languages
     * @return list<string>
     */
    public static function dates(string $text, array $languages = self::DATE_LANGUAGES): array
    {
        return Words::dates($text, $languages);
    }

    /** The four-digit years (1900 to 2099) $text writes. @return list<int> */
    public static function years(string $text): array
    {
        preg_match_all('/(?<!\d)(19\d{2}|20\d{2})(?!\d)/', $text, $m);
        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /**
     * The first number $text writes, read in either decimal form ("1.299,00 €", "€1,299.00", "12", "25 EUR"); null for none.
     */
    public static function number(string $text): ?float
    {
        return Words::number($text);
    }

    /**
     * A count written with its unit ("1.2M", "350K", "1,5 Mio.", "2 millones", "12.4k subscribers"): the first number times
     * its thousand or million; a plain number as number() reads it; null for none.
     */
    public static function count(string $text): ?float
    {
        if (preg_match('/(\d[\d.,\s]*?)\s*(k|thousand|tsd|mil\b|m\b|mn|mio|million|millions|millones|millionen|b\b|bn|billion)\.?/iu', $text, $m) === 1) {
            $n = str_replace(',', '.', (string) preg_replace('/\s+/', '', $m[1]));
            if (substr_count($n, '.') > 1) { $n = str_replace('.', '', $n); }
            if (!is_numeric($n)) { return self::number($text); }
            $unit = strtolower($m[2]);
            $times = match (true) {
                in_array($unit, ['k', 'thousand', 'tsd', 'mil'], true) => 1e3,
                in_array($unit, ['b', 'bn', 'billion'], true) => 1e9,
                default => 1e6,
            };
            return round((float) $n * $times);
        }
        return self::number($text);
    }

    /** Whether a cell holds a value: not empty, not a placeholder ("-", "n/a", "unknown"). */
    public static function filled(mixed $v): bool
    {
        return Words::filled($v);
    }
}
