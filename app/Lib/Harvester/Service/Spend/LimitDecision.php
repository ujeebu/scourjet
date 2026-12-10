<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\{CostDisplay, Dollars};
use App\Lib\Harvester\Domain\SearchState;

/**
 * The limit decision's words (checkpoint A, review point 5, walkthrough 2): a search waits for the person's OK before a run that
 * goes past one of its "ask me past" limits. Compact labelled lines in the edition's units:
 * - what the run (or the fill) is expected to take, its price from the one spend truth (SpendSummary::view's nextAbout);
 * - the limit's own sums, as SearchLoop counts it: what it counts so far, what that comes to with the run, and where that
 *   stands against this search's limit in the figures shown, so the difference is the one they imply ("570 spent, about
 *   1,210 with run 2, 210 past this search's 1,000-credit limit"; "at" it; "N under" it when the limit was raised).
 *   The credit limit counts as LimitCredits does (hosted the AI too, in the credits shown everywhere, the planning aside;
 *   self-hosted the page credits), and its line says the sums the run gate compared and kept (pending.limit); a decision saved before the gate
 *   kept them is said from its own figures, as it was. Hosted sums made while the balance could not be read leave the AI
 *   out, and a plain line after the others says so (note). The AI limit counts the AI dollars (hosted, as credits at the
 *   account's price); a balance that could not be read and a search with an allowance (made over the API: what was
 *   approved) say so instead;
 * - what finishing takes, "more" than what is spent, from the same truth (finishAbout).
 */
final class LimitDecision
{
    /** Hosted, the credit line's sums leave the AI out when the balance could not be read (LimitSums::$withoutAi): said once. */
    public const WITHOUT_AI = "AI is not counted while the balance can't be read.";

    /**
     * The decision $s waits on, null when it waits on none of these (no pending, the plan card's review, a question).
     *
     * @param array<string,mixed> $view SpendSummary::view() of the search
     * @param int $run the run it starts (its number on screen)
     * @param float $aiSpentUsd the AI its "ask before more AI" limit counts (SearchLoop::aiSpent: its passes' and its actions')
     * @return array{head: string, lines: list<array{0: string, 1: string}>, note?: string, newLimit?: array{min: int, offer: int}}|null
     */
    public static function of(SearchState $s, array $view, int $run, float $aiSpentUsd, SpendPricing $p): ?array
    {
        $pending = $s->pending;
        if ($s->status !== 'waiting' || !is_array($pending) || !empty($pending['review']) || isset($pending['question'])) { return null; }
        $step = trim((string) ($pending['step'] ?? ''));
        $fill = preg_match('/^Filling (.+)$/', $step, $m) === 1;
        [$head, $label, $with] = match (true) {
            $fill => ['fill ' . $m[1], 'The fill', 'the fill'],
            $step === '' || preg_match('/^Pass \d+$/', $step) === 1 => ['start run ' . $run, 'Run ' . $run, 'run ' . $run],
            default => [lcfirst($step), 'Run ' . $run, 'run ' . $run],
        };
        $about = (string) ($view['nextAbout'] ?? '');
        $lines = [[$label . ':', ($about !== '' ? $about . ', ' : '') . self::minutes((float) ($pending['est_seconds'] ?? 0))]];
        $limit = self::limit($s, $pending, $with, $aiSpentUsd, $p);
        if ($limit !== null) { $lines[] = $limit; }
        $to = is_array($pending['to_finish'] ?? null) ? $pending['to_finish'] : null;
        $finish = (string) ($view['finishAbout'] ?? '');
        if ($to !== null && $finish !== '') {
            $passes = max(1, (int) ($to['passes'] ?? 1));
            $lines[] = ['To finish:', $finish . ' more over ' . $passes . ($passes === 1 ? ' run' : ' runs') . ', ' . self::minutes((float) ($to['seconds'] ?? 0))
                . (empty($to['within_limits']) ? ", more than this search's limits allow" : '')];
        }
        return ['head' => 'Waiting for your OK to ' . $head, 'lines' => $lines] + self::note($pending) + self::newLimit($s, $pending);
    }

