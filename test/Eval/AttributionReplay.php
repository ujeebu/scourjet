<?php
namespace App\Test\Eval;

use App\Lib\Harvester\Attribution\{Attribution, EntityOnPage, OwnWebsite, PageLayout, SharedValues, WebsiteHosts};
use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{EntityIndex, Normalizer};

/**
 * The attribution rules (Attribution\Attribution, Attribution\SharedValues) applied again to a
 * finished run's stored rows and saved pages, with no LLM call: what the rows would hold had the
 * run read its pages with them.
 *
 * - every listing page with a saved copy: its entries are the rows seen there, each with the
 *   values that page gave it. An entry named as the page's own label, or only with words generic
 *   to the page or the dataset, is cut; a contact value the site shows as its own (unless the
 *   page is the entity's own site), or one outside the entry's own block, is removed;
 * - every value a detail read, gap fill or reveal took from a listing host's page (never the
 *   entity's own site): removed when the site shows it as its own;
 * - every website value that is not the entity's own site (Attribution\OwnWebsite: a directory
 *   or booking profile, with the evidence the pass has: the dataset's listing hosts, the hosts
 *   its websites show as platforms or home pages; a social, maps or share link, a placeholder):
 *   removed, as the pass now leaves it out (no schema of the frozen datasets has a social
 *   column). An opaque redirect is resolved to its saved copy's own address, else kept;
 * - every contact value a detail read, gap fill or reveal took from a page that is not the
 *   entity's own site, when no saved copy of the page shows it as the entity's
 *   (Attribution\EntityOnPage): the page names the entity nowhere, or the value stands in another
 *   entry's block (an entry of the dataset seen on that host);
 * - then the pass-end sweep of values shared by several entities of one host.
 *
 * Pages read as a single record (the entity's own site captured from search) are left out, as
 * the engine leaves them. A row saved before field sources existed is read as its first source
 * gave it.
 */
