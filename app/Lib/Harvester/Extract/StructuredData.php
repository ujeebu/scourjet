<?php
namespace App\Lib\Harvester\Extract;

/**
 * Deterministic structured-data extraction from a page's HTML: schema.org JSON-LD
 * (`Product`/`Offer`), microdata (`itemprop=`), and OpenGraph product tags, which shops emit for
 * search engines, so name, price, availability and sku are present in the static HTML (no LLM,
 * no JS rendering needed); and the name of the entity a page describes (entityName). Returns
 * only the keys it finds.
 *
 * @return array{name?:string,price?:string,availability?:string,sku?:string}
 */
final class StructuredData
{
    /** @return array<string,string> */
    public static function product(string $html): array
    {
        $out = [];
        foreach (self::jsonLdNodes($html) as $node) {
            if (!self::isProduct($node)) {
                continue;
            }
            $out['name'] ??= self::str($node['name'] ?? null);
            $out['sku'] ??= self::str($node['sku'] ?? $node['mpn'] ?? $node['gtin13'] ?? $node['gtin'] ?? null);
            $offer = $node['offers'] ?? null;
            if (is_array($offer)) {
                $offer = array_is_list($offer) ? ($offer[0] ?? []) : $offer;
                $out['price'] ??= self::str($offer['price'] ?? $offer['lowPrice'] ?? ($offer['priceSpecification']['price'] ?? null));
                $out['availability'] ??= self::availability(self::str($offer['availability'] ?? null));
            }
        }
        // microdata / OpenGraph fallbacks
        $out['price'] ??= self::first($html, [
            '/itemprop=["\']price["\'][^>]*content=["\']([^"\']+)["\']/i',
            '/property=["\']product:price:amount["\'][^>]*content=["\']([^"\']+)["\']/i',
            '/itemprop=["\']price["\'][^>]*>\s*([0-9][\d  .,]{1,})/iu',
        ]);
        $out['sku'] ??= self::first($html, [
            '/itemprop=["\']sku["\'][^>]*content=["\']([^"\']+)["\']/i',
            '/itemprop=["\']sku["\'][^>]*>\s*([^<]{1,40})</i',
        ]);
        $out['availability'] ??= self::availability(self::first($html, [
            '/itemprop=["\']availability["\'][^>]*href=["\']([^"\']+)["\']/i',
            '/property=["\']product:availability["\'][^>]*content=["\']([^"\']+)["\']/i',
            '/itemprop=["\']availability["\'][^>]*>\s*([^<]{2,40})</iu',
        ]));
        return array_filter($out, static fn($v) => $v !== null && $v !== '');
    }

    /**
     * The name of the entity a page's JSON-LD describes, or null. A node is a candidate when it
     * carries a name (a listed name key, or the schema's identity field) and is neither a page
     * node, an entity part (isPageNode), nor another node's part: one referenced under a part key
     * (publisher, organizer, hiringOrganization, seller, author …; by @id or by name). Candidates
     * rank by, in order:
     *  1. a @type matching the search's entity (a word of the type and a word of $entity, one the
     *     start of the other, 4 letters or more);
     *  2. the most keys naming the schema's wanted fields (InlineKeys, field_synonyms.json);
     *  3. a generic entity type, Organization and Person types (low_rank) below other types;
     *  4. page order.
     * The type lists are data (app/Config/structured_data_types.json).
     *
     * @param array $schema the search's fields
     * @param string $entity what the search looks for, in words (its objective)
     */
    public static function entityName(string $html, array $schema = [], string $entity = ''): ?string
    {
        $nameKeys = self::typeList('name_keys');
        $fields = [];
        foreach ($schema as $f) {
            if (is_array($f) || $f instanceof \App\Lib\Harvester\Field) {
                $fields[] = $f;
                [$n, , $role] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
                if ($role === 'identity' && $n !== '') {
                    $nameKeys[] = $n;
                }
            }
        }
        $keys = new \App\Lib\Harvester\Read\InlineKeys($fields);
        $wanted = self::words($entity);
        $nodes = self::jsonLdNodes($html);
        [$partIds, $partNames] = self::parts($nodes);
        $best = null;
        $bestRank = null;
        foreach ($nodes as $node) {
            if (self::rawTypes($node) === [] || self::isPageNode($node) || isset($partIds[(string) ($node['@id'] ?? "\0")])) {
                continue;
            }
            $name = null;
            foreach ($nameKeys as $k) {
                $name ??= self::str($node[$k] ?? null);
            }
            if ($name === null || isset($partNames[mb_strtolower($name)])) {
                continue;
            }
            $count = 0;
            foreach ($node as $k => $v) {
                $count += is_string($k) && !str_starts_with($k, '@') && $v !== null && $v !== '' && $v !== [] && $keys->match($k) !== null ? 1 : 0;
            }
            $tier = self::typesMatch($node, 'low_rank') ? 0 : (self::typesMatch($node, 'entity') ? 2 : 1);
            $rank = [self::matchesEntity(self::rawTypes($node), $wanted) ? 1 : 0, $count, $tier];
            if ($bestRank === null || $rank > $bestRank) {
                [$best, $bestRank] = [$name, $rank];
            }
        }
        return $best;
    }