    /**
     * At the credit limit the person may give the search a new one, or none (the strip's New limit; SearchLoop::approve): the
     * least it may be (a credit past what the search spent) and the figure offered, twice the limit rounded up to a thousand,
     * at least what the run takes it to. Not for a search made over the API (it asks by its allowance).
     * @param array<string,mixed> $pending @return array{newLimit?: array{min: int, offer: int}}
     */
    private static function newLimit(SearchState $s, array $pending): array
    {
        if (($pending['crosses'] ?? null) !== 'credits' || isset($pending['decision_id'])) { return []; }
        $kept = is_array($pending['limit'] ?? null) ? $pending['limit'] : [];
        $spent = (float) ($kept['spent'] ?? $s->credits);
        $cap = (float) ($kept['cap'] ?? $s->limits['ask_credits'] ?? 0);
        $with = (float) ($kept['with'] ?? $spent + (float) ($pending['est_credits'] ?? 0));
        $offer = (int) (ceil(max(2 * $cap, $with + 1, $spent + 1) / 1000) * 1000);
        return ['newLimit' => ['min' => (int) floor($spent) + 1, 'offer' => $offer]];
    }

    /** @param array<string,mixed> $pending @return array{note?: string} */
    private static function note(array $pending): array
    {
        return ($pending['crosses'] ?? null) === 'credits' && !empty($pending['limit']['without_ai']) ? ['note' => self::WITHOUT_AI] : [];
    }

    /** @param array<string,mixed> $pending @return array{0: string, 1: string}|null */
    private static function limit(SearchState $s, array $pending, string $with, float $aiSpentUsd, SpendPricing $p): ?array
    {
        $crosses = (string) ($pending['crosses'] ?? '');
        if ($crosses === 'balance') { return ['Balance:', 'could not be read just now']; }
        if (is_string($pending['decision_id'] ?? null)) { return ['Limit:', "what was approved for this search doesn't cover " . $with]; }
        $l = $s->limits;
        // Each limit's unit as its figures are shown: whole credits; minutes rounded up ("under a minute" is none).
        $credits = static fn(float $c): int => (int) round($c);
        $minutes = static fn(float $sec): int => $sec < 60 ? 0 : (int) ceil($sec / 60);
        return match ($crosses) {
            'ai_cost' => self::ai($aiSpentUsd, (float) ($pending['est_ai_usd'] ?? $pending['llm_usd'] ?? 0.0), (float) ($l['ask_ai_usd'] ?? 0.0), $with, $p),
            'time' => self::sums('Time:', $s->activeSeconds, (float) ($pending['est_seconds'] ?? 0), (float) ($l['ask_seconds'] ?? 0), $with,
                $minutes, static fn(float $sec): string => self::minutes($sec), static fn(int $n): string => number_format($n) . ' min',
                number_format($minutes((float) ($l['ask_seconds'] ?? 0))) . '-minute limit', ' so far'),
            'credits' => is_array($pending['limit'] ?? null) ? self::kept($pending['limit'], (float) ($l['ask_credits'] ?? 0), $with)
                : self::sums('Credits:', $s->credits, (float) ($pending['est_credits'] ?? 0), (float) ($l['ask_credits'] ?? 0), $with,
                    $credits, static fn(float $c): string => number_format($credits($c)), static fn(int $n): string => number_format($n),
                    number_format($credits((float) ($l['ask_credits'] ?? 0))) . '-credit limit'),
            default => null,
        };
    }

    /**
     * "570 spent, about 1,210 with run 2, 210 past this search's 1,000-credit limit": what the limit counts so far, with the
     * run, and where that stands against the limit, in the units the figures are shown in (relation()).
     *
     * @param \Closure(float): int $units an amount as the whole units it is shown in (credits, minutes)
     * @param \Closure(float): string $say an amount as it is shown
     * @param \Closure(int): string $sayUnits a number of those units
     * @param string $limitWords the limit itself ("1,000-credit limit")
     * @return array{0: string, 1: string}
     */
    private static function sums(string $label, float $spent, float $more, float $limit, string $with, \Closure $units, \Closure $say, \Closure $sayUnits, string $limitWords, string $so = ' spent'): array
    {
        return [$label, $say($spent) . $so . ', about ' . $say($spent + $more) . ' with ' . $with . ', '
            . self::relation($units($spent + $more), $units($limit), $sayUnits) . "this search's " . $limitWords];
    }

