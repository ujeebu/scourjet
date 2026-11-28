<?php
namespace App\Lib\Harvester\Read;

/**
 * Where a page says it is: its title, its breadcrumbs (a breadcrumb list in its structured data,
 * or an element named breadcrumb by class or label) and the postal addresses of the page's MAIN
 * entity in its structured data (microdata addressCountry too), with their countries. The main
 * entity (JSON-LD): the web page's mainEntity or about when it names one; else the top-level
 * (or @graph) nodes that are not the page, the site or its publisher (a node any other names as
 * publisher, isPartOf, provider, author...; an Organization unless its name is the row's),
 * preferring the one whose name is the row's. References may be strings. Nested nodes are never
 * read. Text only: nothing is judged here.
 */
final class PageLocation
{
    /** Longest text kept for a title or a breadcrumb trail, in characters. */
    private const MAX_TEXT = 300;

    /** Most addresses kept from one page. */
    private const MAX_ADDRESSES = 20;

    /** Types of a node that is the page itself (or the site), not what the page is about. */
    private const PAGE_TYPES = ['webpage', 'itempage', 'profilepage', 'collectionpage', 'aboutpage', 'contactpage', 'website', 'searchresultspage', 'medicalwebpage', 'faqpage', 'qapage'];

    /** Types an organization behind a site is written with: one only counts when it is not the site's. */
    private const ORGANIZATION_TYPES = ['organization', 'corporation'];

    /** Properties naming who publishes or hosts the page, never what it is about. */
    private const PUBLISHER_KEYS = ['publisher', 'isPartOf', 'provider', 'author', 'creator', 'copyrightHolder', 'sourceOrganization', 'organizer', 'funder', 'sponsor'];

