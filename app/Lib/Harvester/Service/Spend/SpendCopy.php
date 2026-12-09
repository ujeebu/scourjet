<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\{CostDisplay, CostPerRow, Dollars};

/**
 * The words of every spend figure, money always in the one formatter (Dollars: two decimals, "under $0.01" below a cent),
 * each a compact labelled line where it stands alone ("This run: ...", "Next run: ...").
 * Hosted: credits and the money they come to ("5,190 credits, about $1.25"), or the page credits "plus AI, not priced
 * yet" when the AI can't be priced, never a smaller number as if it were the total, and with no page credits the AI alone
 * ("AI, not priced yet", never "0 credits"). Self-hosted: credits and the AI dollars the person's own key paid ("300
 * credits and $0.37 of AI"). An estimate is in the same units ("6,980 credits (about $1.68)", "640 credits and $0.31 of
 * AI"), and an AI part it has no figure for is said not estimated, never implied zero.
 */
final class SpendCopy
{
    /** One figure; $soFar for a pass going on. */
    public static function figure(SpendFigure $f, bool $soFar = false): string
    {
        $later = $soFar ? ' so far' : '';
        if (!$f->hosted) { return self::creditsAndAi($f) . $later; }
        if (self::aiOnlyUnpriced($f)) { return 'AI' . $later . ', not priced yet'; }
        if ($f->unpriced) { return CostDisplay::credits($f->credits) . $later . ' plus AI, not priced yet'; }
        return CostDisplay::credits($f->credits) . $later . (($f->money ?? 0.0) > 0.0 ? ', ' . Dollars::about($f->money) : '');
    }

    /**
     * The search's cost a row over the $rows it keeps, as CostPerRow says it: "130 credits a row, about $0.03" hosted,
     * "7.5 credits a row" self-hosted (the AI is the person's own bill), "... plus AI, not priced yet" when the AI can't
     * be priced; '' before the first row or while nothing is spent in credits.
     */
    public static function perRow(SpendFigure $f, int $rows): string
    {
        if ($rows <= 0 || $f->credits <= 0) { return ''; }
        $line = CostPerRow::credits($f->credits / $rows);
        if ($f->hosted && $f->unpriced) { return $line . ' plus AI, not priced yet'; }
        return $line . ($f->hosted && ($f->money ?? 0.0) > 0.0 ? ', ' . Dollars::about($f->money / $rows) : '');
    }

    /**
     * The search's line: what it spent, the planning AI never left unsaid (checkpoint A). The planning is charged when it is
     * done, so it is spent like the rest; when it is all the search spent, it is said as such: "Spent 1,480 credits on
     * planning, about $0.36" hosted, "Spent $0.12 of AI on planning" self-hosted. Hosted, an old record's planning not charged
     * yet (planned before planning was charged step by step) goes with the run it is charged with ("Planning AI: about 695
     * credits, charged with run 1"), without a figure when it can't be priced. "Nothing spent yet" only when nothing was used.
     */
    public static function header(SpendSummary $s): string
    {
        $f = $s->search;
        $planning = $f->hosted && $s->planningPendingUsd > 0.0 ? self::planningPending($s) : '';
        if ($f->isZero()) { return $planning !== '' ? $planning : 'Nothing spent yet'; }
        if ($s->onlyPlanning() && $planning === '') { return 'Spent ' . self::onPlanning($f); }
        $line = 'Spent ' . (self::aiOnlyUnpriced($f) ? 'on ' : '') . self::figure($f, $f->live);
        return $planning !== '' ? $line . '. ' . $planning : $line;
    }

