<?php
namespace App\Test\Eval;

/**
 * Scores a matcher's merges against labelled pairs (bin/match-eval.php). Merges are folded into
 * clusters (a merge chain a<-b<-c makes one entity of all three); every pair of records from two
 * different sources in one cluster is a proposed match. A labelled pair is a true positive when
 * it is labelled a match and proposed, a false positive (a wrong merge) when labelled a
 * non-match and proposed, a false negative when labelled a match and not proposed.
 */
final class MatchScore
{
    /**
     * @param list<array{0: string, 1: string}> $merges [kept, merged] record ids
     * @return list<list<string>> the clusters of two or more records, members sorted, clusters sorted
     */
    public static function clusters(array $merges): array
    {
        $parent = [];
        $find = static function (string $x) use (&$parent, &$find): string {
            $parent[$x] ??= $x;
            if ($parent[$x] !== $x) { $parent[$x] = $find($parent[$x]); }
            return $parent[$x];
        };
        foreach ($merges as [$a, $b]) {
            $ra = $find((string) $a);
            $rb = $find((string) $b);
            if ($ra !== $rb) { $parent[max($ra, $rb)] = min($ra, $rb); }
        }
        $groups = [];
        foreach (array_keys($parent) as $x) { $groups[$find((string) $x)][] = (string) $x; }
        $out = [];
        foreach ($groups as $members) {
            if (count($members) < 2) { continue; }
            sort($members);
            $out[] = $members;
        }
        usort($out, static fn(array $a, array $b): int => strcmp(implode(',', $a), implode(',', $b)));
        return $out;
    }

    /**
     * The pairs the clusters propose: cross-source pairs keyed "left|right" (left from source
     * $left), and the number of same-source pairs (a source merged with itself).
     *
     * @param list<list<string>> $clusters
     * @param callable(string): string $sourceOf a record id's source
     * @return array{cross: array<string, true>, same_source: int}
     */
    public static function proposedPairs(array $clusters, callable $sourceOf, string $left): array
    {
        $cross = [];
        $same = 0;
        foreach ($clusters as $members) {
            $n = count($members);
            for ($i = 0; $i < $n; $i++) {
                for ($j = $i + 1; $j < $n; $j++) {
                    [$a, $b] = [$members[$i], $members[$j]];
                    $sa = $sourceOf($a);
                    $sb = $sourceOf($b);
                    if ($sa === $sb) { $same++; continue; }
                    $cross[$sa === $left ? "$a|$b" : "$b|$a"] = true;
                }
            }
        }
        return ['cross' => $cross, 'same_source' => $same];
    }

    /**
     * @param array<string, true> $proposed cross-source pairs "left|right"
     * @param list<array{0: string, 1: string, 2: int}> $labelled [left id, right id, 1 match / 0 not]
     * @return array{pairs: int, positives: int, tp: int, fp: int, fn: int,
     *     precision: float|null, recall: float|null, f1: float|null,
     *     false_positives: list<string>, false_negatives: list<string>}
     *     precision is null when nothing labelled was proposed, recall when nothing is a match
     */
    public static function score(array $proposed, array $labelled): array
    {
        $tp = $fp = $fn = $pos = 0;
        $fps = $fns = [];
        $seen = [];
        foreach ($labelled as [$l, $r, $label]) {
            $key = "$l|$r";
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $hit = isset($proposed[$key]);
            if ((int) $label === 1) {
                $pos++;
                if ($hit) { $tp++; } else { $fn++; $fns[] = $key; }
            } elseif ($hit) {
                $fp++;
                $fps[] = $key;
            }
        }
        $p = $tp + $fp > 0 ? (float) ($tp / ($tp + $fp)) : null;
        $r = $pos > 0 ? (float) ($tp / $pos) : null;
        $f1 = $p !== null && $r !== null && $p + $r > 0 ? 2 * $p * $r / ($p + $r) : ($p !== null && $r !== null ? 0.0 : null);
        return ['pairs' => count($seen), 'positives' => $pos, 'tp' => $tp, 'fp' => $fp, 'fn' => $fn,
            'precision' => $p, 'recall' => $r, 'f1' => $f1, 'false_positives' => $fps, 'false_negatives' => $fns];
    }
}