    /**
     * The credit line from the sums the run gate compared and kept ($kept: pending.limit, whole credits as shown), against the
     * limit $limit as it is now: it may have been raised while the search waits (SearchLoop::adoptLimits). What of the spent
     * is held until Ujeebu confirms it (held) is said apart, so the spent said is the header's: "2,025 spent and 31 not
     * charged yet, about 2,911 with run 3, 11 past ...". The limits leave the session's planning out (LimitCredits): when it
     * had some (planning), the spent is said besides it, the header's total less it: "855 spent besides planning, ...".
     *
     * @param array<string, mixed> $kept
     * @return array{0: string, 1: string}
     */
    private static function kept(array $kept, float $limit, string $with): array
    {
        $say = static fn(int $n): string => number_format($n);
        [$spent, $after, $cap] = [(int) ($kept['spent'] ?? 0), (int) ($kept['with'] ?? 0), (int) round($limit)];
        $held = min($spent, max(0, (int) ($kept['held'] ?? 0)));
        $besides = (int) ($kept['planning'] ?? 0) > 0 ? ' besides planning' : '';
        return ['Credits:', $say($spent - $held) . ' spent' . $besides . ($held > 0 ? ' and ' . $say($held) . ' not charged yet' : '') . ', about ' . $say($after) . ' with ' . $with . ', '
            . self::relation($after, $cap, $say) . "this search's " . $say($cap) . '-credit limit'];
    }

    /**
     * Where the sum stands against the limit, both as shown ($after and $limit in the whole units they are said in, so the
     * difference is the one the two figures imply): "210 past ", "at ", "310 under ". A search waits for the OK when its
     * run crosses a limit, but its limits can be raised while it waits (SearchLoop::adoptLimits), so the run may now be
     * within them.
     *
     * @param \Closure(int): string $sayUnits
     */
    private static function relation(int $after, int $limit, \Closure $sayUnits): string
    {
        return match (true) {
            $after > $limit => $sayUnits($after - $limit) . ' past ',
            $after === $limit => 'at ',
            default => $sayUnits($limit - $after) . ' under ',
        };
    }

    /** The AI limit: self-hosted in dollars (to the cent, as shown), hosted in credits at the account's price (no figure without one). @return array{0: string, 1: string} */
    private static function ai(float $spent, float $more, float $limit, string $with, SpendPricing $p): array
    {
        if (!$p->hosted) {
            $cents = static fn(float $usd): int => (int) round(round($usd, 6) * 100);
            return ['AI:', Dollars::amount($spent) . ' spent, about ' . Dollars::amount($spent + $more) . ' with ' . $with . ', '
                . self::relation($cents($spent + $more), $cents($limit), static fn(int $n): string => Dollars::amount($n / 100)) . "this search's " . Dollars::amount($limit) . ' AI limit'];
        }
        [$now, $after, $cap] = [$p->aiCredits(round($spent, 6)), $p->aiCredits(round($spent + $more, 6)), $p->aiCredits(round($limit, 6))];
        if ($now === null || $after === null || $cap === null) {
            // No price to say it in credits: where it stands, in no figure.
            return ['AI:', ($spent + $more > $limit ? 'past' : 'within') . " this search's AI limit"];
        }
        return ['AI:', CostDisplay::credits($now) . ' spent, about ' . number_format($after) . ' with ' . $with . ', '
            . self::relation($after, $cap, static fn(int $n): string => number_format($n)) . "this search's " . number_format($cap) . '-credit AI limit'];
    }

    /** "under a minute", "22 min". */
    private static function minutes(float $sec): string
    {
        return $sec < 60 ? 'under a minute' : number_format((int) ceil($sec / 60)) . ' min';
    }
}