    /**
     * The header's words for a list's spend column (Home's Your searches): the figure, then the money on a line under it, with
     * no "Spent" (the column says it). Hosted ["8,095 credits", "about $1.94"], ["1,802 credits so far", "about $0.43"],
     * ["1,480 credits on planning", "about $0.36"], ["410 credits", "plus AI, not priced yet"]; self-hosted ["300 credits",
     * "$0.12 of AI"], the AI alone with no credits. Nothing spent, or an old record's planning still to charge: the header
     * whole, alone. @return array{0: string, 1: string}
     */
    public static function listed(SpendSummary $s): array
    {
        $f = $s->search;
        if ($f->isZero() || ($f->hosted && $s->planningPendingUsd > 0.0)) { return [self::header($s), '']; }
        $tail = ($f->live ? ' so far' : '') . ($s->onlyPlanning() ? ' on planning' : '');
        if (!$f->hosted) {
            $ai = round($f->aiUsd, 6) > 0.0 ? Dollars::amount($f->aiUsd) . ' of AI' : '';
            return $f->credits === 0 && $ai !== '' ? [$ai . $tail, ''] : [CostDisplay::credits($f->credits) . $tail, $ai];
        }
        if (self::aiOnlyUnpriced($f)) { return ['AI' . $tail, 'not priced yet']; }
        if ($f->unpriced) { return [CostDisplay::credits($f->credits) . $tail, 'plus AI, not priced yet']; }
        return [CostDisplay::credits($f->credits) . $tail, ($f->money ?? 0.0) > 0.0 ? Dollars::about($f->money) : ''];
    }

    /**
     * The one short figure beside the command center's status pill (spec item 19), the header's words cut to the figure:
     * hosted "9,159 credits · $2.20" (the money as Dollars::amount says it), "300 credits · AI not priced yet" when the AI
     * can't be priced; self-hosted "570 credits · $0.42 of AI", the AI alone with no credits. Before anything is spent, run
     * 1's estimate ("Run 1 about 6,433 credits", self-hosted with its AI), else "Nothing spent yet". Once planning is charged
     * the figure is what was spent (the planning in it). The runs, the parts and the units are the popover's (header(),
     * runFigure(), part(), legend()).
     */
    public static function short(SpendSummary $s): string
    {
        $f = $s->search;
        if (!$f->isZero()) { return self::shortOf($f, false); }
        if ($s->next === null || $s->nextRun !== 1) { return 'Nothing spent yet'; }
        return self::aiOnlyUnpriced($s->next) ? 'Run 1: AI not priced yet' : 'Run 1 about ' . self::shortOf($s->next, true);
    }

    /**
     * short() in as few characters as one line of the top line takes (its pill): "20.9k cr · $5.02" (hosted, credits with
     * the money they cost), "9.2k cr · $2.20 AI" (self-hosted, the AI its own bill), "Run 1 ~6.4k cr", "Nothing spent".
     * The words in full stay short()'s, in the pill's name and its popover.
     */
    public static function tiny(SpendSummary $s): string
    {
        $f = $s->search;
        if (!$f->isZero()) { return self::tinyOf($f, false); }
        if ($s->next === null || $s->nextRun !== 1) { return 'Nothing spent'; }
        return self::aiOnlyUnpriced($s->next) ? 'Run 1: AI unpriced' : 'Run 1 ~' . self::tinyOf($s->next, true);
    }

    private static function tinyOf(SpendFigure $f, bool $estimate): string
    {
        $parts = $f->credits > 0 || (!$f->hosted && $f->aiUsd <= 0.0) ? [CostDisplay::compact((float) $f->credits) . ' cr'] : [];
        if ($f->hosted && $f->unpriced) { $parts[] = 'AI unpriced'; }
        elseif ($f->hosted && !$estimate && ($f->money ?? 0.0) > 0.0) { $parts[] = Dollars::amount($f->money); }
        elseif (!$f->hosted && round($f->aiUsd, 6) > 0.0) { $parts[] = Dollars::amount($f->aiUsd) . ' AI'; }
        return $parts === [] ? '0 cr' : implode(' · ', $parts);
    }

    /**
     * A figure in short()'s words; an estimate ($estimate) also says an AI part it has no figure for, and hosted carries no
     * money (its credits include the AI already).
     */
    private static function shortOf(SpendFigure $f, bool $estimate): string
    {
        $parts = $f->credits > 0 || (!$f->hosted && $f->aiUsd <= 0.0) ? [CostDisplay::credits($f->credits)] : [];
        if ($f->hosted && $f->unpriced) { $parts[] = 'AI not priced yet'; }
        elseif ($f->hosted && !$estimate && ($f->money ?? 0.0) > 0.0) { $parts[] = Dollars::amount($f->money); }
        elseif (!$f->hosted && round($f->aiUsd, 6) > 0.0) { $parts[] = Dollars::amount($f->aiUsd) . ' of AI'; }
        if ($estimate && $f->aiUnknown) { $parts[] = 'AI not estimated'; }
        return $parts === [] ? CostDisplay::credits(0) : implode(' · ', $parts);
    }

