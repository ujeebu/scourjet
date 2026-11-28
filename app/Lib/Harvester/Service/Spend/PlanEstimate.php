<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\CostPerRow;

/**
 * The plan card's estimate, one calculation (checkpoint A, review blocker 1): what the run it starts is expected to take
 * (the one spend truth's estimate, SpendSummary rule 9, in the edition's units), the rows the plan expects, and what a row
 * costs, so the three agree arithmetically. A row's cost is the estimate that reads the whole plan (what finishing takes
 * when the plan needs more runs than one, else the run it starts) over the rows expected, a range over their range
 * (3,217 credits over 120 to 400 rows: "about 8 to 27 credits a row"), said on the line beside the rows it divides by.
 * None when it can't be one calculation: no fewest rows to divide by, or hosted AI with no price (the credits would leave
 * it out). Self-hosted it is in credits, as the price's credits are; the AI is the person's own bill.
 *
 * The default PlanEstimator (SpendRoot::planEstimator): the one place the card's estimate is made, so the large-datasets
 * plan can replace it, with its scaled limits, and the card, the plan-ready line and the strip's run line follow.
 */
final class PlanEstimate implements PlanEstimator
{
    public function card(SpendSummary $s, array $pending, array $supply): ?array
    {
        if ($s->next === null) { return null; }
        $max = (int) ($supply['max'] ?? 0);
        $rows = $max > 0 ? [max(0, (int) ($supply['min'] ?? 0)), $max] : null;
        $over = $s->finish ?? $s->next;
        // The rows of the share the run reads before its time limit (supply.share, ExpectedRows) are over that share's credits.
        $share = max(0.0, min(1.0, (float) ($supply['share'] ?? 1.0)));
        $range = $rows !== null && !$over->unpriced ? self::range((float) $over->credits * $share, $rows[0], $rows[1]) : null;
        $perRow = $range !== null ? ['credits' => (int) round($over->credits * $share), 'low' => $range[0], 'high' => $range[1], 'over' => $s->finish !== null ? 'finish' : 'next'] : null;
        $words = $perRow !== null ? self::words($perRow['low'], $perRow['high']) : '';
        $finish = '';
        if ($s->finish !== null) {
            $passes = max(1, (int) ($pending['to_finish']['passes'] ?? 1));
            $finish = 'To finish: ' . SpendCopy::about($s->finish) . ' more over ' . $passes . ($passes === 1 ? ' run' : ' runs')
                . ($perRow !== null && $perRow['over'] === 'finish' ? ', ' . $words : '');
        }
        $about = SpendCopy::about($s->next);
        return [
            'price' => ucfirst($about),
            'about' => $about,
            'seconds' => (float) ($pending['est_seconds'] ?? 0),
            'rows' => $rows === null ? '' : self::rowsExpected($rows) . ($perRow !== null && $perRow['over'] === 'next' ? ', ' . $words : ''),
            'finish' => $finish,
            'perRow' => $perRow,
        ];
    }

    /** What a row costs of $credits over $min to $max rows, in words ("about 0.5 to 1.2 credits a row"); null when it can't be said. */
    public static function perRowWords(float $credits, int $min, int $max): ?string
    {
        $r = self::range($credits, $min, $max);
        return $r !== null ? self::words($r[0], $r[1]) : null;
    }

    /** $credits over the most rows and over the fewest: [low, high]; null with no credits or no fewest rows. @return array{0: float, 1: float}|null */
    private static function range(float $credits, int $min, int $max): ?array
    {
        if ($credits <= 0.0 || $min <= 0 || $max < $min) { return null; }
        return [$credits / $max, $credits / $min];
    }

    private static function words(float $low, float $high): string
    {
        $lo = CostPerRow::number($low);
        $hi = CostPerRow::number($high);
        return 'about ' . ($lo === $hi ? CostPerRow::credits($low) : $lo . ' to ' . CostPerRow::credits($high));
    }

    /** @param array{0: int, 1: int} $rows */
    private static function rowsExpected(array $rows): string
    {
        return ($rows[0] === $rows[1] ? number_format($rows[1]) : number_format($rows[0]) . ' to ' . number_format($rows[1])) . ' rows expected';
    }
}
