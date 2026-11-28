<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Entity\{IdentityTokens, Normalizer};

/**
 * Whose a value read from a page is. A wrong value is worse than a missing one, and a correct
 * value removed is a defect too. The rules read only the schema's contact fields (contactTypes():
 * phones and emails of contact role, website-like urls), never a source, profile, product or
 * application url.
 *
 * - OWN: the value stands in the entity's own block (on a page of several entities), or in the
 *   page's main content outside its chrome (on a page read for one entity). An own occurrence
 *   wins over any other: a chain's central number or a hospital switchboard printed on each
 *   card stays each card's (SharedValues then flags it shared).
 * - SITE_CONTACT: the value stands only in the site's chrome (header, footer, navigation,
 *   floating frames; never a chrome element that names an entry, nor one inside a listing's card
 *   that names an entry) or in the site's own structured data, on a page that is neither the
 *   entity's own site (its website field, or a host named after it) nor about it (the page's own
 *   subject: its title or H1 that the body shows again).
 * - OUTSIDE_BLOCK: on a page of several entities, the value stands in another entity's block or
 *   in none (a practice's number below its practitioners' cards).
 * - PRACTICE: on a practice's own site (practicePage()), its phone or email in none of its
 *   practitioners' cards (or, on a practitioner's own page there, in the frame) is each one's
 *   practice contact: kept, flagged. A value in another entity's card is still that one's.
 * - UNKNOWN: the page does not show the value, or fewer than two names to tell blocks by.
 *
 * An entry whose name is the page's own label (its title or a part of it, an H1, a breadcrumb
 * item: PAGE_LABEL), or is made only of words of one of those labels (CATEGORY_WORDS), is a
 * category, not an entity, unless the page is about it: its name stands in the body outside the
 * labels (a card, a heading, a caption), or its own block shows its contact values.
 */
final class Attribution
{
    public const SITE_CONTACT = 'site_contact';
    public const OUTSIDE_BLOCK = 'outside_entity_block';
    public const PAGE_LABEL = 'page_label';
    public const CATEGORY_WORDS = 'category_words';
    /** The flag of a value one host gives several entities, each showing it in its own block. */
    public const SHARED = 'shared';
    /** A value the page shows in the entity's own block (or, read for one entity, in its main content outside its chrome). */
    public const OWN = 'own';
    /** A value whose block cannot be told: the page does not show it, or not two of its entities' names. */
    public const UNKNOWN = 'unknown';
    /**
     * A practice's own phone or email on its own page listing its practitioners, in none of
     * their cards: kept on each, flagged so (it forms no merge key).
     */
    public const PRACTICE = 'practice';

    /** Field types whose values are an entity's contact details. */
    public const CONTACT_TYPES = ['phone', 'email', 'url'];

