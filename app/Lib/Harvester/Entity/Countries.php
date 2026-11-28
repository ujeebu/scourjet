<?php
namespace App\Lib\Harvester\Entity;

/**
 * The country and region vocabulary (app/Config/countries.json, built by bin/build-countries.php
 * from ISO 3166-1 and ICU data): every country's names in the main languages, folded as
 * IdentityTokens folds text, its country-code domains, the two-letter forms in use besides the
 * ISO codes (UK, EL), and the regions (continents and their parts, the EU) with their member
 * countries, widened by the data's transcontinental list. No place is named in code.
 *
 * A search location resolves only when every part of it is a known code, country or region
 * (resolve()); a prompt names a location only with location wording before it (locationsIn()).
 * Text is read for country names longest name first, on whole tokens. A name in the data's
 * `ambiguous` list (as often a US state or a given name) is reported as ambiguous; a name right
 * after a `not_after` word ("new") is another place and is not reported.
 */
final class Countries
{
    /** Longest name, in tokens, looked for. */
    private const MAX_NAME_TOKENS = 8;

    private static ?self $default = null;

    /** @var array<string, list<string>> folded name => ISO2 codes (one, after the build's checks) */
    private array $byName = [];
    /** @var array<string, string> ISO2 => the first of its names (its English one), folded */
    private array $firstName = [];
    /** @var array<string, true> known ISO2 codes */
    private array $codes = [];
    /** @var array<string, string> two-letter form => ISO2 (UK => GB) */
    private array $codeAliases = [];
    /** @var array<string, string> domain label => ISO2 */
    private array $byTld = [];
    /** @var array<string, list<string>> folded region name, or region code, => member ISO2 codes */
    private array $regions = [];
    /** @var array<string, true> */
    private array $ambiguous = [];
    /** @var array<string, true> */
    private array $notAfter = [];
    /** @var array{before: array<string,true>, linkers: array<string,true>, and: array<string,true>} */
    private array $words = ['before' => [], 'linkers' => [], 'and' => [], 'not_before' => [], 'clause_breaks' => []];
    /** @var array<string, string> folded demonym => ISO2 (app/Config/demonyms.json) */
    private array $demonyms = [];

    /** Tokens after a negation or a qualifier within which a place is in its scope ("excluding those based in"). */
    private const NEGATED_GAP = 4;

    /** @var array<string, list<string>> ISO2 => the other members of its national numbering plan (each with a phone code of its own) */
    private array $nationalDialling = [];

    /** @param array<string,mixed> $data the decoded countries.json */
    public function __construct(array $data)
    {
        foreach ((array) ($data['countries'] ?? []) as $code => $c) {
            $code = strtoupper((string) $code);
            $this->codes[$code] = true;
            foreach ((array) ($c['names'] ?? []) as $n) {
                $this->byName[(string) $n][] = $code;
                $this->firstName[$code] ??= (string) $n;
            }
            foreach ((array) ($c['tlds'] ?? []) as $t) { $this->byTld[strtolower((string) $t)] = $code; }
        }
        foreach ((array) ($data['code_aliases'] ?? []) as $alias => $code) { $this->codeAliases[strtoupper((string) $alias)] = strtoupper((string) $code); }
        // Each national numbering plan is a group: any member dials the others' numbers nationally.
        foreach ((array) ($data['national_dialling'] ?? []) as $group) {
            $members = array_values(array_unique(array_map(static fn($r): string => strtoupper((string) $r), (array) $group)));
            foreach ($members as $m) {
                $this->nationalDialling[$m] = array_values(array_unique([...($this->nationalDialling[$m] ?? []), ...array_diff($members, [$m])]));
            }
        }
        $extra = (array) ($data['transcontinental'] ?? []);
        foreach ((array) ($data['regions'] ?? []) as $regionCode => $r) {
            $members = array_values(array_unique(array_merge(array_map('strval', (array) ($r['countries'] ?? [])), array_map('strval', (array) ($extra[$regionCode] ?? [])))));
            sort($members);
            foreach ((array) ($r['names'] ?? []) as $n) { $this->regions[(string) $n] = $members; }
            if (preg_match('/^[A-Z]{2}$/', (string) $regionCode) === 1) { $this->regions[(string) $regionCode] = $members; }
        }
        foreach ((array) ($data['ambiguous'] ?? []) as $w) { $this->ambiguous[(string) $w] = true; }
        foreach ((array) ($data['not_after'] ?? []) as $w) { $this->notAfter[(string) $w] = true; }
        foreach ((array) ($data['demonyms'] ?? []) as $code => $words) {
            foreach ((array) $words as $w) {
                $f = implode(' ', IdentityTokens::sequence((string) $w));
                if ($f !== '' && !isset($this->byName[$f])) { $this->demonyms[$f] = strtoupper((string) $code); }
            }
        }
        foreach (['before', 'linkers', 'and', 'not_before', 'clause_breaks'] as $k) {
            foreach ((array) ($data['location_words'][$k] ?? []) as $w) {
                foreach (IdentityTokens::sequence((string) $w) as $t) { $this->words[$k][$t] = true; }
            }
        }
    }

