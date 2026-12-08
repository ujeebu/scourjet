<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Rows a check left unconfirmed: the flag a check puts on a value's sources (the row's identity, its address), each behind
 * the parked change that makes it, so with that change off nothing changes. Such a row stays in the table, partly
 * confirmed (RowConfirmation: Simo, 2026-12-08, every row kept unless a reason contradicts the request), its flagged cell
 * marked with the check's reason. Until then they waited apart in a "Needs a check" view, out of the results and the export.
 * A row the person kept or restored is confirmed: no reason.
 */
final class RowChecks
{
    /**
     * The flags that mean "unconfirmed", each with the parked change that sets it (null: none, always on) and the reason the
     * person sees.
     *
     * @var array<string, array{0: ?string, 1: string}>
     */
    public const FLAGS = [
        \App\Lib\Harvester\Judge\KindCheck::UNCONFIRMED => [\App\Lib\Harvester\Judge\KindCheck::QUALIFIER_SWITCH,
            'its own values do not show it is what the request asks for (its topic, specialty or role)'],
        \App\Lib\Harvester\Discovery\BuyerSources::NO_EVIDENCE => [\App\Lib\Harvester\Discovery\BuyerSources::SWITCH,
            'no page read names it a user, buyer or customer of what the request is about'],
        // A place value that lists several places (a brand's branches summed up): no one place's row (Service\PlaceLists).
        \App\Lib\Harvester\Entity\PlaceList::FLAG => [null, 'its address names several places (a brand\'s branches summed up), not one place'],
    ];

    /** Why the row is not confirmed by a check (its first unconfirmed flag whose change is on), null when none. */
    public static function reason(DatasetRow $r): ?string
    {
        $all = self::reasons($r);
        return $all === [] ? null : (string) reset($all);
    }

    /**
     * The checks' reasons by the column whose value carries the flag, first flag first; [] for a row the person kept or cut.
     *
     * @return array<string, string>
     */
    public static function reasons(DatasetRow $r): array
    {
        if ($r->reviewState !== 'pending') { return []; }   // kept by the person (confirmed), or cut
        $out = [];
        foreach ($r->fieldSources as $field => $entries) {
            foreach ((array) $entries as $e) {
                foreach (is_array($e) ? (array) ($e['flags'] ?? []) : [] as $flag) {
                    $rule = self::FLAGS[(string) $flag] ?? null;
                    if ($rule !== null && ($rule[0] === null || \App\Lib\Harvester\Parked::on($rule[0]))) { $out[(string) $field] ??= ucfirst($rule[1]); }
                }
            }
        }
        return $out;
    }

    /** What a stored count of rows depends on besides the rows: the changes on whose flags mark a row (a cache key's part). */
    public static function stateKey(): string
    {
        return implode(',', array_values(array_filter(array_map(static fn(array $rule): string => (string) $rule[0], self::FLAGS), static fn(string $s): bool => $s !== '' && \App\Lib\Harvester\Parked::on($s))));
    }
}
