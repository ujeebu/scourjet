<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The rows a search counts as found: kept (not cut) and confirmed. A row whose value for a range
 * the request names is unknown or unconfirmed, a condition it requires not settled, or whose item
 * qualifier is unknown, is kept and marked (Service\RelevanceCuts, RowConfirmation) but not yet one
 * of the rows asked for; a lead is no row at all.
 * A thin row (its name and links only) counts once its wanted columns were tried on its own page
 * (a page was read for them: a read that failed tried nothing).
 * The row limit, the stop it makes and the next pass's row target count these rows only.
 */
final class KeptRows
{
    /** @param array<int, mixed> $schema the dataset's columns: a thin row (its name and a link only) counts once its wanted columns were tried */
    public static function confirmed(DatasetRow $row, array $schema = []): bool
    {
        if ($row->reviewState === 'cut') { return false; }
        if (!empty($row->notes[RowConfirmation::NOTE])) { return false; }
        foreach (['relevance', 'item'] as $note) {
            if ((($row->notes[$note] ?? [])['class'] ?? null) === 'unconfirmed') { return false; }
        }
        if ($schema !== [] && self::thin($row->fields, $schema)) {
            // Only its name and a link: it counts once its wanted columns were tried on a page of its own (a fill or a detail read).
            foreach (self::wanted($schema) as $f) {
                // A page was read for it (a fill or a detail read); a read that failed tried nothing.
                foreach ((array) ($row->notes['attempts'][$f] ?? []) as $byVia) {
                    if (is_array($byVia) && !empty($byVia['read'])) { return true; }
                }
            }
            return false;
        }
        return true;
    }

    /**
     * True when a row holds no value of a wanted column: only its identity and links (a list
     * article's name and website). A schema with no such column has no thin rows.
     *
     * @param array<string, mixed> $fields @param array<int, mixed> $schema
     */
    public static function thin(array $fields, array $schema): bool
    {
        $wanted = self::wanted($schema);
        if ($wanted === []) { return false; }
        foreach ($wanted as $f) {
            $v = $fields[$f] ?? null;
            if ($v !== null && $v !== '' && $v !== []) { return false; }
        }
        return true;
    }

    /**
     * True when the row was confirmed on the entity's own site: one of its sources (where it was
     * seen, where a value was read) is on the host of its own website (a website column whose
     * value is the entity's own site, Attribution\OwnWebsite: never a directory or booking
     * profile, a social or maps link), or is its own page (the schema's link to an entry's own
     * page, Read\EntityLink). A row whose every source is a third party's (a listing, a document,
     * a reseller) is not; neither is a row with no own site known.
     *
     * @param array<int, mixed> $schema
     */
    public static function onOwnSite(DatasetRow $row, array $schema): bool
    {
        $bare = static fn(string $u): string => preg_replace('/^www\./', '', strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $u) === 1 ? $u : 'https://' . $u, PHP_URL_HOST) ?: ''))) ?? '';
        $id = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schema) ?? '';
        $name = is_scalar($row->fields[$id] ?? null) ? (string) $row->fields[$id] : '';
        $hosts = [];
        foreach (\App\Lib\Harvester\Entity\Normalizer::websiteFieldNames($schema) as $f) {
            $v = $row->fields[$f] ?? null;
            if (is_string($v) && trim($v) !== '' && \App\Lib\Harvester\Attribution\OwnWebsite::verdict($v, $name) === \App\Lib\Harvester\Attribution\OwnWebsite::OWN && ($h = $bare(trim($v))) !== '') { $hosts[$h] = true; }
        }
        $link = \App\Lib\Harvester\Read\EntityLink::field($schema);
        $ownPage = $link !== null && is_string($row->fields[$link] ?? null) ? rtrim(trim($row->fields[$link]), '/') : '';
        if ($hosts === [] && $ownPage === '') { return false; }
        $urls = [(string) ($row->source['url'] ?? '')];
        foreach ($row->sources as $seen) { if (is_array($seen)) { $urls[] = (string) ($seen['url'] ?? ''); } }
        foreach ($row->fieldSources as $entries) {
            foreach ((array) $entries as $e) { if (is_array($e)) { $urls[] = (string) ($e['url'] ?? ''); } }
        }
        foreach ($urls as $u) {
            if ($u === '') { continue; }
            if (isset($hosts[$bare($u)]) || ($ownPage !== '' && rtrim($u, '/') === $ownPage)) { return true; }
        }
        return false;
    }

    /** The columns a row is wanted for beyond its identity and its links. @param array<int, mixed> $schema @return list<string> */
    public static function wanted(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            if ($name === '' || $role === 'identity' || $type === 'url') { continue; }
            $out[] = $name;
        }
        return $out;
    }

    /** @param iterable<DatasetRow> $rows @param array<int, mixed> $schema */
    public static function count(iterable $rows, array $schema = []): int
    {
        $n = 0;
        foreach ($rows as $r) { if (self::confirmed($r, $schema)) { $n++; } }
        return $n;
    }
}
