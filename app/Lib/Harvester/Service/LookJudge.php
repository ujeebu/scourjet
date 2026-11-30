<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A search planned again after its first look (FirstLook: the person changed what the plan assumed, or its words, before the run)
 * keeps the look's rows, each judged again under the new plan's checks: what one row is and what makes it count (the row-kind
 * net, asked as the request now qualifies its rows: what counts is what the person changed), the place, the ranges and conditions
 * (RelevanceCuts, as a pass end applies them). Called by the planning, once the new
 * reading and setup are saved and the plan drafted (PlanWorkflow::planAndBegin), so its AI is that planning step's.
 *
 * The rows the person marked (kept, restored or cut) are theirs and left as they are. Every other row of the looks is judged
 * from scratch: its verdicts under the old plan go, and a cut the old plan's checks made is undone, reversibly (the new checks
 * cut it again when they still reject it). A row the new plan rejects is cut, with its reason led by REPLANNED: "Cut when the plan
 * changed: <why>". A row that still fits stays, one of the run's first rows. The self-check's note about the old plan goes too:
 * what it changed was that plan's.
 */
final class LookJudge
{
    /** Which rows judgeAgain() takes: the first look's (a plan made again before the run), or every row (a change applied after a run). */
    public const LOOK_ROWS = 'look';
    public const ALL_ROWS = 'all';

    public function __construct(private readonly DatasetRecords $records, private readonly Rows $rows, private readonly RelevanceCuts $relevance) {}

    /**
     * @param string $which LOOK_ROWS (the look's rows) or ALL_ROWS (every row the engine judged: a change applied after a run, Service\PlanChange)
     * @return list<string> the rows the new plan cut
     */
    public function judgeAgain(string $datasetId, string $which = self::LOOK_ROWS): array
    {
        $again = [];
        foreach ($this->rows->rows($datasetId, ['includeCut' => true]) as $r) {
            if (($which === self::LOOK_ROWS && FirstLook::runOf($r) === null) || !self::engines($r)) { continue; }
            $fresh = $this->rows->updateRow($datasetId, $r->id, static fn(DatasetRow $x): ?DatasetRow => self::engines($x)
                ? $x->with(['reviewState' => 'pending', 'reviewReason' => null,
                    'notes' => array_diff_key($x->notes, ['relevance' => 1, 'kind' => 1, RelevanceCuts::HELD_NOTE => 1])])
                : null);
            if ($fresh !== null) { $again[$r->id] = true; }
        }
        $this->records->patch($datasetId, static fn(\App\Lib\Harvester\Domain\Dataset $d): array => ['stats' => array_diff_key($d->stats, ['self_check' => 1])]);
        if ($again === []) { return []; }
        $this->relevance->apply($datasetId, true);

        $cut = [];
        foreach ($this->rows->rows($datasetId, ['includeCut' => true]) as $r) {
            if (!isset($again[$r->id]) || $r->reviewState !== 'cut' || empty($r->notes['relevance']['cut'])) { continue; }
            $saved = $this->rows->updateRow($datasetId, $r->id, static function (DatasetRow $x): ?DatasetRow {
                $why = (string) ($x->notes['relevance']['reason'] ?? $x->reviewReason ?? '');
                if ($x->reviewState !== 'cut' || empty($x->notes['relevance']['cut']) || str_starts_with($why, FirstLook::REPLANNED)) { return null; }
                $reason = FirstLook::REPLANNED . ($why !== '' ? mb_strtolower(mb_substr($why, 0, 1)) . mb_substr($why, 1) : 'it no longer fits');
                // The reason the person sees and the cut's own (a location cut comes back only when both still say the same).
                return $x->with(['reviewReason' => $reason, 'notes' => ['relevance' => ['reason' => $reason, 'replanned' => true] + $x->notes['relevance']] + $x->notes]);
            });
            if ($saved !== null) { $cut[] = $r->id; }
        }
        return $cut;
    }

    /** The row is the engine's to judge: pending, or cut by a check (never one the person marked: kept, restored or cut by them). */
    private static function engines(DatasetRow $r): bool
    {
        return $r->reviewState === 'pending'
            || ($r->reviewState === 'cut' && $r->reviewCode === null && (!empty($r->notes['relevance']['cut']) || RelevanceCuts::heldOverLimit($r)));
    }
}
