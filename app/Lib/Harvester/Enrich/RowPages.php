<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Attribution\OwnWebsite;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};

/**
 * The pages a stored row points at: its detail pages on the listings it was seen on, the
 * listing hosts themselves, and its own site.
 */
final class RowPages
{
    /**
     * The row's detail links: the entity's own page on each listing it was seen on, and url
     * fields (not website-like) that point at one of those listings' hosts.
     *
     * @return list<string>
     */
    public static function detailLinks(DatasetRow $row, array $schema): array
    {
        $urls = [];
        foreach (array_merge([$row->source], $row->sources) as $s) {
            if (($s['readable'] ?? true) !== false) {
                $urls[] = (string) ($s['detail_url'] ?? '');
            }
        }
        // A url field on a source's host is that source's page for the entity; a source that is
        // never read (a maps place page) gives no page to read.
        $hosts = self::rowHosts($row, true);
        $website = Normalizer::websiteFieldNames($schema);
        foreach (SchemaFields::types($schema) as $name => $type) {
            $v = $row->fields[$name] ?? null;
            if ($type === 'url' && !in_array($name, $website, true) && is_string($v)
                && in_array(PageLinks::bare((string) parse_url(trim($v), PHP_URL_HOST)), $hosts, true)) {
                $urls[] = trim($v);
            }
        }
        // The link to the entry's own page (Read\EntityLink: a channel's, a product offer's) is its
        // detail page wherever it is, and the first one read: a listing's card only mentions it.
        $own = \App\Lib\Harvester\Read\EntityLink::field($schema);
        $v = $own !== null ? $row->fields[$own] ?? null : null;
        $unread = array_values(array_diff(self::rowHosts($row), $hosts));   // hosts whose pages are never read (a maps place)
        if (is_string($v) && preg_match('#^https?://#i', trim($v)) === 1 && !in_array(PageLinks::bare((string) parse_url(trim($v), PHP_URL_HOST)), $unread, true)) {
            array_unshift($urls, trim($v));
        }
        $urls = array_filter(array_map('trim', $urls), static fn($u) => preg_match('#^https?://#i', $u) === 1);
        return array_values(array_unique($urls));
    }

    /**
     * The row's detail page on $host (one of $urls when given), or null.
     *
     * @param array<string,int>|null $urls
     */
    public static function detailLinkOn(DatasetRow $row, array $schema, string $host, ?array $urls = null): ?string
    {
        $host = PageLinks::bare($host);
        foreach (self::detailLinks($row, $schema) as $u) {
            if (PageLinks::bare((string) parse_url($u, PHP_URL_HOST)) === $host && ($urls === null || isset($urls[$u]))) {
                return $u;
            }
        }
        return null;
    }

    /** The bare listing host a row was first seen on (its source's host, else its URL's), or null when none was read. */
    public static function listingHostOf(DatasetRow $row): ?string
    {
        $s = $row->source;
        if (($s['readable'] ?? true) === false || ($s['source'] ?? 'extract') !== 'extract') {
            return null;
        }
        $host = PageLinks::bare((string) (($s['host'] ?? '') !== '' ? $s['host'] : parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST)));
        return $host !== '' ? $host : null;
    }

    /** @return list<string> the hosts of the listings a row was seen on */
    public static function rowHosts(DatasetRow $row, bool $readableOnly = false): array
    {
        $hosts = [];
        foreach (array_merge([$row->source], $row->sources) as $s) {
            if ($readableOnly && ($s['readable'] ?? true) === false) {
                continue;
            }
            $h = (string) ($s['host'] ?? '');
            if ($h === '') {
                $h = (string) parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST);
            }
            $h = PageLinks::bare($h);
            if ($h !== '') {
                $hosts[$h] = true;
            }
        }
        return array_map('strval', array_keys($hosts));
    }

    /**
     * The entity's own site: the first website-like url field whose host is not a listing host,
     * and that is the entity's own site (Attribution\OwnWebsite: never a directory or booking
     * profile, a social or maps link; $directories and $homes: its evidence, Attribution\WebsiteHosts).
     *
     * @param list<string> $directories
     * @param list<string> $homes
     */
    public static function ownSite(array $fields, array $schema, Normalizer $normalizer, array $directories = [], array $homes = []): ?string
    {
        $id = Normalizer::identityFieldName($schema) ?? '';
        $entity = is_scalar($fields[$id] ?? null) ? (string) $fields[$id] : '';
        foreach (Normalizer::websiteFieldNames($schema) as $name) {
            $v = $fields[$name] ?? null;
            if (is_string($v) && trim($v) !== '' && $normalizer->website($v) !== null && OwnWebsite::verdict($v, $entity, $directories, $homes) === OwnWebsite::OWN) {
                $v = trim($v);
                return preg_match('#^https?://#i', $v) === 1 ? $v : 'https://' . $v;
            }
        }
        return null;
    }

    /** True when every source of the row's value of $field flagged it cut short (Read\ListCompleteness). */
    public static function isIncomplete(DatasetRow $row, string $field): bool
    {
        $v = $row->fields[$field] ?? null;
        if (self::isEmpty($v) || !is_scalar($v)) { return false; }
        $same = array_filter((array) ($row->fieldSources[$field] ?? []), static fn($e): bool => is_array($e) && is_scalar($e['value'] ?? null) && trim((string) $e['value']) === trim((string) $v));
        if ($same === []) { return false; }
        foreach ($same as $e) {
            if (!in_array(\App\Lib\Harvester\Read\ListCompleteness::FLAG, (array) ($e['flags'] ?? []), true)) { return false; }
        }
        return true;
    }

    /** True for a value a targeted read may give: null, [], or blank text. */
    public static function isEmpty(mixed $v): bool
    {
        return $v === null || $v === [] || (is_string($v) && trim($v) === '');
    }

    /**
     * True when the row's field holds a value that counts: filled, and not only ever seen flagged
     * unverified (Read\Traceability: its page did not show it). Coverage counts these only.
     */
    public static function isVerified(\App\Lib\Harvester\Domain\DatasetRow $row, string $field): bool
    {
        $v = $row->fields[$field] ?? null;
        if (self::isEmpty($v)) { return false; }
        $same = array_filter((array) ($row->fieldSources[$field] ?? []), static fn($e): bool => is_array($e) && is_scalar($e['value'] ?? null) && is_scalar($v)
            && trim((string) $e['value']) === trim((string) $v));
        if ($same === []) { return true; }
        foreach ($same as $e) {
            if (!in_array(\App\Lib\Harvester\Read\Traceability::FLAG, (array) ($e['flags'] ?? []), true)) { return true; }
        }
        return false;
    }
}
