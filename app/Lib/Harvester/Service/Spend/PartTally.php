<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * What SpendSummary's tally of some lines (a run's, or a group outside runs) spent by part (SpendParts: the label of each
 * line's op): its page credits, its pass's AI dollars, and the label of each group of its own (an action, a content check),
 * in the order the tally made the groups. split() prices them as the figure is priced, so the parts add up to it.
 *
 * @internal SpendSummary's
 */
final class PartTally
{
    /** @var array<string, float> label => page credits */
    public array $page = [];

    /** @var array<string, float> label => the pass's AI dollars */
    public array $passAi = [];

    /** @var list<string> the label of each group of its own, in the tally's order */
    public array $groups = [];

    public function addPage(string $label, float $credits): void
    {
        $this->page[$label] = ($this->page[$label] ?? 0.0) + $credits;
    }

    public function addPassAi(string $label, float $usd): void
    {
        $this->passAi[$label] = ($this->passAi[$label] ?? 0.0) + $usd;
    }

    /**
     * The parts of the figure SpendSummary made of the same tally: $page its page credits, $passAi its pass's AI dollars
     * before the bill took any of them back or apart, $passDebits the pass's AI as its debits are (rule 6: the pass's AI,
     * then each debit apart; none for a pass given back), $groups each group's AI dollars, in the tally's order. Hosted, the
     * rounded page credits are shared over the page parts, and the pass's AI credits over its AI parts, by what each spent
     * (largest remainder, so they add up to the figure to the credit); each group's credits are its own. Self-hosted, the
     * page credits so, and the AI in dollars. Null when the figure holds spend no line names: a run with no line (rule 5),
     * a run going on whose events say more than they can name.
     *
     * @param list<float> $passDebits
     * @param list<float> $groups
     * @return ?list<SpendPart> every label the tally has, nothing left out yet
     */
    public function split(SpendPricing $p, float $page, float $passAi, array $passDebits, array $groups): ?array
    {
        if ($page - array_sum($this->page) > 0.5 || $passAi - array_sum($this->passAi) > 1e-6) { return null; }
        $credits = self::apportion((int) round($page), $this->page);
        $usd = $this->passAi;
        $unpriced = [];
        if ($p->hosted) {
            $passCredits = 0;
            $passUnpriced = false;
            foreach ($passDebits as $d) {
                $c = SpendSummary::debitCredits($p, $d);
                if ($c === null) { $passUnpriced = true; } else { $passCredits += $c; }
            }
            foreach (self::apportion($passCredits, $this->passAi) as $label => $c) {
                $credits[$label] = ($credits[$label] ?? 0) + $c;
                if ($passUnpriced && $this->passAi[$label] > 0.0) { $unpriced[$label] = true; }
            }
        }
        foreach ($groups as $i => $g) {
            $label = $this->groups[$i] ?? SpendParts::other();
            $usd[$label] = ($usd[$label] ?? 0.0) + $g;
            if (!$p->hosted) { continue; }
            $c = SpendSummary::debitCredits($p, $g);
            if ($c === null) { $unpriced[$label] = true; } else { $credits[$label] = ($credits[$label] ?? 0) + $c; }
        }
        $parts = [];
        foreach (array_keys($credits + $usd) as $label) {
            $parts[] = new SpendPart((string) $label, $credits[$label] ?? 0, $usd[$label] ?? 0.0, isset($unpriced[$label]));
        }
        return $parts;
    }

    /**
     * $total shared over $weights by what each weighs: each its whole share, then the credits left one each to the largest
     * remainders (ties in the parts' order), so the shares add up to $total exactly.
     *
     * @param array<string, float> $weights
     * @return array<string, int>
     */
    private static function apportion(int $total, array $weights): array
    {
        $out = array_map(static fn(): int => 0, $weights);
        $sum = array_sum(array_map(static fn(float $w): float => max(0.0, $w), $weights));
        if ($total <= 0 || $sum <= 0.0) { return $out; }
        $rest = [];
        $given = 0;
        foreach ($weights as $label => $w) {
            $exact = $total * max(0.0, $w) / $sum;
            $out[$label] = (int) floor($exact);
            $given += $out[$label];
            $rest[$label] = $exact - $out[$label];
        }
        $order = array_keys($rest);
        usort($order, static fn(string|int $a, string|int $b): int => $rest[$b] <=> $rest[$a] ?: SpendParts::rank((string) $a) <=> SpendParts::rank((string) $b));
        for ($i = 0; $given < $total; $i++) { $out[$order[$i % count($order)]]++; $given++; }
        return $out;
    }
}
