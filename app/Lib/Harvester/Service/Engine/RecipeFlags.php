<?php
namespace App\Lib\Harvester\Service\Engine;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Read\Traceability;

/**
 * What a pass does when a learned recipe fails a check (Read\LayoutRecipes' onSuspect): every
 * value the stored rows keep from the pages the recipe read since its last agreeing check is
 * flagged unverified (Traceability::FLAG) in its field sources. The value stays in the row, so
 * the user still sees it, but it counts toward no coverage and forms no entity key, and a later
 * read of the field may replace it. Each row is changed under its own lock (FillStore::update);
 * no other lock is held.
 */
final class RecipeFlags
{
    /** @return callable(string $host, list<string> $urls): int the rows flagged */
    public static function flagger(FillStore $store): callable
    {
        return static function (string $host, array $urls) use ($store): int {
            $set = array_fill_keys($urls, true);
            $n = 0;
            foreach ($store->allRows() as $row) {
                if (!self::readOn($row, $set)) {
                    continue;
                }
                $saved = $store->update($row->id, static function (DatasetRow $fresh) use ($set): DatasetRow {
                    $sources = $fresh->fieldSources;
                    foreach ($sources as $field => $entries) {
                        foreach ((array) $entries as $i => $e) {
                            if (is_array($e) && isset($set[(string) ($e['url'] ?? '')])) {
                                $sources[$field][$i]['flags'] = array_values(array_unique([...(array) ($e['flags'] ?? []), Traceability::FLAG]));
                            }
                        }
                    }
                    return $fresh->with(['fieldSources' => $sources]);
                });
                $n += $saved !== null ? 1 : 0;
            }
            return $n;
        };
    }

    /** @param array<string,true> $set */
    private static function readOn(DatasetRow $row, array $set): bool
    {
        foreach ($row->fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                if (is_array($e) && isset($set[(string) ($e['url'] ?? '')])) {
                    return true;
                }
            }
        }
        return false;
    }
}
