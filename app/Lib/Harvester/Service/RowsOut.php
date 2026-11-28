<?php
namespace App\Lib\Harvester\Service;

/**
 * What takes the rows out of a search from its page (docs/ui/in-flight-actions.md): Export (a file, Copy all) and a share
 * link (made or updated). It waits while the search plans, and has nothing to take while there is no row: no empty file, no
 * empty link. During a run with rows it goes on, a partial export being useful. The page holds Export and Share the same
 * way (sj.js sjHold); this is the rule when the page is bypassed (a link kept open, two tabs, a script).
 */
final class RowsOut
{
    public const NOTHING = 'Nothing to export yet.';

    /** The search page's ?err= code of each reason (DatasetErrors says it back). */
    private const CODES = ['busy_planning' => InFlight::PLANNING, 'nothing_to_export' => self::NOTHING];

    /**
     * Why the rows of $datasetId can't go out now ('' when they can): InFlight::PLANNING while it plans, else NOTHING when
     * $count (how many rows would go out, asked only once the planning is known to be over) is none.
     *
     * @param \Closure(): int $count
     */
    public static function refusal(RunService $svc, string $datasetId, \Closure $count): string
    {
        if ((new InFlight($svc))->planning($datasetId)) { return InFlight::PLANNING; }
        return $count() > 0 ? '' : self::NOTHING;
    }

    /** The search page's ?err= code for a reason above ('' for any other). */
    public static function code(string $why): string
    {
        return (string) (array_search($why, self::CODES, true) ?: '');
    }

    /** The reason a ?err= code says, '' when it is not one of these. */
    public static function said(string $code): string
    {
        return self::CODES[$code] ?? '';
    }
}