    /**
     * Every country's names, folded, each with the first of its country's names (its English one): "deutschland" =>
     * "germany", "reino unido" => "united kingdom". An ambiguous name (as often a US state or a given name) is left out.
     *
     * @return array<string, string>
     */
    public function nameForms(): array
    {
        $out = [];
        foreach ($this->byName as $name => $codes) {
            if (count($codes) !== 1 || isset($this->ambiguous[(string) $name]) || !isset($this->firstName[$codes[0]])) { continue; }
            $out[(string) $name] = $this->firstName[$codes[0]];
        }
        return $out;
    }

    /** The words after which a country's name is another place's ("new" of "New Mexico"), folded. @return list<string> */
    public function notAfterWords(): array
    {
        return array_map('strval', array_keys($this->notAfter));
    }

    /** The vocabulary in app/Config/countries.json (read once). */
    public static function standard(): self
    {
        if (self::$default === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/countries.json'), true);
            $demonyms = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/demonyms.json'), true);
            self::$default = new self((is_array($data) ? $data : []) + ['demonyms' => (array) ($demonyms['demonyms'] ?? [])]);
        }
        return self::$default;
    }

    /**
     * The countries a search location names, as one value or a list, parts split at `,;|/`:
     * each part a region name or code (a region stands for its countries), a country name, or a
     * known two-letter code. Null when some part names nothing known ("Austin, TX"): the
     * location is then not a country and nothing is guessed. [] for no location.
     *
     * @return ?list<string> ISO2 codes
     */
    public function resolve(mixed $location): ?array
    {
        $out = [];
        foreach ((array) $location as $item) {
            if (!is_scalar($item)) { continue; }
            $codes = $this->resolveItem((string) $item);
            if ($codes === null) { return null; }
            array_push($out, ...$codes);
        }
        return array_values(array_unique($out));
    }

    /**
     * One location as written: every part a known code, country or region (an ambiguous name
     * only beside another part that resolves: "Georgia, Europe"), else a "City, Region, Country"
     * form whose last part is wholly an unambiguous country name; else null.
     *
     * @return ?list<string>
     */
    private function resolveItem(string $item): ?array
    {
        $parts = $this->parts($item);
        $out = [];
        $plain = false;
        $ambiguous = [];
        $unresolved = false;
        foreach ($parts as $part) {
            $codes = $this->partCodes($part);
            if ($codes === null) { $unresolved = true; continue; }
            if ($this->isAmbiguousName($part)) { $ambiguous[] = $codes; continue; }
            $plain = true;
            array_push($out, ...$codes);
        }
        if (!$unresolved && ($plain || $ambiguous === [])) {
            foreach ($ambiguous as $codes) { array_push($out, ...$codes); }
            return array_values(array_unique($out));
        }
        $last = (string) end($parts);
        if ($parts !== [] && preg_match('/^[A-Za-z]{2}$/', $last) !== 1 && !$this->isAmbiguousName($last)) {
            $codes = $this->byName[implode(' ', IdentityTokens::sequence($last))] ?? null;
            if ($codes !== null && count($codes) === 1) { return $codes; }
        }
        return null;
    }

    private function isAmbiguousName(string $part): bool
    {
        return isset($this->ambiguous[implode(' ', IdentityTokens::sequence($part))]);
    }

    /**
     * The countries the parts of a location name, the parts naming nothing known skipped (for a
     * page's own country field, where an unknown part is no evidence).
     *
     * @return list<string> ISO2 codes
     */
    public function codesOf(mixed $location): array
    {
        $out = [];
        foreach ($this->parts($location) as $part) { array_push($out, ...($this->partCodes($part) ?? [])); }
        return array_values(array_unique($out));
    }

