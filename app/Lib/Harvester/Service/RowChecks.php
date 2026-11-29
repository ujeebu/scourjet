<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Rows a check left unconfirmed need the person's check before they are results (the operator's rule, 2026-11-20): they
 * are left out of Results, their counts and the default export, and listed in the workbook's "Needs a check" view with
 * the check's reason, where each row has Restore and Cut (a row the person restored is kept: confirmed). One rule for
 * every check that marks a row so: the flag a check puts on the row's identity (a value's sources' `flags`), each behind the
 * parked change that makes it, so with that change off nothing changes (a row flagged while it was on counts as before).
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

    /** Why the row needs a check (its first unconfirmed flag whose change is on), null when it needs none. */
    public static function reason(DatasetRow $r): ?string
    {
        if ($r->reviewState !== 'pending') { return null; }   // kept by the person (confirmed), or cut
        foreach ($r->fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                foreach (is_array($e) ? (array) ($e['flags'] ?? []) : [] as $flag) {
                    $rule = self::FLAGS[(string) $flag] ?? null;
                    if ($rule !== null && ($rule[0] === null || \App\Lib\Harvester\Parked::on($rule[0]))) { return ucfirst($rule[1]); }
                }
            }
        }
        return null;
    }

    /** What a stored count of results depends on besides the rows: the changes on whose flags make a row wait (a cache key's part). */
    public static function stateKey(): string
    {
        return implode(',', array_values(array_filter(array_map(static fn(array $rule): string => (string) $rule[0], self::FLAGS), static fn(string $s): bool => $s !== '' && \App\Lib\Harvester\Parked::on($s))));
    }

    /** True when the row waits for the person's check: not a result yet. */
    public static function needsCheck(DatasetRow $r): bool
    {
        return self::reason($r) !== null;
    }
}