    /**
     * The next run's estimate under the header, a labelled line: "Next run: about 640 credits and $0.31 of AI"; before the
     * first run ($run 1) it is run 1's, "Run 1, estimated: about 420 credits ..." (never a "next" run before any ran).
     * '' without one.
     */
    public static function next(?SpendFigure $next, int $run = 0): string
    {
        return $next === null ? '' : self::nextLabel($run) . self::about($next);
    }

    /** The estimate line's label: "Run 1, estimated: " before the first run, else "Next run: ". */
    public static function nextLabel(int $run): string
    {
        return $run === 1 ? 'Run 1, estimated: ' : 'Next run: ';
    }

    /**
     * A run's figure in the popover's list of runs: hosted its credits ("2,896 credits", the money is the total's), "... plus
     * AI, not priced yet" when its AI can't be priced; self-hosted its credits and the AI dollars ("300 credits and $0.37 of
     * AI"); "so far" while the page follows it.
     */
    public static function runFigure(SpendFigure $run): string
    {
        $later = $run->live ? ' so far' : '';
        if (!$run->hosted) { return self::creditsAndAi($run) . $later; }
        if (self::aiOnlyUnpriced($run)) { return 'AI' . $later . ', not priced yet'; }
        return CostDisplay::credits($run->credits) . $later . ($run->unpriced ? ' plus AI, not priced yet' : '');
    }

    /** The rows a run added: "22 new rows", "1 new row". */
    public static function newRows(int $n): string
    {
        return number_format($n) . ($n === 1 ? ' new row' : ' new rows');
    }

    /**
     * A part's amount, a figure in its column: hosted its credits ("1,397"), "Not priced yet" for AI that can't be priced;
     * self-hosted its credits, and its AI in dollars ("$0.28", "under $0.01"), both where it has both ("12 and $0.01").
     */
    public static function part(SpendPart $part, bool $hosted): string
    {
        $credits = number_format($part->credits);
        if ($hosted) {
            if (!$part->unpriced) { return $credits; }
            return $part->credits > 0 ? $credits . ' plus AI, not priced yet' : 'Not priced yet';
        }
        if (round($part->aiUsd, 6) <= 0.0) { return $credits; }
        return ($part->credits > 0 ? $credits . ' and ' : '') . Dollars::amount($part->aiUsd);
    }

    /**
     * What the units mean, each edition's, short enough for one line of a phone: hosted one balance in credits, self-hosted
     * two bills (the data provider's credits, the AI provider's dollars).
     */
    public static function legend(bool $hosted): string
    {
        return $hosted ? 'Credits include AI' : 'Data provider credits, plus AI from your AI provider';
    }

    /**
     * An estimate's price in its edition's units, for a sentence to say "about" before it: "6,980 credits (about $1.68)"
     * hosted, "640 credits and $0.31 of AI" self-hosted; "..., AI cost not estimated" when it has no AI figure; hosted
     * AI that can't be priced "410 credits plus AI, not priced yet" (no page credits: "AI, not priced yet").
     */
    public static function price(SpendFigure $f): string
    {
        $unknown = $f->aiUnknown ? ', AI cost not estimated' : '';
        if (!$f->hosted) { return ($f->aiUsd > 0.0 ? self::creditsAndAi($f) : CostDisplay::credits($f->credits)) . $unknown; }
        if (self::aiOnlyUnpriced($f)) { return 'AI, not priced yet'; }
        if ($f->unpriced) { return CostDisplay::credits($f->credits) . ' plus AI, not priced yet'; }
        return CostDisplay::credits($f->credits) . (($f->money ?? 0.0) > 0.0 ? ' (' . Dollars::about($f->money) . ')' : '') . $unknown;
    }

    /**
     * The estimate's price with "about" before it ("about 640 credits and $0.31 of AI"), where it reads: never "about AI",
     * never "about under $0.01" (a bound already).
     */
    public static function about(SpendFigure $f): string
    {
        $price = self::price($f);
        return self::aiOnlyUnpriced($f) || str_starts_with($price, 'under ') ? $price : 'about ' . $price;
    }