    /**
     * The fields the rules read, field => type: phones and emails of contact role, and the
     * website-like url fields (Normalizer::websiteFieldNames). Never an identity, a source,
     * profile, product, job, application or event url.
     *
     * @return array<string,string>
     */
    public static function contactTypes(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name !== '' && in_array($type, ['phone', 'email'], true) && $role === 'contact') { $out[$name] = $type; }
        }
        foreach (Normalizer::websiteFieldNames($schema) as $name) { $out[(string) $name] = 'url'; }
        return $out;
    }

    /**
     * The values of a listing page's entities that are not theirs.
     *
     * @param array<int, array<string,mixed>> $entities each entity's values as read, field => value
     * @param array<string,string> $types the contact fields (contactTypes())
     * @return array<int, array<string,string>> entity index => field => reason
     */
    public static function listing(PageLayout $page, array $entities, array $types, string $identityField, string $pageHost): array
    {
        return self::reasons(self::listingVerdicts($page, $entities, $types, $identityField, $pageHost));
    }

    /**
     * Each contact value of a listing page's entities: OWN, UNKNOWN, SITE_CONTACT or OUTSIDE_BLOCK.
     *
     * @param array<int, array<string,mixed>> $entities
     * @param array<string,string> $types the contact fields (contactTypes())
     * @return array<int, array<string,string>> entity index => field => verdict
     */
    public static function listingVerdicts(PageLayout $page, array $entities, array $types, string $identityField, string $pageHost): array
    {
        $pageHost = $page->host() !== '' ? $page->host() : $pageHost;   // a redirect link's page is read under its own address
        $names = [];
        foreach ($entities as $i => $e) { $names[$i] = trim((string) (is_scalar($e[$identityField] ?? null) ? $e[$identityField] : '')); }
        $nameList = array_values(array_filter($names, static fn(string $n): bool => $n !== ''));
        [$anchors, $group] = self::anchors($page, $names);
        $chrome = self::chromeTest($page, $anchors);
        $out = [];
        $pairs = [];
        $siteOwn = [];
        $named = [];
        foreach ($entities as $i => $e) {
            $exempt = self::ownSiteOf($e, $types, $pageHost, $names[$i]) || ($names[$i] !== '' && self::isSubject($names[$i], $page, $nameList));
            foreach ($e as $f => $v) {
                $type = $types[$f] ?? '';
                if ((string) $f === $identityField || !in_array($type, self::CONTACT_TYPES, true) || !is_scalar($v) || trim((string) $v) === '') { continue; }
                $pos = $page->positions($type, (string) $v);
                $content = array_values(array_filter($pos, static fn(int $p): bool => !$chrome($p)));
                $out[$i][(string) $f] = self::UNKNOWN;
                if (self::namedSite($type, (string) $v, $names[$i])) { $named[$i][(string) $f] = true; }
                if (!$exempt && self::siteMayOwn($type, (string) $v, $pageHost, $page) && ($content !== $pos || $page->inSiteData($type, (string) $v))) { $siteOwn[$i][(string) $f] = true; }
                if ($content !== []) { $pairs[] = [$i, (string) $f, $content]; }
            }
        }
        $own = [];
        $inOther = [];
        $practice = self::practicePage($page, $pageHost, $nameList, self::websitesOf($entities, $types));
        // The practice itself (the page's subject, or the entry the host is named after) owns its
        // contacts: they stand in its block, never in another practitioner's.
        $house = [];
        foreach ($names as $i => $n) {
            if ($practice && $n !== '' && isset($group[$i]) && (self::isSubject($n, $page, $nameList) || self::hostNamedAfter(self::bare($pageHost), $n))) { $house[$group[$i]] = true; }
        }
        foreach (self::blocks($page, $anchors, $group, $pairs) as [$i, $f, $inBlock, $others]) {
            $own[$i][$f] = $inBlock;
            if (array_diff($others, array_keys($house)) !== []) { $inOther[$i][$f] = true; }
        }
        foreach ($out as $i => $fields) {
            foreach (array_keys($fields) as $f) {
                $v = match (true) {
                    ($own[$i][$f] ?? null) === true, isset($named[$i][$f]) => self::OWN,
                    isset($siteOwn[$i][$f]) => self::SITE_CONTACT,
                    ($own[$i][$f] ?? null) === false => self::OUTSIDE_BLOCK,
                    default => self::UNKNOWN,
                };
                // A practice's own page: its phone or email, in none of its practitioners' cards,
                // is each practitioner's practice contact. Another entity's own value is not.
                if ($practice && in_array($v, [self::SITE_CONTACT, self::OUTSIDE_BLOCK], true) && !isset($inOther[$i][$f]) && in_array($types[$f] ?? '', ['phone', 'email'], true)) {
                    $v = self::PRACTICE;
                }
                $out[$i][$f] = $v;
            }
        }
        return $out;
    }

    /**
     * The values of a page read for one entity (its detail page) that are the site's own.
     *
     * @param array<string,mixed> $values field => value
     * @param array<string,string> $types the contact fields (contactTypes())
     * @param list<string> $names the entity's name
     * @return array<string,string> field => reason
     */
    public static function single(PageLayout $page, array $values, array $types, array $names, string $pageHost = ''): array
    {
        return self::reasons([$values === [] ? [] : self::singleVerdicts($page, $values, $types, $names, $pageHost)])[0] ?? [];
    }

    /**
     * Each contact value of a page read for one entity: OWN (in the page's main content, outside
     * its chrome), SITE_CONTACT (only in the chrome or the site's own structured data, on a page
     * that is not the entity's own site; PRACTICE for a phone or an email when the site is the
     * practice the entity works at: $practiceSite, read from the page when not given), or UNKNOWN.
     *
     * @param array<string,mixed> $values
     * @param array<string,string> $types the contact fields (contactTypes())
     * @param list<string> $names
     * @return array<string,string> field => verdict
     */
    public static function singleVerdicts(PageLayout $page, array $values, array $types, array $names, string $pageHost = '', ?bool $practiceSite = null): array
    {
        $pageHost = $page->host() !== '' ? $page->host() : $pageHost;
        $name = (string) ($names[0] ?? '');
        $practiceSite ??= self::practicePage($page, $pageHost, $name !== '' ? [$name] : [], self::websitesOf([$values], $types));
        $ownSite = self::ownSiteOf($values, $types, $pageHost, $name);
        [$anchors] = self::anchors($page, $name !== '' ? [$name] : []);
        $chrome = self::chromeTest($page, $anchors);
        $main = $page->mainRanges();
        $out = [];
        foreach ($values as $f => $v) {
            $type = $types[$f] ?? '';
            if (!in_array($type, self::CONTACT_TYPES, true) || !is_scalar($v) || trim((string) $v) === '') { continue; }
            $pos = $page->positions($type, (string) $v);
            $content = array_values(array_filter($pos, static fn(int $p): bool => !$chrome($p)));
            $inMain = $main === [] ? $content : array_values(array_filter($content, static function (int $p) use ($main): bool {
                foreach ($main as [$s, $e]) { if ($p >= $s && $p < $e) { return true; } }
                return false;
            }));
            $out[(string) $f] = match (true) {
                $inMain !== [] || ($ownSite && $pos !== []) || self::namedSite($type, (string) $v, $name) => self::OWN,
                !$ownSite && self::siteMayOwn($type, (string) $v, $pageHost, $page) && ($content !== $pos || $page->inSiteData($type, (string) $v))
                    => $practiceSite && in_array($type, ['phone', 'email'], true) ? self::PRACTICE : self::SITE_CONTACT,
                default => self::UNKNOWN,
            };
        }
        return $out;
    }

    /** @param array<int, array<string,string>> $verdicts @return array<int, array<string,string>> the verdicts that are reasons */
    private static function reasons(array $verdicts): array
    {
        $out = [];
        foreach ($verdicts as $i => $fields) {
            $r = array_filter($fields, static fn(string $v): bool => !in_array($v, [self::OWN, self::UNKNOWN, self::PRACTICE], true));
            if ($r !== []) { $out[$i] = $r; }
        }
        return $out;
    }

    /**
     * Why an entry named $name is no entity on $page (null: it is one, or may be): its name is
     * one of the page's labels (PAGE_LABEL) or made only of words of one (CATEGORY_WORDS), and
     * the page is not about it: its name stands nowhere in the body outside the labels and the
     * chrome, and its own block shows none of its contact values ($ownValues).
     *
     * @param list<string> $names every entry name on the page (a name inside a longer one is that one's)
     */
    public static function notAnEntity(string $name, PageLayout $page, bool $ownValues = false, array $names = []): ?string
    {
        $why = self::labelReason($name, $page->labels());
        if ($why === null || $ownValues || self::inBody($name, $page, $names)) { return null; }
        return $why;
    }

    /** True when $name is the page's own subject: one of its labels, shown again in its body. @param list<string> $names */
    public static function isSubject(string $name, PageLayout $page, array $names = []): bool
    {
        return self::labelReason($name, $page->labels()) !== null && self::inBody($name, $page, $names);
    }

    /** PAGE_LABEL, CATEGORY_WORDS or null for a name against a page's labels. @param list<string> $labels */
    private static function labelReason(string $name, array $labels): ?string
    {
        $key = self::labelKey($name);
        if ($key === '') { return null; }
        foreach ($labels as $l) {
            if (self::labelKey((string) $l) === $key) { return self::PAGE_LABEL; }
        }
        $words = array_unique(explode(' ', $key));
        foreach ($labels as $l) {
            $in = array_flip(explode(' ', self::labelKey((string) $l)));
            if (array_diff_key(array_flip($words), $in) === []) { return self::CATEGORY_WORDS; }
        }
        return null;
    }

    /** True when the name stands in the page's body: outside its labels and chrome, and not inside another entry's longer name. @param list<string> $names */
    private static function inBody(string $name, PageLayout $page, array $names): bool
    {
        $mine = $page->nameSpans($name, true);
        if ($mine === []) { return false; }
        $others = [];
        foreach ($names as $n) {
            if (self::labelKey((string) $n) === self::labelKey($name)) { continue; }
            foreach ($page->nameSpans((string) $n) as $sp) { $others[] = $sp; }
        }
        $skip = array_merge($page->labelRanges(), $page->chromeRanges());
        foreach ($mine as [$s, $e]) {
            foreach ($skip as [$a, $b]) { if ($s >= $a && $s < $b) { continue 2; } }
            foreach ($others as [$a, $b]) { if ($a <= $s && $e <= $b && ($b - $a) > ($e - $s)) { continue 2; } }
            return true;
        }
        return false;
    }

    /** A name or label compared as words: folded, titles dropped, each word singular. */
    public static function labelKey(string $text): string
    {
        return implode(' ', array_map([self::class, 'singular'], IdentityTokens::sequence($text)));
    }

    /** A folded word without a plural -s or -x (words of 4 letters or more). */
    public static function singular(string $w): string
    {
        return mb_strlen($w) >= 4 && preg_match('/[^s][sx]$/u', $w) === 1 ? mb_substr($w, 0, -1) : $w;
    }

    /**
     * True when the page is the entity's own site: its website field (a url field of $types, the
     * contact fields) is on the page's host, or the host is named after it ("al-amal.example"
     * for "Cabinet Dentaire Al Amal": each word of the host's name is a word of the entity's, or
     * two of them written together). A website that is a repository on a code host
     * (OwnWebsite::repository) makes only that repository's pages its own ($pageUrl), never the
     * code host's other pages.
     */
    public static function ownSiteOf(array $values, array $types, string $pageHost, string $name = '', ?string $pageUrl = null): bool
    {
        $host = self::bare($pageHost);
        if ($host === '') { return false; }
        foreach ($values as $f => $v) {
            if (($types[$f] ?? '') !== 'url' || !is_scalar($v)) { continue; }
            // A repository on a code host is the entity's own site, not the host: only its own pages are.
            if (OwnWebsite::onCodeHost((string) $v)) {
                $repo = OwnWebsite::repository((string) $v);
                $at = $pageUrl !== null ? OwnWebsite::repository($pageUrl) : null;
                if ($repo !== null && $at !== null && $repo['root'] === $at['root']) { return true; }
                continue;
            }
            $k = PageLayout::urlKey((string) $v);
            if ($k !== '' && explode('/', $k)[0] === $host) { return true; }
        }
        return $name !== '' && self::hostNamedAfter($host, $name);
    }

    /**
     * True when the page is a practice's own (a business's site listing its own people, not a
     * directory): the site's home page, a page about its people (practice_paths of
     * app/Config/attribution.json: its team, its practitioners, its contact page), or any page of
     * a host one of the entries gives as its website or that is named after one of them (a site's
     * title names the site itself, whatever it is: never read). The page's own address counts
     * (a redirect link's target).
     *
     * @param list<string> $names
     */
    public static function practicePage(PageLayout $page, string $pageHost, array $names, array $websites = []): bool
    {
        $host = self::bare($page->host() !== '' ? $page->host() : $pageHost);
        if ($host === '') { return false; }
        if ($page->isHomePage()) { return true; }
        // A page about the practice's own people (its team, its practitioners, its contact page).
        $paths = PageLayout::vocabulary()['practice_paths'];
        foreach (explode('/', strtolower(trim((string) parse_url($page->url(), PHP_URL_PATH), '/'))) as $seg) {
            if (in_array(preg_replace('/\.[a-z0-9]+$/', '', $seg), $paths, true)) { return true; }
        }
        // Any page of a host one of its entries gives as its website, or one named after an entry.
        foreach ($websites as $w) {
            $k = PageLayout::urlKey((string) $w);
            if ($k !== '' && explode('/', $k)[0] === $host) { return true; }
        }
        foreach ($names as $n) {
            if (trim((string) $n) !== '' && self::hostNamedAfter($host, (string) $n)) { return true; }
        }
        return false;
    }

    /** @param array<int, array<string,mixed>> $entities @return list<string> the website values of the entries */
    public static function websitesOf(array $entities, array $types): array
    {
        $out = [];
        foreach ($entities as $e) {
            foreach ((array) $e as $f => $v) {
                if (($types[$f] ?? '') === 'url' && is_scalar($v) && trim((string) $v) !== '') { $out[] = (string) $v; }
            }
        }
        return $out;
    }

    /** True for a url value whose host is named after the entity: its own website wherever the page shows it. */
    private static function namedSite(string $type, string $value, string $name): bool
    {
        if ($type !== 'url' || $name === '') { return false; }
        $k = PageLayout::urlKey($value);
        return $k !== '' && self::hostNamedAfter(explode('/', $k)[0], $name);
    }

    /**
     * Whether the site can own the value: a phone or an email, or a url on the site's own host or
     * in its own structured data (a link in the frame to another site is that site's, not the
     * frame's).
     */
    private static function siteMayOwn(string $type, string $value, string $pageHost, PageLayout $page): bool
    {
        if ($type !== 'url') { return true; }
        $k = PageLayout::urlKey($value);
        return ($k !== '' && explode('/', $k)[0] === self::bare($pageHost)) || $page->inSiteData($type, $value);
    }

    /**
     * True when the host is named after the entity: each word of its name (top-level domain
     * aside) is a word of the entity's, two or three of them written together, or a title
     * written before them ("drsmith").
     */
    public static function hostNamedAfter(string $host, string $name): bool
    {
        $labels = explode('.', $host);
        array_pop($labels);   // the top-level domain
        if (count($labels) > 1 && strlen((string) end($labels)) <= 3) { array_pop($labels); }   // a two-part public suffix (a short second level)
        $words = [];
        foreach ($labels as $l) {
            foreach (preg_split('/[-_]+/', $l) ?: [] as $w) { if (strlen($w) >= 3) { $words[] = $w; } }
        }
        if ($words === []) { return false; }
        $seq = IdentityTokens::sequence($name);
        $known = array_flip($seq);
        for ($i = 0; $i + 1 < count($seq); $i++) {
            $known[$seq[$i] . $seq[$i + 1]] = true;
            if ($i + 2 < count($seq)) { $known[$seq[$i] . $seq[$i + 1] . $seq[$i + 2]] = true; }
        }
        $titles = array_map(static fn(string $t): string => IdentityTokens::fold($t), IdentityTokens::honorifics());
        foreach ($words as $w) {
            $f = str_replace(' ', '', IdentityTokens::fold($w));
            if (isset($known[$f])) { continue; }
            // A title written into the host ("drsmith"): the rest names the entity.
            foreach ($titles as $t) {
                if ($t !== '' && str_starts_with($f, $t) && isset($known[substr($f, strlen($t))])) { continue 2; }
            }
            return false;
        }
        return true;
    }

    /**
     * The names' anchors on the page, each an [offset, group] (namesakes are one group), less
     * those inside another entry's longer name and those inside a card another entry heads.
     *
     * @param array<int,string> $names entity index => name
     * @return array{0: list<array{0:int, 1:int}>, 1: array<int,int>} the anchors, and entity index => group
     */
    private static function anchors(PageLayout $page, array $names): array
    {
        $group = [];
        $byName = [];
        foreach ($names as $i => $n) {
            if ($n === '') { continue; }
            $key = implode(' ', PageLayout::nameWords($n));
            if ($key === '') { continue; }
            $group[$i] = $byName[$key] ??= $i;
        }
        $spans = [];
        foreach ($byName as $i) {
            foreach ($page->nameSpans($names[$i]) as [$s, $e]) { $spans[] = [$s, $e, $i]; }
        }
        $anchors = [];
        foreach ($spans as [$s, $e, $i]) {
            foreach ($spans as [$s2, $e2, $j]) {
                if ($j !== $i && $s2 <= $s && $e <= $e2 && ($e2 - $s2) > ($e - $s)) { continue 2; }
            }
            $anchors[$s . ':' . $i] = [$s, $i];
        }
        return [self::cardTitles($page, array_values($anchors)), $group];
    }

    /**
     * Whether a place of the page is its chrome: a chrome range of the page, unless it names an
     * entry, or stands inside one of the page's repeated items that names one (a card's footer,
     * toolbar or "show number" menu).
     *
     * @param list<array{0:int, 1:int}> $anchors
     * @return callable(int): bool
     */
    private static function chromeTest(PageLayout $page, array $anchors): callable
    {
        $at = array_column($anchors, 0);
        sort($at);
        $names = static function (int $s, int $e) use ($at): bool {
            $lo = 0; $hi = count($at);
            while ($lo < $hi) { $mid = intdiv($lo + $hi, 2); if ($at[$mid] < $s) { $lo = $mid + 1; } else { $hi = $mid; } }
            return $lo < count($at) && $at[$lo] < $e;
        };
        $items = $page->items();
        $ranges = [];
        foreach ($page->chromeRanges() as [$s, $e]) {
            if ($names($s, $e)) { continue; }
            foreach ($items as [$is, $ie]) {
                if ($is <= $s && $e <= $ie && $names($is, $ie)) { continue 2; }
            }
            $ranges[] = [$s, $e];
        }
        return static function (int $p) use ($ranges): bool {
            foreach ($ranges as [$s, $e]) { if ($p >= $s && $p < $e) { return true; } }
            return false;
        };
    }

    /**
     * The (entity, field) pairs whose value stands outside the entity's own block. Blocks are
     * read only when two entities or more have their names on the page. A block runs from an
     * entity's name to the next entity's name (or from the previous one to it, when the page puts
     * values before names), and reaches no further than the page's typical step between two names
     * or the part of the page around the name that names no other entity.
     *
     * @param list<array{0:int, 1:int}> $anchors the names' anchors (anchors())
     * @param array<int,int> $group entity index => its name's group
     * @param list<array{0:int, 1:string, 2:list<int>}> $pairs entity index, field, where its value stands outside the chrome
     * @return list<array{0:int, 1:string, 2:bool, 3:list<int>}> each located pair, whether it is in its entity's block, and the other entities (groups) whose blocks it stands in
     */
    private static function blocks(PageLayout $page, array $anchors, array $group, array $pairs): array
    {
        $anchored = array_unique(array_column($anchors, 1));
        if (count($anchored) < 2) { return []; }
        usort($anchors, static fn(array $x, array $y): int => $x[0] <=> $y[0] ?: $x[1] <=> $y[1]);
        $starts = array_column($anchors, 0);
        // How far a block reaches from its name: the page's typical step from one entity's name to
        // the next one's (twice the median), or further to the end (or start) of the largest part
        // of the page around the name that names no other entity (its card, its section).
        $gaps = [];
        for ($k = 1; $k < count($anchors); $k++) {
            if ($anchors[$k][1] !== $anchors[$k - 1][1]) { $gaps[] = $anchors[$k][0] - $anchors[$k - 1][0]; }
        }
        sort($gaps);
        $reach = $gaps === [] ? 0 : 2 * $gaps[intdiv(count($gaps), 2)];
        $parts = $page->parts();
        $card = [];
        foreach ($anchors as $k => [$a, $i]) {
            $card[$k] = [$a, $a];
            $around = array_values(array_filter($parts, static fn(array $r): bool => $r[0] <= $a && $a < $r[1]));
            usort($around, static fn(array $x, array $y): int => ($x[1] - $x[0]) <=> ($y[1] - $y[0]));
            foreach ($around as [$s, $e]) {
                foreach ($anchors as [$b, $j]) {
                    if ($j !== $i && $b >= $s && $b < $e) { break 2; }
                }
                $card[$k] = [$s, $e];
            }
        }
        $after = static function (int $p) use ($anchors, $starts, $reach, $card): ?int {
            $lo = 0; $hi = count($starts) - 1; $best = -1;
            while ($lo <= $hi) { $mid = intdiv($lo + $hi, 2); if ($starts[$mid] <= $p) { $best = $mid; $lo = $mid + 1; } else { $hi = $mid - 1; } }
            return $best >= 0 && ($p - $starts[$best] <= $reach || $p < $card[$best][1]) ? $anchors[$best][1] : null;
        };
        $before = static function (int $p) use ($anchors, $starts, $reach, $card): ?int {
            $lo = 0; $hi = count($starts) - 1; $best = -1;
            while ($lo <= $hi) { $mid = intdiv($lo + $hi, 2); if ($starts[$mid] >= $p) { $best = $mid; $hi = $mid - 1; } else { $lo = $mid + 1; } }
            return $best >= 0 && ($starts[$best] - $p <= $reach || $p >= $card[$best][0]) ? $anchors[$best][1] : null;
        };
        $located = array_values(array_filter($pairs, static fn(array $pr): bool => isset($group[$pr[0]]) && in_array($group[$pr[0]], $anchored, true)));
        $explained = static function (callable $owner) use ($located, $group): array {
            $ok = [];
            foreach ($located as $k => [$i, , $pos]) {
                foreach ($pos as $p) {
                    if ($owner($p) === $group[$i]) { $ok[$k] = true; break; }
                }
            }
            return $ok;
        };
        $byAfter = $explained($after);
        $byBefore = $explained($before);
        [$own, $owner] = count($byBefore) > count($byAfter) ? [$byBefore, $before] : [$byAfter, $after];
        $out = [];
        foreach ($located as $k => [$i, $f, $pos]) {
            $others = [];
            foreach ($pos as $p) {
                $o = $owner($p);
                if ($o !== null && $o !== $group[$i]) { $others[$o] = true; }
            }
            $out[] = [$i, $f, isset($own[$k]), array_keys($others)];
        }
        return $out;
    }

    /**
     * On a page whose entries are repeated cards (HTML siblings of one kind, PageLayout::items()),
     * a card is its first-named entry's: another entry's name inside it (a subtitle, a link, a
     * mention) starts no block. Cards are the largest repeated items around a name, of a kind
     * where two items or more hold names and half of them name at most two entries (not
     * sections that each hold many cards). Without such cards the anchors stay as they are.
     *
     * @param list<array{0:int, 1:int}> $anchors offset, entity
     * @return list<array{0:int, 1:int}>
     */
    private static function cardTitles(PageLayout $page, array $anchors): array
    {
        $items = $page->items();
        if ($items === [] || count($anchors) < 2) { return $anchors; }
        usort($anchors, static fn(array $x, array $y): int => $x[0] <=> $y[0]);
        $starts = array_column($anchors, 0);
        $first = static function (int $from) use ($starts): int {
            $lo = 0; $hi = count($starts);
            while ($lo < $hi) { $mid = intdiv($lo + $hi, 2); if ($starts[$mid] < $from) { $lo = $mid + 1; } else { $hi = $mid; } }
            return $lo;
        };
        $inside = [];   // item => [first anchor's entity, distinct entities]
        $perKind = [];
        foreach ($items as $k => [$s, $e, $kind]) {
            $names = [];
            $head = null;
            for ($x = $first($s); $x < count($anchors) && $anchors[$x][0] < $e; $x++) {
                $head ??= $anchors[$x][1];
                $names[$anchors[$x][1]] = true;
            }
            if ($head === null) { continue; }
            $inside[$k] = [$head, count($names)];
            $perKind[$kind][] = count($names);
        }
        $cardKinds = [];
        foreach ($perKind as $kind => $counts) {
            sort($counts);
            if (count($counts) >= 2 && $counts[intdiv(count($counts) - 1, 2)] <= 2) { $cardKinds[$kind] = true; }
        }
        if ($cardKinds === []) { return $anchors; }
        $out = [];
        foreach ($anchors as [$a, $i]) {
            $card = null;
            foreach ($inside as $k => [$head]) {
                [$s, $e, $kind] = $items[$k];
                if (isset($cardKinds[$kind]) && $s <= $a && $a < $e && ($card === null || $e - $s > $items[$card][1] - $items[$card][0])) { $card = $k; }
            }
            if ($card === null || $inside[$card][0] === $i) { $out[] = [$a, $i]; }
        }
        return $out;
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