    /**
     * The places a prompt names as where to look: a country or region name right after location
     * wording ("operating in", "based in the", "en"), and those listed after it ("in the USA and
     * UK"). A name used otherwise (a topic: "papers comparing Germany and France", an adjective:
     * "US retailers") is not taken, nor one in a negated scope (placesIn). "US" and "U.S." in
     * capitals are the United States.
     *
     * @return list<string> ISO2 codes
     */
    public function locationsIn(string $text): array
    {
        return $this->placesIn($text)['located'];
    }

    /**
     * What a prompt says about places:
     * - located: where it asks to look (location wording, see locationsIn);
     * - named: every place it names otherwise too (a country or region name, or a demonym:
     *   "Spanish and French bakeries"), located ones included;
     * - negated: places in a negated scope: within NEGATED_GAP words after a negation or a
     *   qualifier (`not_before` words: "excluding those in France", "not living in the USA",
     *   "trained in France") and the places listed right after them ("excluding Ireland and
     *   France"), up to a clause break (punctuation or a `clause_breaks` word). A negated place
     *   is neither located nor named.
     *
     * @return array{located: list<string>, named: list<string>, negated: list<string>}
     */
    public function placesIn(string $text): array
    {
        $out = ['located' => [], 'named' => [], 'negated' => []];
        foreach (preg_split('/[,;:.!?()\[\]\x{060C}\x{061B}]+/u', self::unitedStates($text)) ?: [] as $clause) {
            $tokens = IdentityTokens::sequence($clause);
            $n = count($tokens);
            $lastEnd = null;   // the token after the last place located (a list continues it)
            $negFrom = null;   // the token after the last negation word
            $negEnd = null;    // the token after the last negated place (a list continues it)
            for ($i = 0; $i < $n; $i++) {
                $t = $tokens[$i];
                if (isset($this->words['clause_breaks'][$t])) { $lastEnd = $negFrom = $negEnd = null; continue; }
                // A negation that is also a location word in another language (Spanish "no",
                // Portuguese "no" = "in the") is the location word when a place follows it.
                if (isset($this->words['not_before'][$t]) && !(isset($this->words['before'][$t]) && $i + 1 < $n && $this->placeAt($tokens, $i + 1) !== null)) {
                    $negFrom = $i + 1;
                    continue;
                }
                $m = $this->placeAt($tokens, $i);
                $demonym = false;
                if ($m === null) {
                    $code = $this->demonymAt($tokens, $i, $len);
                    if ($code === null) { continue; }
                    $m = [$len, [$code], false];
                    $demonym = true;
                }
                [$len, $codes, $ambiguous] = $m;
                // A place listed right after a negated one ("Ireland and France") is negated too.
                $between = $negEnd !== null && $i >= $negEnd ? array_slice($tokens, $negEnd, $i - $negEnd) : null;
                $negated = ($negFrom !== null && $i >= $negFrom && $i - $negFrom <= self::NEGATED_GAP)
                    || ($between !== null && $between !== [] && array_filter($between, fn(string $w): bool => !isset($this->words['and'][$w]) && !isset($this->words['linkers'][$w])) === []);
                if ($negated) {
                    if (!$ambiguous) { array_push($out['negated'], ...$codes); }
                    $negEnd = $i + $len;
                    $negFrom = null;
                    $i += $len - 1;
                    continue;
                }
                if (!$ambiguous) { array_push($out['named'], ...$codes); }
                if (!$demonym) {
                    $j = $i - 1;
                    while ($j >= 0 && isset($this->words['linkers'][$tokens[$j]])) { $j--; }
                    $taken = $j >= 0 && (isset($this->words['before'][$tokens[$j]])
                        || (isset($this->words['and'][$tokens[$j]]) && $lastEnd !== null && $lastEnd === $j));
                    if ($taken && !$ambiguous) {
                        array_push($out['located'], ...$codes);
                        $lastEnd = $i + $len;
                    }
                }
                $i += $len - 1;
            }
        }
        $out = array_map(static fn(array $c): array => array_values(array_unique($c)), $out);
        $out['named'] = array_values(array_unique(array_merge($out['located'], $out['named'])));
        return $out;
    }

    /** The country a demonym starting at token $i names ($len set to its tokens), or null. */
    private function demonymAt(array $tokens, int $i, ?int &$len): ?string
    {
        for ($l = min(3, count($tokens) - $i); $l >= 1; $l--) {
            $w = implode(' ', array_slice($tokens, $i, $l));
            if (isset($this->demonyms[$w])) { $len = $l; return $this->demonyms[$w]; }
        }
        return null;
    }