    /**
     * The plan-ready card's line under its cost: what planning used, and hosted that it is charged whatever comes next
     * ("Planning used 1,480 credits, charged whether you proceed or not."); self-hosted the AI the person's key paid
     * ("Planning used $0.12 of AI."). '' when planning used nothing, or it can't be priced (the header says so).
     */
    public static function planningUsed(SpendSummary $s): string
    {
        $part = $s->planningPart();
        if ($part === null) { return ''; }
        if (!$s->search->hosted) { return round($part->aiUsd, 6) > 0.0 ? 'Planning used ' . Dollars::amount($part->aiUsd) . ' of AI.' : ''; }
        if ($part->unpriced || $part->credits <= 0) { return ''; }
        return 'Planning used ' . CostDisplay::credits($part->credits) . ', charged whether you proceed or not.';
    }

    /**
     * A search the person stopped before its first run (the nothing-found card's "Cancelled before it ran"): no page was read,
     * and what planning used is said, charged when it was done ("Planning used $0.02 of AI; nothing else was read or spent."),
     * never "nothing was spent" beside it. Hosted without a price, said without a figure.
     */
    public static function cancelledBeforeRun(SpendSummary $s): string
    {
        $part = $s->planningPart();
        if ($part === null) { return 'Stopped by you before the first run, so nothing was read or spent.'; }
        if ($s->search->hosted && ($part->unpriced || $part->credits <= 0)) {
            return 'Stopped by you before the first run, so nothing was read. Planning used AI, not priced yet.';
        }
        $used = $s->search->hosted ? CostDisplay::credits($part->credits) : Dollars::amount($part->aiUsd) . ' of AI';
        // Planning was not all it spent (a question asked of the assistant): the header says the rest.
        if (!$s->onlyPlanning()) { return 'Stopped by you before the first run, so nothing was read. Planning used ' . $used . '.'; }
        return 'Stopped by you before the first run. Planning used ' . $used . '; nothing else was read or spent.';
    }

    /**
     * A figure that is all planning, as the header says it: "1,480 credits on planning, about $0.36" hosted ("on planning, AI
     * not priced yet" without a price), "$0.12 of AI on planning" self-hosted.
     */
    private static function onPlanning(SpendFigure $f): string
    {
        if (!$f->hosted) { return self::creditsAndAi($f) . ' on planning'; }
        if (self::aiOnlyUnpriced($f)) { return 'on planning, AI not priced yet'; }
        return CostDisplay::credits($f->credits) . ' on planning' . ($f->unpriced ? ' plus AI, not priced yet' : (($f->money ?? 0.0) > 0.0 ? ', ' . Dollars::about($f->money) : ''));
    }

    /**
     * Hosted, an old record's planning AI not charged yet (a search planned before planning was charged step by step) and the
     * run it is charged with, as it was promised when it was planned; without a price, said without a figure. A run going on
     * is charged with it ("charged with run 2"); otherwise it is charged only if the next run runs ("charged only when run 1
     * runs"). Every search planned since has its planning charged when it was done: spent, said in the figure.
     */
    private static function planningPending(SpendSummary $s): string
    {
        $with = $s->runGoesOn ? ', charged with run ' . $s->nextRun : ', charged only when run ' . $s->nextRun . ' runs';
        if ($s->planningPendingCredits === null) { return 'Planning AI: not priced yet' . $with; }
        return 'Planning AI: about ' . CostDisplay::credits(max(1, $s->planningPendingCredits)) . $with;
    }

    /** Hosted, AI that can't be priced and no credits beside it: said as the AI alone, never as "0 credits plus AI". */
    private static function aiOnlyUnpriced(SpendFigure $f): bool
    {
        return $f->hosted && $f->unpriced && $f->credits === 0;
    }

    /** Self-hosted: "300 credits and $0.37 of AI", "300 credits", and with no credits the AI alone ("$0.05 of AI"). */
    private static function creditsAndAi(SpendFigure $f): string
    {
        if (round($f->aiUsd, 6) <= 0.0) { return CostDisplay::credits($f->credits); }
        $ai = Dollars::amount($f->aiUsd) . ' of AI';
        return $f->credits === 0 ? $ai : CostDisplay::credits($f->credits) . ' and ' . $ai;
    }
}