    /**
     * The @ids and names of the nodes referenced under a part key of another node.
     *
     * @param list<array<string,mixed>> $nodes
     * @return array{0: array<string,true>, 1: array<string,true>}
     */
    private static function parts(array $nodes): array
    {
        $partKeys = array_flip(array_map('strtolower', self::typeList('part_keys')));
        $ids = [];
        $names = [];
        foreach ($nodes as $node) {
            foreach ($node as $k => $v) {
                if (!is_string($k) || !isset($partKeys[strtolower($k)]) || !is_array($v)) {
                    continue;
                }
                foreach (array_is_list($v) ? $v : [$v] as $ref) {
                    if (!is_array($ref)) {
                        continue;
                    }
                    if (isset($ref['@id']) && is_scalar($ref['@id'])) {
                        $ids[(string) $ref['@id']] = true;
                    }
                    if (($n = self::str($ref['name'] ?? null)) !== null) {
                        $names[mb_strtolower($n)] = true;
                    }
                }
            }
        }
        return [$ids, $names];
    }

    /**
     * True for a node that describes the page or site, or only a part of an entity (never an
     * entry): one of its types is listed as such, or ends with one (MedicalWebPage).
     */
    public static function isPageNode(array $node): bool
    {
        return self::typesMatch($node, 'not_entity');
    }

    /**
     * True when one of the node's @types is in the list $which, or ends with a listed type's
     * words (MedicalWebPage ends with WebPage, MedicalBusiness with Business; RealEstate does not
     * end with State).
     */
    private static function typesMatch(array $node, string $which): bool
    {
        return self::typesIn($node, self::typeList($which));
    }