    /** "US" and "U.S." written in capitals are the United States (folded, "us" is a word). */
    private static function unitedStates(string $text): string
    {
        return preg_replace('/(?<![\p{L}\p{N}])U\.?S\.?(?:A\.?)?(?![\p{L}\p{N}])/u', ' USA ', $text) ?? $text;
    }

    /**
     * The countries free text names, in reading order: each match with its code, the name as
     * found, and whether the name is ambiguous. Region names are not matched.
     *
     * @return list<array{code: string, name: string, ambiguous: bool}>
     */
    public function inText(string $text): array
    {
        $tokens = IdentityTokens::sequence($text);
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            for ($len = min(self::MAX_NAME_TOKENS, $n - $i); $len >= 1; $len--) {
                $name = implode(' ', array_slice($tokens, $i, $len));
                if (!isset($this->byName[$name])) { continue; }
                if ($i > 0 && isset($this->notAfter[$tokens[$i - 1]])) { break; }
                foreach ($this->byName[$name] as $code) {
                    $out[] = ['code' => $code, 'name' => $name, 'ambiguous' => isset($this->ambiguous[$name])];
                }
                $i += $len - 1;
                break;
            }
        }
        return $out;
    }

    /** The country a whole text is the name of (folded, every token), or null. Ambiguous names are not. */
    public function named(string $text): ?string
    {
        $name = implode(' ', IdentityTokens::sequence($text));
        $codes = $this->byName[$name] ?? [];
        return count($codes) === 1 && !isset($this->ambiguous[$name]) ? $codes[0] : null;
    }

    /**
     * The other members of the country's national numbering plan (countries.json national_dialling, one group per plan:
     * France and its overseas departments and collectivities, each with a phone code of its own, dial one another's
     * numbers nationally: "0590", "0262" in a search for France, "01" in a search for Reunion): [] for most countries.
     *
     * @return list<string> ISO2 codes
     */
    public function dialledNationally(string $code): array
    {
        return $this->nationalDialling[strtoupper(trim($code))] ?? [];
    }

    /** The country a host's country-code domain names (its last label: shop.example.fr, or uk of shop.example.co.uk), or null for a generic one. */
    public function ofHost(string $host): ?string
    {
        $host = strtolower(rtrim(trim($host), '.'));
        $dot = strrpos($host, '.');
        if ($dot === false) { return null; }
        return $this->byTld[substr($host, $dot + 1)] ?? null;
    }

    /** @return list<string> the non-empty parts of a location */
    private function parts(mixed $location): array
    {
        $out = [];
        foreach ((array) $location as $item) {
            if (!is_scalar($item)) { continue; }
            foreach (preg_split('/[,;|\/]+/', (string) $item) ?: [] as $part) {
                $part = trim($part);
                if ($part !== '') { $out[] = $part; }
            }
        }
        return $out;
    }

    /** @return ?list<string> the countries one location part names (regions first), null when none */
    private function partCodes(string $part): ?array
    {
        if (preg_match('/^[A-Za-z]{2}$/', $part) === 1) {
            $code = strtoupper($part);
            if (isset($this->regions[$code])) { return $this->regions[$code]; }
            if (isset($this->codeAliases[$code])) { return [$this->codeAliases[$code]]; }
            return isset($this->codes[$code]) ? [$code] : null;
        }
        $f = implode(' ', IdentityTokens::sequence($part));
        return $this->regions[$f] ?? $this->byName[$f] ?? null;
    }

    /** @return ?array{0: int, 1: list<string>, 2: bool} the place (region or country) starting at token $i: [tokens, codes, ambiguous] */
    private function placeAt(array $tokens, int $i): ?array
    {
        $n = count($tokens);
        for ($len = min(self::MAX_NAME_TOKENS, $n - $i); $len >= 1; $len--) {
            $name = implode(' ', array_slice($tokens, $i, $len));
            if (isset($this->regions[$name]) && preg_match('/^[a-z]{2}$/', $name) !== 1) { return [$len, $this->regions[$name], false]; }
            if (isset($this->byName[$name])) {
                if ($i > 0 && isset($this->notAfter[$tokens[$i - 1]])) { return null; }
                return [$len, $this->byName[$name], isset($this->ambiguous[$name])];
            }
        }
        return null;
    }
}
