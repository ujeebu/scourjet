<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{EntityIndex, IdentityTokens, Normalizer};

/**
 * Rows that may be one entity although the matcher keeps them apart (EntityResolver: a thin name on a shared website needs a
 * second signal, two names at one address are two entities to it), offered on the workbook's duplicates line beside its pairs
 * (DuplicateCheck: "2 rows may be duplicates · Review") for the person to merge or keep apart. Never merged on their own:
 * - the same website: two rows shown (none cut) giving one own website, read the same whatever its scheme, its "www.", a
 *   trailing slash or its case ("http://www.climbing-hall.example", "https://www.climbing-hall.example/"), its path kept (a
 *   brand's site gives each branch a page of its own), unless their street addresses tell them apart (two branches);
 * - the same street address: two rows giving the very same full address (its street, number, postcode and place, as
 *   IdentityTokens::place reads them, a country or a city in any language one), unless their own websites differ (two firms
 *   in one building).
 * A website or an address more than MAX_ROWS rows share is a brand's or a building's: none of its pairs is offered. Pairs the
 * rules merge already, or the person dismissed (DuplicateCheck), are left out. Local, no AI, no credits.
 */
final class LikelyDuplicates
{
    public const WEBSITE = 'website';
    public const ADDRESS = 'address';

    /** Most rows one website or one street address may be shared by for its pairs to be offered. */
    public const MAX_ROWS = 3;

    /**
     * @param list<DatasetRow> $rows the dataset's rows, cut ones included (a cut row is in no pair)
     * @param array<string, true> $skip DuplicateCheck::pairKey => true: the pairs not to offer (merged by the rules, dismissed)
     * @return list<array{0: string, 1: string, 2: string, 3: string}> [the earlier row, the later row, why (WEBSITE|ADDRESS),
     *         the value they share as the earlier row gives it], in the rows' arrival order
     */
    public static function pairs(Dataset $ds, array $rows, array $skip = []): array
    {
        $shown = array_values(array_filter(Workbook::arrivalOrder($rows), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        if (count($shown) < 2) { return []; }
        $normalizer = new Normalizer(Normalizer::regionsFrom($ds->sources['serp_location'] ?? null), EntityIndex::listingHostsOf($rows, $ds->schema));
        $sites = Normalizer::websiteFieldNames($ds->schema);
        $places = Normalizer::localityFieldNames($ds->schema);
        $site = [];
        $street = [];
        $groups = [self::WEBSITE => [], self::ADDRESS => []];
        foreach ($shown as $r) {
            $site[$r->id] = self::siteOf($r, $sites, $normalizer);
            $street[$r->id] = self::streetOf($r, $places);
            if ($site[$r->id] !== null) { $groups[self::WEBSITE][$site[$r->id][0]][] = $r; }
            if ($street[$r->id] !== null) { $groups[self::ADDRESS][$street[$r->id][0]][] = $r; }
        }
        $out = [];
        $seen = $skip;
        foreach ($groups as $why => $byKey) {
            foreach ($byKey as $members) {
                if (count($members) < 2 || count($members) > self::MAX_ROWS) { continue; }
                foreach ($members as $i => $a) {
                    foreach (array_slice($members, $i + 1) as $b) {
                        $key = DuplicateCheck::pairKey($a->id, $b->id);
                        if (isset($seen[$key])) { continue; }
                        // Two branches of one brand on its site (two street addresses), two firms in one building (two sites).
                        if ($why === self::WEBSITE && $street[$a->id] !== null && $street[$b->id] !== null && $street[$a->id][0] !== $street[$b->id][0]) { continue; }
                        if ($why === self::ADDRESS && $site[$a->id] !== null && $site[$b->id] !== null && $site[$a->id][0] !== $site[$b->id][0]) { continue; }
                        $seen[$key] = true;
                        $out[] = [$a->id, $b->id, $why, $why === self::WEBSITE ? $site[$a->id][1] : $street[$a->id][1]];
                    }
                }
            }
        }
        return $out;
    }

    /**
     * The pairs as Review lists them: each row's name and the hosts it was seen on, why, and the value they share.
     *
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $pairs
     * @param list<DatasetRow> $rows the dataset's rows
     * @return list<array{a: string, b: string, why: string, value: string, identities: array{0: string, 1: string}, hosts: array{0: list<string>, 1: list<string>}}>
     */
    public static function describe(array $pairs, array $rows, Dataset $ds): array
    {
        $byId = [];
        foreach ($rows as $r) { $byId[$r->id] = $r; }
        $id = Normalizer::identityFieldName($ds->schema);
        $name = static fn(DatasetRow $r): string => $id !== null && is_scalar($r->fields[$id] ?? null) ? (string) $r->fields[$id] : '';
        $hosts = static function (DatasetRow $r): array {
            $out = [];
            foreach (array_filter([$r->source, ...$r->sources], 'is_array') as $s) {
                $h = strtolower((string) ($s['host'] ?? '') ?: (string) (parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST) ?: ''));
                $h = str_starts_with($h, 'www.') ? substr($h, 4) : $h;
                if ($h !== '') { $out[$h] = true; }
            }
            return array_map('strval', array_keys($out));
        };
        $out = [];
        foreach ($pairs as $p) {
            $a = $byId[(string) ($p[0] ?? '')] ?? null;
            $b = $byId[(string) ($p[1] ?? '')] ?? null;
            if ($a === null || $b === null) { continue; }
            $out[] = ['a' => $a->id, 'b' => $b->id, 'why' => (string) ($p[2] ?? ''), 'value' => (string) ($p[3] ?? ''),
                'identities' => [$name($a), $name($b)], 'hosts' => [$hosts($a), $hosts($b)]];
        }
        return $out;
    }

    /**
     * A row's own website, as its identity: the host without "www." and the path without its trailing slash, the query kept,
     * all in lower case; null when it gives none (or only a listing's, a social profile's: Normalizer::website).
     *
     * @param list<string> $fields the schema's website columns
     * @return array{0: string, 1: string}|null [its key, the value as the row gives it]
     */
    public static function siteOf(DatasetRow $r, array $fields, ?Normalizer $normalizer = null): ?array
    {
        $normalizer ??= new Normalizer();
        foreach ($fields as $f) {
            $v = $r->fields[$f] ?? null;
            if (!is_string($v) || trim($v) === '' || $normalizer->website($v) === null) { continue; }
            $url = $normalizer->url($v);
            if ($url !== null) { return [mb_strtolower($url), trim($v)]; }
        }
        return null;
    }

    /**
     * A row's street address, as its identity: the place words of its address (IdentityTokens::place: case, punctuation and
     * the language of a country or a city aside), when they name a street with its number (a word and a token with a digit,
     * three words or more); null when it gives none (a city alone, a district).
     *
     * @param list<string> $fields the schema's place columns
     * @return array{0: string, 1: string}|null [its key, the value as the row gives it]
     */
    public static function streetOf(DatasetRow $r, array $fields): ?array
    {
        foreach ($fields as $f) {
            $v = $r->fields[$f] ?? null;
            if (!is_string($v) || trim($v) === '') { continue; }
            $tokens = array_values(array_unique(IdentityTokens::place($v)));
            $numbered = array_filter($tokens, static fn(string $t): bool => preg_match('/\d/', $t) === 1) !== [];
            $worded = array_filter($tokens, static fn(string $t): bool => preg_match('/^\p{L}{3,}$/u', $t) === 1) !== [];
            if (count($tokens) < 3 || !$numbered || !$worded) { continue; }
            sort($tokens);
            return [implode(' ', $tokens), trim($v)];
        }
        return null;
    }
}