    /** True when one of the node's @types is one of $listed, or ends with a listed type's words. @param list<string> $listed */
    private static function typesIn(array $node, array $listed): bool
    {
        foreach (self::rawTypes($node) as $t) {
            $words = self::words($t);
            foreach ($listed as $listed1) {
                $listed1 = (string) $listed1;
                $lw = self::words($listed1);
                if ($lw !== [] && count($lw) <= count($words) && array_slice($words, -count($lw)) === $lw) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> a node's @type values as written */
    private static function rawTypes(array $node): array
    {
        $t = $node['@type'] ?? [];
        return array_values(array_filter(array_map(static fn($x): string => is_scalar($x) ? trim((string) $x) : '', is_array($t) ? $t : [$t])));
    }

    /** @param list<string> $types @param list<string> $wanted */
    private static function matchesEntity(array $types, array $wanted): bool
    {
        foreach ($types as $t) {
            foreach (self::words($t) as $tw) {
                foreach ($wanted as $w) {
                    if (min(mb_strlen($tw), mb_strlen($w)) >= 4 && (str_starts_with($w, $tw) || str_starts_with($tw, $w))) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /** @return list<string> lower-cased words: split on case changes and on anything but letters and digits */
    private static function words(string $s): array
    {
        return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower((string) preg_replace('/(?<=\p{Ll})(?=\p{Lu})/u', ' ', $s)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    /** @var array<string, list<string>>|null state => its stock words, in order */
    private static ?array $availability = null;

    /** @return array<string, list<string>> the stock words of app/Config/structured_data_types.json, by state in order */
    private static function availabilityWords(): array
    {
        if (self::$availability === null) {
            self::$availability = [];
            foreach ((array) (self::config()['availability'] ?? []) as $a) {
                if (is_array($a) && isset($a['state'])) {
                    self::$availability[(string) $a['state']] = array_values(array_map(static fn($w): string => mb_strtolower((string) $w), (array) ($a['words'] ?? [])));
                }
            }
        }
        return self::$availability;
    }

    /** @return array<string,mixed> app/Config/structured_data_types.json */
    private static function config(): array
    {
        static $json = null;
        return $json ??= (array) json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/structured_data_types.json'), true);
    }

    /** @return list<string> a list of app/Config/structured_data_types.json, as written */
    private static function typeList(string $which): array
    {
        return array_values(array_map('strval', (array) (self::config()[$which] ?? [])));
    }

    /**
     * The date the entity ($entity: its name) carries in the page's structured data
     * (app/Config/structured_data_types.json `dates`): the JSON-LD node that names it (its name or
     * headline; a node of its own or a page node's mainEntity), of a listed kind, by its kind's keys in order; else, on a page titled with its name
     * (og:title) whose og:type says it is an article, its publication date meta tag. Null when the
     * page gives none. The value as written (an ISO date or date-time).
     */
    public static function ownDate(string $html, string $entity): ?string
    {
        $dates = (array) (self::config()['dates'] ?? []);
        $named = false;
        $nodes = [];
        foreach (self::jsonLdNodes($html) as $n) {
            if (!self::isPageNode($n)) { $nodes[] = $n; continue; }
            // A page node's main entity is the entity the page is about (WebPage.mainEntity: a paper's page).
            $main = $n['mainEntity'] ?? null;
            foreach (is_array($main) ? (array_is_list($main) ? $main : [$main]) : [] as $m) {
                if (is_array($m)) { $nodes[] = $m; }
            }
        }
        foreach ($nodes as $n) {
            if (self::isPageNode($n)) { continue; }
            if (!self::names($n, $entity)) { continue; }   // another entity's node (a related article, an event the page lists)
            $named = true;
            foreach ((array) ($dates['jsonld'] ?? []) as $kind) {
                if (!is_array($kind) || !self::typesIn($n, array_map('strval', (array) ($kind['types'] ?? [])))) { continue; }
                foreach ((array) ($kind['keys'] ?? []) as $k) {
                    $v = $n[(string) $k] ?? null;
                    if (is_string($v) && trim($v) !== '') { return trim($v); }
                }
                return null;   // the entity's node is of a listed kind and gives no date: no other date stands in
            }
        }
        if ($named) { return null; }   // the entity's own node gives no date of its kind: no page date stands in
        $title = self::meta($html, 'og:title');
        if ($title === null || !self::sameName($title, $entity)) { return null; }   // the page's meta are the entity's only on a page titled with its name
        $ogType = self::meta($html, 'og:type');
        if ($ogType === null || !in_array(mb_strtolower($ogType), array_map('strval', (array) ($dates['article_types'] ?? [])), true)) {
            return null;
        }
        foreach ((array) ($dates['meta'] ?? []) as $name) {
            $v = self::meta($html, (string) $name);
            if ($v !== null) { return $v; }
        }
        return null;
    }

    /** True when the node's name or headline is the entity's name. */
    private static function names(array $node, string $entity): bool
    {
        foreach (['name', 'headline', 'alternativeHeadline'] as $k) {
            if (is_string($node[$k] ?? null) && self::sameName($node[$k], $entity)) { return true; }
        }
        return false;
    }

    /** Two names alike once folded (case, accents, punctuation, spacing), or one holding the other whole (a site's suffix on a title). */
    private static function sameName(string $a, string $b): bool
    {
        $fa = \App\Lib\Harvester\Entity\IdentityTokens::fold($a);
        $fb = \App\Lib\Harvester\Entity\IdentityTokens::fold($b);
        if ($fa === '' || $fb === '') { return false; }
        return $fa === $fb || str_contains(" $fa ", " $fb ") || str_contains(" $fb ", " $fa ");
    }

    /** The content of the page's meta tag whose property or name is $name (null when none or empty). */
    private static function meta(string $html, string $name): ?string
    {
        $q = preg_quote($name, '#');
        if (preg_match('#<meta\b[^>]*\b(?:property|name|itemprop)\s*=\s*["\']' . $q . '["\'][^>]*\bcontent\s*=\s*["\']([^"\']*)["\']#i', $html, $m)
            || preg_match('#<meta\b[^>]*\bcontent\s*=\s*["\']([^"\']*)["\'][^>]*\b(?:property|name|itemprop)\s*=\s*["\']' . $q . '["\']#i', $html, $m)) {
            $v = trim(html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            return $v !== '' ? $v : null;
        }
        return null;
    }

    /** @return list<array<string,mixed>> flattened JSON-LD nodes (handles @graph + arrays) */
    public static function jsonLdNodes(string $html): array
    {
        $nodes = [];
        if (preg_match_all('#<script[^>]+type=["\']application/ld\+json["\'][^>]*>(.*?)</script>#is', $html, $m)) {
            foreach ($m[1] as $blob) {
                $d = json_decode(trim($blob), true);
                if (!is_array($d)) {
                    continue;
                }
                foreach ((isset($d['@graph']) && is_array($d['@graph']) ? $d['@graph'] : (array_is_list($d) ? $d : [$d])) as $n) {
                    if (is_array($n)) {
                        $nodes[] = $n;
                    }
                }
            }
        }
        return $nodes;
    }

    /** @param array<string,mixed> $node */
    private static function isProduct(array $node): bool
    {
        return array_filter(self::rawTypes($node), static fn(string $t): bool => stripos($t, 'product') !== false) !== [];
    }

    private static function availability(?string $raw): ?string
    {
        if ($raw === null || $raw === '') {
            return null;
        }
        $v = mb_strtolower($raw);
        foreach (self::availabilityWords() as $state => $words) {
            foreach ($words as $w) {
                if ($w !== '' && str_contains($v, $w)) {
                    return $state;
                }
            }
        }
        return null;
    }

    private static function str(mixed $v): ?string
    {
        if (is_array($v) || is_object($v)) {
            return null;
        }
        $s = trim((string) $v);
        return $s === '' ? null : $s;
    }

    /** @param list<string> $patterns */
    private static function first(string $html, array $patterns): ?string
    {
        foreach ($patterns as $p) {
            if (preg_match($p, $html, $m)) {
                return trim($m[1]);
            }
        }
        return null;
    }
}