    /**
     * @param ?string $entityName the row's name, to tell the page's own entity among several
     * @return array{title: string, breadcrumbs: list<string>, addresses: list<string>, countries: list<string>}
     */
    public static function of(string $html, ?string $entityName = null): array
    {
        $out = ['title' => '', 'breadcrumbs' => [], 'addresses' => [], 'countries' => []];
        if (trim($html) === '') { return $out; }
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) === 1) {
            $out['title'] = self::clean($m[1]);
        }
        $nodes = [];
        if (preg_match_all('#<script[^>]+type\s*=\s*["\']?application/ld\+json["\']?[^>]*>(.*?)</script>#is', $html, $mm) > 0) {
            foreach ($mm[1] as $json) {
                $data = json_decode(html_entity_decode(trim($json), ENT_QUOTES | ENT_HTML5, 'UTF-8'), true);
                if (is_array($data)) { self::topLevel($data, $nodes); }
            }
        }
        foreach (self::mainEntities($nodes, $out, $entityName) as $node) {
            if (array_key_exists('address', $node)) { self::address($node['address'], $out); }
            if (in_array('postaladdress', self::types($node), true)) { self::address($node, $out); }
        }
        self::fromMarkup($html, $out);
        $out['breadcrumbs'] = array_values(array_unique(array_filter($out['breadcrumbs'])));
        $out['addresses'] = array_slice(array_values(array_unique(array_filter($out['addresses']))), 0, self::MAX_ADDRESSES);
        $out['countries'] = array_values(array_unique(array_filter($out['countries'])));
        return $out;
    }

    /** The top-level JSON-LD nodes: a document's, a list's items, a @graph's members. */
    private static function topLevel(array $data, array &$nodes): void
    {
        if (array_is_list($data)) {
            foreach ($data as $one) { if (is_array($one)) { self::topLevel($one, $nodes); } }
            return;
        }
        if (is_array($data['@graph'] ?? null)) {
            foreach ($data['@graph'] as $one) { if (is_array($one)) { self::topLevel($one, $nodes); } }
        }
        if (isset($data['@type'])) { $nodes[] = $data; }
    }

    /**
     * The page's main entities among the top-level nodes (see the class comment); breadcrumb
     * lists are read on the way.
     *
     * @param list<array> $nodes
     * @return list<array>
     */
    private static function mainEntities(array $nodes, array &$out, ?string $entityName): array
    {
        $byId = [];
        foreach ($nodes as $n) { if (is_string($n['@id'] ?? null)) { $byId[$n['@id']] = $n; } }
        $resolve = static fn(array $ref): ?array => is_string($ref['@id'] ?? null) && count($ref) === 1 ? ($byId[$ref['@id']] ?? null) : $ref;
        $mains = [];
        $publishers = [];   // @id or name => true
        foreach ($nodes as $n) {
            $types = self::types($n);
            // Whoever any node names as its publisher, host or author is never the page's entity.
            foreach (self::PUBLISHER_KEYS as $k) {
                foreach (self::refs($n[$k] ?? null) as $ref) {
                    if (is_string($ref['@id'] ?? null)) { $publishers[$ref['@id']] = true; }
                    if (is_scalar($ref['name'] ?? null)) { $publishers['name:' . mb_strtolower((string) $ref['name'])] = true; }
                }
            }
            if (in_array('breadcrumblist', $types, true)) { self::breadcrumbs($n, $out); continue; }
            if (array_intersect($types, self::PAGE_TYPES) === []) { continue; }
            if (is_array($n['breadcrumb'] ?? null)) { self::breadcrumbs($resolve($n['breadcrumb']) ?? $n['breadcrumb'], $out); }
            foreach (['mainEntity', 'about'] as $k) {
                foreach (self::refs($n[$k] ?? null) as $ref) {
                    $node = $resolve($ref);
                    if ($node !== null && array_intersect(self::types($node), self::PAGE_TYPES) === []) { $mains[] = $node; }
                }
            }
        }
        if ($mains !== []) { return $mains; }
        $candidates = [];
        foreach ($nodes as $n) {
            $types = self::types($n);
            if (array_intersect($types, [...self::PAGE_TYPES, 'breadcrumblist']) !== []) { continue; }
            if (isset($publishers[(string) ($n['@id'] ?? '')]) || (is_scalar($n['name'] ?? null) && isset($publishers['name:' . mb_strtolower((string) $n['name'])]))) { continue; }
            if (array_intersect($types, self::ORGANIZATION_TYPES) !== []) {
                // An organization is the site's unless it is the row itself (its name is the row's).
                $isRow = $entityName !== null && is_scalar($n['name'] ?? null) && self::sameName((string) $n['name'], $entityName);
                if (!$isRow) { continue; }
            }
            $candidates[] = $n;
        }
        if ($entityName !== null && trim($entityName) !== '') {
            $named = array_values(array_filter($candidates, static fn(array $n): bool => is_scalar($n['name'] ?? null) && self::sameName((string) $n['name'], $entityName)));
            if ($named !== []) { return $named; }
        }
        return $candidates;
    }

    /** @return list<array> a property's values as nodes or references (a string is an @id reference) */
    private static function refs(mixed $v): array
    {
        if (is_string($v) && $v !== '') { return [['@id' => $v]]; }
        if (!is_array($v)) { return []; }
        $out = [];
        foreach (array_is_list($v) ? $v : [$v] as $one) {
            if (is_array($one)) { $out[] = $one; } elseif (is_string($one) && $one !== '') { $out[] = ['@id' => $one]; }
        }
        return $out;
    }

    /** @return list<string> a node's types, lowercase */
    private static function types(array $node): array
    {
        return array_map('strtolower', array_map('strval', array_filter((array) ($node['@type'] ?? null), 'is_scalar')));
    }

    /** Two names of one entity: most of the shorter one's words of 3 letters or more are the other's. */
    private static function sameName(string $a, string $b): bool
    {
        $words = static fn(string $s): array => array_values(array_unique(array_filter(\App\Lib\Harvester\Entity\IdentityTokens::sequence($s), static fn(string $t): bool => mb_strlen($t) >= 3)));
        [$x, $y] = [$words($a), $words($b)];
        if ($x === [] || $y === []) { return false; }
        if (count($x) > count($y)) { [$x, $y] = [$y, $x]; }
        return count(array_intersect($x, $y)) >= (2 / 3) * count($x);
    }

    private static function breadcrumbs(array $node, array &$out): void
    {
        $names = [];
        foreach ((array) ($node['itemListElement'] ?? []) as $item) {
            if (!is_array($item)) { continue; }
            $name = $item['name'] ?? (is_array($item['item'] ?? null) ? ($item['item']['name'] ?? null) : null);
            if (is_scalar($name)) { $names[] = self::clean((string) $name); }
        }
        if ($names !== []) { $out['breadcrumbs'][] = mb_substr(implode(' > ', $names), 0, self::MAX_TEXT); }
    }

    private static function address(mixed $a, array &$out): void
    {
        if (is_string($a)) {
            $out['addresses'][] = self::clean($a);
            return;
        }
        if (!is_array($a)) { return; }
        if (array_is_list($a)) {
            foreach ($a as $one) { self::address($one, $out); }
            return;
        }
        $country = $a['addressCountry'] ?? null;
        if (is_array($country)) { $country = $country['name'] ?? ($country['identifier'] ?? null); }
        if (is_scalar($country) && trim((string) $country) !== '') { $out['countries'][] = self::clean((string) $country); }
        $parts = [];
        foreach (['streetAddress', 'addressLocality', 'addressRegion', 'postalCode'] as $k) {
            if (is_scalar($a[$k] ?? null) && trim((string) $a[$k]) !== '') { $parts[] = self::clean((string) $a[$k]); }
        }
        if (is_scalar($country) && trim((string) $country) !== '') { $parts[] = self::clean((string) $country); }
        if ($parts !== []) { $out['addresses'][] = implode(', ', $parts); }
    }

    /** Breadcrumb elements and microdata countries in the markup. */
    private static function fromMarkup(string $html, array &$out): void
    {
        if (stripos($html, 'breadcrumb') === false && stripos($html, 'addressCountry') === false) { return; }
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) { return; }
        $xp = new \DOMXPath($doc);
        $lower = "translate(%s,'ABCDEFGHIJKLMNOPQRSTUVWXYZ','abcdefghijklmnopqrstuvwxyz')";
        $query = sprintf("//*[contains(%s,'breadcrumb') or contains(%s,'breadcrumb') or contains(%s,'breadcrumb')]",
            sprintf($lower, '@class'), sprintf($lower, '@aria-label'), sprintf($lower, '@id'));
        foreach ($xp->query($query) ?: [] as $i => $node) {
            if ($i >= 3) { break; }
            $items = [];
            foreach ($xp->query('.//li|.//a', $node) ?: [] as $item) { $items[] = self::clean($item->textContent); }
            $text = $items !== [] ? implode(' > ', array_values(array_unique(array_filter($items)))) : self::clean($node->textContent);
            $out['breadcrumbs'][] = mb_substr($text, 0, self::MAX_TEXT);
        }
        foreach ($xp->query('//*[@itemprop="addressCountry"]') ?: [] as $node) {
            $v = $node instanceof \DOMElement && $node->hasAttribute('content') ? $node->getAttribute('content') : $node->textContent;
            $out['countries'][] = self::clean($v);
        }
    }

    private static function clean(string $s): string
    {
        $s = html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr(trim(preg_replace('/\s+/u', ' ', $s) ?? $s), 0, self::MAX_TEXT);
    }

    /**
     * The countries a page places itself in: its main entity's structured address, and the
     * countries of the numbers its own text writes with their country code (non-geographic
     * ones, and those in its scripts, header, footer and navigation, aside).
     *
     * @return list<string> ISO2 codes
     */
    public static function countriesOf(string $html): array
    {
        if (trim($html) === '') { return []; }
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        $out = [];
        foreach (self::of($html)['countries'] as $c) { array_push($out, ...$countries->codesOf($c)); }
        // The numbers the page itself writes: its scripts (the site's own structured data among
        // them) and styles left out, and the page's own header, footer and navigation (a
        // publisher's office line), never an article's or a card's.
        $body = self::withoutPageChrome($html);
        if (class_exists(\libphonenumber\PhoneNumberUtil::class) && preg_match_all('/(?<![\w+])\+\d[\d\s.\-()]{6,18}\d/', strip_tags(str_replace('<', ' <', $body)), $m) > 0) {
            $util = \libphonenumber\PhoneNumberUtil::getInstance();
            foreach (array_slice(array_unique($m[0]), 0, 50) as $n) {
                try {
                    $p = $util->parse($n, 'ZZ');
                    if ($util->isValidNumber($p) && !in_array($util->getNumberType($p), [\libphonenumber\PhoneNumberType::TOLL_FREE, \libphonenumber\PhoneNumberType::SHARED_COST, \libphonenumber\PhoneNumberType::PREMIUM_RATE], true)) {
                        $r = $util->getRegionCodeForNumber($p);
                        if (is_string($r) && preg_match('/^[A-Z]{2}$/', $r) === 1) { $out[] = $r; }
                    }
                } catch (\Throwable) {}
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * The page without its scripts and styles and without its own header, footer and navigation:
     * those that are children of the body, or have the role banner, contentinfo or navigation.
     * An article's or a card's header stays.
     */
    private static function withoutPageChrome(string $html): string
    {
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $ok = $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok) {
            return preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        }
        $xp = new \DOMXPath($doc);
        $gone = $xp->query('//script|//style|//noscript|/html/body/header|/html/body/footer|/html/body/nav'
            . '|//*[@role="banner" or @role="contentinfo" or @role="navigation"]');
        foreach (iterator_to_array($gone ?: []) as $n) { $n->parentNode?->removeChild($n); }
        $body = $doc->getElementsByTagName('body')->item(0);
        return $body !== null ? (string) $doc->saveHTML($body) : (string) $doc->saveHTML();
    }
}