final class AttributionReplay
{
    /**
     * @param list<DatasetRow> $rows every stored row, cut ones included
     * @param callable(string $url): list<string> $copies the saved copies of a page
     * @return array{rows: list<DatasetRow>, changes: list<array<string,string>>, cut: array<string, array{reason:string, url:string, host:string}>}
     */
    public static function run(Dataset $ds, array $rows, callable $copies): array
    {
        $schema = $ds->schema;
        $types = Attribution::contactTypes($schema);
        $id = Normalizer::identityFieldName($schema) ?? '';

        $rows = array_map([self::class, 'withSources'], $rows);
        // A website shown with no field source of its own (a row saved before field sources were
        // kept per field) is read as its first source gave it, so it can be judged too.
        $rows = array_map(static fn(DatasetRow $r): DatasetRow => self::withWebsiteSources($r, Normalizer::websiteFieldNames($schema)), $rows);
        $live = array_values(array_filter($rows, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $byId = [];
        $atListing = [];
        $singlePages = [];
        foreach ($live as $r) {
            $byId[$r->id] = $r;
            if (($r->source['source'] ?? '') === 'single-page' && is_string($r->source['url'] ?? null)) { $singlePages[$r->source['url']] = true; }
            foreach ($r->sources as $s) {
                if (is_array($s) && is_string($s['url'] ?? null) && ($s['readable'] ?? true) !== false) { $atListing[$s['url']][] = $r->id; }
            }
        }

        $changes = [];
        $cut = [];
        $practiceHosts = [];   // hosts seen as a practice's own site (a page of it listed its practitioners)
        $drop = static function (DatasetRow $r, string $f, array $e, string $reason) use (&$changes): void {
            $changes[] = ['row' => $r->id, 'field' => $f, 'value' => (string) $e['value'], 'host' => self::hostOf($e), 'url' => (string) ($e['url'] ?? ''),
                'action' => 'drop', 'reason' => $reason];
        };

        foreach ($atListing as $url => $ids) {
            if (isset($singlePages[$url])) { continue; }
            $bodies = $copies((string) $url);
            if ($bodies === []) { continue; }
            $ids = array_values(array_unique($ids));
            $host = (string) parse_url((string) $url, PHP_URL_HOST);
            $entities = [];
            $entries = [];
            foreach ($ids as $k => $rid) {
                $r = $byId[$rid];
                $vals = [$id => self::valueAt($r, $id, (string) $url) ?? (string) ($r->fields[$id] ?? '')];
                foreach ($r->fieldSources as $f => $list) {
                    if ($f === $id || !in_array($types[$f] ?? '', Attribution::CONTACT_TYPES, true)) { continue; }
                    foreach ((array) $list as $e) {
                        if (is_array($e) && ($e['url'] ?? '') === $url && !in_array((string) ($e['via'] ?? ''), ['fill', 'detail', 'reveal'], true) && is_scalar($e['value'] ?? null)) {
                            $vals[$f] = (string) $e['value'];
                            $entries[$k][$f] = $e;
                        }
                    }
                }
                $entities[$k] = $vals;
            }
            $notEntity = [];
            $verdicts = [];
            foreach ($bodies as $b) {
                $page = PageLayout::of($b, (string) $url);
                $nameList = array_values(array_filter(array_map(static fn(array $e): string => (string) $e[$id], $entities)));
                $practiceSite = Attribution::practicePage($page, $host, $nameList, Attribution::websitesOf($entities, $types));
                if ($practiceSite && count($entities) >= 2) { $practiceHosts[$page->host()] = true; }
                if (count($entities) >= 2) {
                    $got = Attribution::listingVerdicts($page, $entities, $types, $id, $host);
                    $names = array_values(array_filter(array_map(static fn(array $e): string => (string) $e[$id], $entities)));
                    foreach ($entities as $k => $e) {
                        // Cut only for the page the entry's name was read from.
                        if (self::valueAt($byId[$ids[$k]], $id, (string) $url) === null) { continue; }
                        $why = Attribution::notAnEntity((string) $e[$id], $page, in_array(Attribution::OWN, $got[$k] ?? [], true), $names);
                        if ($why !== null) { $notEntity[$k] = $why; }
                    }
                    foreach ($got as $k => $fv) {
                        foreach ($fv as $f => $v) { $verdicts[$k][$f][] = $v; }
                    }
                } else {
                    foreach ($entities as $k => $e) {
                        foreach (Attribution::singleVerdicts($page, $byId[$ids[$k]]->fields + $e, $types, [(string) $e[$id]], $host, $practiceSite) as $f => $v) {
                            if (isset($e[$f])) { $verdicts[$k][$f][] = $v; }
                        }
                    }
                }
            }
            foreach ($notEntity as $k => $why) {
                $cut[$ids[$k]] ??= ['reason' => $why, 'url' => (string) $url, 'host' => self::bare($host)];
            }
            foreach ($verdicts as $k => $fv) {
                foreach ($fv as $f => $vs) {
                    $v = Attribution::UNKNOWN;
                    foreach ([Attribution::OWN, Attribution::PRACTICE, Attribution::SITE_CONTACT, Attribution::OUTSIDE_BLOCK] as $w) {
                        if (in_array($w, $vs, true)) { $v = $w; break; }
                    }
                    if ($v === Attribution::PRACTICE && isset($entries[$k][$f])) {
                        $e = $entries[$k][$f];
                        $changes[] = ['row' => $ids[$k], 'field' => (string) $f, 'value' => (string) $e['value'], 'host' => self::hostOf($e), 'url' => (string) ($e['url'] ?? ''),
                            'action' => 'practice', 'reason' => Attribution::PRACTICE];
                        continue;
                    }
                    if (!in_array($v, [Attribution::SITE_CONTACT, Attribution::OUTSIDE_BLOCK], true) || !isset($entries[$k][$f])) { continue; }
                    $drop($byId[$ids[$k]], (string) $f, $entries[$k][$f], $v);
                }
            }
        }

        // Values read from a listing host's page for one entity (detail reads, gap fills, reveals).
        foreach ($live as $r) {
            if (isset($cut[$r->id])) { continue; }
            $rowHosts = array_map([self::class, 'bare'], array_map(static fn($s): string => (string) ($s['host'] ?? parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST)), array_merge([$r->source], $r->sources)));
            foreach ($r->fieldSources as $f => $list) {
                if (!in_array($types[$f] ?? '', Attribution::CONTACT_TYPES, true)) { continue; }
                foreach ((array) $list as $e) {
                    if (!is_array($e) || !in_array((string) ($e['via'] ?? ''), ['fill', 'detail', 'reveal'], true) || !is_scalar($e['value'] ?? null)) { continue; }
                    $h = self::hostOf($e);
                    $name = (string) ($r->fields[$id] ?? '');
                    if (!in_array($h, $rowHosts, true) || Attribution::ownSiteOf($r->fields, $types, $h, $name)
                        || (($r->source['source'] ?? '') === 'single-page' && self::bare((string) ($r->source['host'] ?? '')) === $h)) { continue; }
                    $vs = [];
                    foreach ($copies((string) ($e['url'] ?? '')) as $b) {
                        $page = PageLayout::of($b, (string) $e['url']);
                        $practice = Attribution::practicePage($page, $h, [$name], Attribution::websitesOf([$r->fields], $types)) || isset($practiceHosts[$page->host()]);
                        $vs[] = Attribution::singleVerdicts($page, [$f => $e['value']], $types, [$name], $h, $practice)[$f] ?? Attribution::UNKNOWN;
                    }
                    if (in_array(Attribution::OWN, $vs, true)) { continue; }
                    if (in_array(Attribution::PRACTICE, $vs, true)) {
                        $changes[] = ['row' => $r->id, 'field' => (string) $f, 'value' => (string) $e['value'], 'host' => $h, 'url' => (string) ($e['url'] ?? ''),
                            'action' => 'practice', 'reason' => Attribution::PRACTICE];
                    } elseif (in_array(Attribution::SITE_CONTACT, $vs, true)) {
                        $drop($r, (string) $f, $e, Attribution::SITE_CONTACT);
                    }
                }
            }
        }

        // Website values that are not the entity's own site.
        $websites = Normalizer::websiteFieldNames($schema);
        $byHost = [];
        foreach ($live as $r) {
            $n = trim((string) ($r->fields[$id] ?? ''));
            if (isset($cut[$r->id]) || $n === '') { continue; }
            foreach (array_merge([$r->source], $r->sources) as $s) {
                $h = self::bare((string) ($s['host'] ?? parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST)));
                if ($h !== '') { $byHost[$h][$r->id] = $n; }
            }
        }
        // The evidence the live pass has: the dataset's listing hosts, the hosts its websites show
        // as platforms or home pages; an opaque redirect resolves to its saved copy's own address.
        $hosts = WebsiteHosts::of($live, $schema);
        $directories = $hosts->directories(EntityIndex::listingHostsOf($live));
        $homes = $hosts->homes();
        $resolve = static function (string $url) use ($copies): ?string {
            foreach ($copies($url) as $b) {
                $u = PageLayout::of($b, $url)->url();
                if ($u !== $url) { return $u; }
            }
            return null;
        };
        foreach ($live as $r) {
            if (isset($cut[$r->id])) { continue; }
            $name = (string) ($r->fields[$id] ?? '');
            foreach ($websites as $f) {
                foreach ((array) ($r->fieldSources[$f] ?? []) as $e) {
                    if (!is_array($e) || !is_scalar($e['value'] ?? null) || trim((string) $e['value']) === '') { continue; }
                    $why = OwnWebsite::verdict((string) $e['value'], $name, $directories, $homes, $resolve, self::readHosts($r));
                    if (!in_array($why, [OwnWebsite::OWN, OwnWebsite::REDIRECT_UNRESOLVED], true)) { $drop($r, (string) $f, $e, $why); }
                }
            }
            // Values a targeted read took from a page that does not show them as the entity's.
            if ($name === '') { continue; }
            foreach ($r->fieldSources as $f => $list) {
                if (!in_array($types[$f] ?? '', Attribution::CONTACT_TYPES, true)) { continue; }
                foreach ((array) $list as $e) {
                    if (!is_array($e) || !in_array((string) ($e['via'] ?? ''), ['fill', 'detail', 'reveal'], true) || !is_scalar($e['value'] ?? null)) { continue; }
                    $h = self::hostOf($e);
                    if ($h === '' || Attribution::ownSiteOf($r->fields, $types, $h, $name)
                        || (($r->source['source'] ?? '') === 'single-page' && self::bare((string) ($r->source['host'] ?? '')) === $h)) { continue; }
                    $why = null;
                    foreach ($copies((string) ($e['url'] ?? '')) as $b) {
                        $page = PageLayout::of($b, (string) $e['url']);
                        $others = array_values(array_diff_key($byHost[$h] ?? [], [$r->id => true]));
                        $got = EntityOnPage::check($page, $name, [$f => $e['value']], $types, $others)[$f] ?? null;
                        if ($got === null) { $why = null; break; }   // a copy shows it as the entity's
                        $why = $got;
                    }
                    if ($why !== null) { $drop($r, (string) $f, $e, $why); }
                }
            }
        }

        // The rows as they would stand, then the pass-end sweep of shared values.
        $after = [];
        $byRow = [];
        foreach ($changes as $c) { $byRow[$c['row']][] = $c; }
        foreach ($rows as $r) {
            if (isset($cut[$r->id])) {
                $after[] = $r->with(['reviewState' => 'cut', 'reviewReason' => 'not an entity: ' . $cut[$r->id]['reason']]);
                continue;
            }
            $after[] = isset($byRow[$r->id]) ? (SharedValues::apply($r, $byRow[$r->id], $types) ?? $r) : $r;
        }
        $shared = (new SharedValues($schema, $copies))->changes($after);
        $byRow = [];
        foreach ($shared as $c) { $byRow[$c['row']][] = $c + ['stage' => 'shared']; }
        foreach ($after as $n => $r) {
            if (isset($byRow[$r->id])) { $after[$n] = SharedValues::apply($r, $byRow[$r->id], $types) ?? $r; }
        }
        return ['rows' => $after, 'changes' => array_merge($changes, array_map(static fn(array $c): array => $c + ['stage' => 'shared'], $shared)), 'cut' => $cut];
    }

