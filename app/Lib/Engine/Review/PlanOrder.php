<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The order requests are planned in, so that a run stopped by its cap still planned a fair sample of the set: at each step
 * the request whose traits (language, difficulty, unusual or not, held out or not: ReviewRequest::traits) are furthest
 * behind their share of the whole set, counting what was planned before. Ties go to the set's own order.
 */
final class PlanOrder
{
    /**
     * @param list<ReviewRequest> $all the whole set: its shares are the targets
     * @param list<ReviewRequest> $pending the requests to order
     * @param list<ReviewRequest> $done planned already: they count toward the shares
     * @return list<ReviewRequest>
     */
    public function order(array $all, array $pending, array $done = []): array
    {
        if ($all === [] || $pending === []) { return array_values($pending); }
        $share = [];
        foreach ($all as $r) {
            foreach ($r->traits() as $dim => $v) { $share[$dim][$v] = ($share[$dim][$v] ?? 0) + 1 / count($all); }
        }
        $count = [];
        foreach ($done as $r) {
            foreach ($r->traits() as $dim => $v) { $count[$dim][$v] = ($count[$dim][$v] ?? 0) + 1; }
        }
        $n = count($done);
        $left = array_values($pending);
        $out = [];
        while ($left !== []) {
            $best = 0;
            $bestDeficit = -INF;
            foreach ($left as $i => $r) {
                $deficit = 0.0;
                foreach ($r->traits() as $dim => $v) { $deficit += ($share[$dim][$v] ?? 0) * ($n + 1) - ($count[$dim][$v] ?? 0); }
                if ($deficit > $bestDeficit + 1e-9) { $best = $i; $bestDeficit = $deficit; }
            }
            $r = $left[$best];
            array_splice($left, $best, 1);
            $out[] = $r;
            foreach ($r->traits() as $dim => $v) { $count[$dim][$v] = ($count[$dim][$v] ?? 0) + 1; }
            $n++;
        }
        return $out;
    }
}
