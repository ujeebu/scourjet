<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{Normalizer, PlaceList};

/**
 * A row whose place column names several places (Entity\PlaceList: a brand's branches summed up in one address, "Saldanha,
 * Av. República, and Parque das Nações", read off a page that lists them) is no place: it is flagged for the person's check
 * (its value's sources carry PlaceList::FLAG: Service\RowChecks lists it in "Needs a check" with the reason), and the
 * duplicate matcher never reads it as an address (Normalizer::localityTokens). Run at each pass end (RelevanceCuts::apply)
 * and with every re-match (Rematch: a pass's start and Setup's Merge duplicates), so the rows a search holds already are
 * flagged with no new read. Local and free; a row the person kept or cut is left as it is.
 */
final class PlaceLists
{
    /** Flags the rows of $ds whose place column names several places. @return list<string> the rows flagged now */
    public static function flag(Rows $rows, Dataset $ds): array
    {
        $fields = Normalizer::localityFieldNames($ds->schema);
        if ($fields === []) { return []; }
        $flagged = [];
        foreach ($rows->rows($ds->id) as $row) {
            if ($row->reviewState !== 'pending' || self::pending($row, $fields) === []) { continue; }
            $saved = $rows->updateRow($ds->id, $row->id, static function (DatasetRow $r) use ($fields): ?DatasetRow {
                $todo = $r->reviewState === 'pending' ? self::pending($r, $fields) : [];
                if ($todo === []) { return null; }
                $sources = $r->fieldSources;
                foreach ($todo as $f) {
                    $value = trim((string) $r->fields[$f]);
                    $entries = array_values((array) ($sources[$f] ?? []));
                    $marked = false;
                    foreach ($entries as $i => $e) {
                        if (!is_array($e) || !is_scalar($e['value'] ?? null) || trim((string) $e['value']) !== $value) { continue; }
                        $entries[$i]['flags'] = array_values(array_unique([...(array) ($e['flags'] ?? []), PlaceList::FLAG]));
                        $marked = true;
                    }
                    // A value with no source of its own (a hand edit) gets one, flagged, at the row's own source.
                    if (!$marked) { $entries[] = ['value' => $r->fields[$f], 'host' => (string) ($r->source['host'] ?? ''), 'url' => (string) ($r->source['url'] ?? ''), 'flags' => [PlaceList::FLAG]]; }
                    $sources[$f] = $entries;
                }
                return $r->with(['fieldSources' => $sources]);
            });
            if ($saved !== null) { $flagged[] = $row->id; }
        }
        return $flagged;
    }

    /**
     * The place columns of $row whose value names several places and is not flagged so yet.
     * @param list<string> $fields @return list<string>
     */
    private static function pending(DatasetRow $row, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            $v = $row->fields[$f] ?? null;
            if (!is_string($v) || !PlaceList::severalPlaces($v)) { continue; }
            $done = false;
            foreach ((array) ($row->fieldSources[$f] ?? []) as $e) {
                if (is_array($e) && is_scalar($e['value'] ?? null) && trim((string) $e['value']) === trim($v) && in_array(PlaceList::FLAG, (array) ($e['flags'] ?? []), true)) { $done = true; break; }
            }
            if (!$done) { $out[] = $f; }
        }
        return $out;
    }
}