    /** A row saved before field sources existed, with them taken from its first source (as MergePolicy reads it). */
    private static function withSources(DatasetRow $r): DatasetRow
    {
        $url = (string) ($r->source['url'] ?? '');
        if ($url === '' || ($r->fieldSources !== [] && $r->sources !== [])) { return $r; }
        $seen = ['host' => (string) ($r->source['host'] ?? parse_url($url, PHP_URL_HOST)), 'url' => $url, 'at' => (string) ($r->updatedAt ?? '')];
        $fs = $r->fieldSources;
        if ($fs === []) {
            foreach ($r->fields as $f => $v) {
                if (is_scalar($v) && trim((string) $v) !== '') { $fs[(string) $f] = [['value' => $v] + $seen]; }
            }
        }
        return $r->with(['fieldSources' => $fs, 'sources' => $r->sources !== [] ? $r->sources : [$seen]]);
    }

    /** @return list<string> the hosts of the pages a row was read from (a maps place, never read, aside) */
    private static function readHosts(DatasetRow $r): array
    {
        $out = [];
        foreach (array_merge([$r->source], $r->sources) as $s) {
            if (!is_array($s) || ($s['readable'] ?? true) === false) { continue; }
            $h = self::bare((string) (($s['host'] ?? '') !== '' ? $s['host'] : parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST)));
            if ($h !== '') { $out[] = $h; }
        }
        return array_values(array_unique($out));
    }

    /** @param list<string> $fields the website fields: a shown value with no field source gets one from the row's first source */
    private static function withWebsiteSources(DatasetRow $r, array $fields): DatasetRow
    {
        $fs = $r->fieldSources;
        $url = (string) ($r->source['url'] ?? '');
        $add = false;
        foreach ($fields as $f) {
            $v = $r->fields[$f] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '' || !empty($fs[$f])) { continue; }
            $fs[$f] = [['value' => $v, 'host' => (string) ($r->source['host'] ?? parse_url($url, PHP_URL_HOST)), 'url' => $url, 'at' => (string) ($r->updatedAt ?? '')]];
            $add = true;
        }
        return $add ? $r->with(['fieldSources' => $fs]) : $r;
    }

    /** The value a row's field was given on page $url (null: none from there). */
    private static function valueAt(DatasetRow $r, string $field, string $url): ?string
    {
        foreach ((array) ($r->fieldSources[$field] ?? []) as $e) {
            if (is_array($e) && ($e['url'] ?? '') === $url && is_scalar($e['value'] ?? null)) { return (string) $e['value']; }
        }
        return null;
    }

    private static function hostOf(array $e): string
    {
        $h = (string) ($e['host'] ?? '');
        return self::bare($h !== '' ? $h : (string) parse_url((string) ($e['url'] ?? ''), PHP_URL_HOST));
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
