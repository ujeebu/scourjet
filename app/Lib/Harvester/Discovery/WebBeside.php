<?php
namespace App\Lib\Harvester\Discovery;

use App\Lib\Harvester\Knowledge\{ToolCatalog, ToolOutcomes};

/**
 * Plain web search beside a search's own type (parked: web_beside_own_type, off). A search whose
 * own type is not web search (maps, jobs, news, videos: whatever the drafter made it) runs its
 * plan's plain queries as that type. Before, only a maps search also ran them on the web
 * (SerpQueriesStrategy's maps rule); a jobs or news search ran none on the web (phase 6's
 * reference set: 4 of its 10 known misses). One rule for every own type: of every round's
 * queries_per_round new searches, perRound() are web searches of the plan's plain queries, each
 * just before the query as its own type (a query and its web search), the others run only as the
 * own type. No code path names a search type, a kind of row, a site or a language.
 *
 * Sized by what each gave this kind of row before (Knowledge\ToolOutcomes, right rows per 100
 * credits: kept less found wrong since), with the catalog's knobs (tool_catalog.json `web_beside`):
 * - no learned yield for both (each with at least min_credits spent on the kind): they take turns,
 *   half the round's searches (the mix the remote PHP jobs canary measured: a jobs search 1st and
 *   3rd of the first four, 25 rows in each of its runs);
 * - web search as good or better: half;
 * - worse: its share of the two tools' right rows per credit, never under min_per_round a round;
 * - its learned precision under the policy's min_precision: min_per_round (quality first).
 * Never more than half (the own type keeps its place too), never under min_per_round: web search
 * is never crowded out (phase 5's canaries kept rows from the job boards web search found).
 * Deterministic: the same knowledge and round size give the same twins.
 */
final class WebBeside
{
    /** The SERP API's default search type: plain web search. */
    private const WEB = 'search';

    /** @param array<string, mixed> $scores what each tool's learned yield was, for the trace */
    private function __construct(
        private readonly string $ownType,
        private readonly int $perRound,
        private readonly int $round,
        private readonly string $why,
        private readonly array $scores = [],
    ) {}

    /**
     * The pass's web searches beside its own type, sized from the learned outcomes and the
     * catalog's knobs (web_beside, and the policy's min_precision and min_rows_for_precision).
     *
     * @param array<string, array<string, array<string, mixed>>> $outcomes RulesStore::toolOutcomes()
     * @param array<string, mixed> $sources the pass's sources (serp_search_type: its own type)
     */
    public static function forPass(ToolCatalog $catalog, array $outcomes, array $sources, ?string $kind, int $queriesPerRound): self
    {
        $p = $catalog->policySettings();
        $settings = $catalog->webBesideSettings() + array_filter(['min_precision' => $p['min_precision'] ?? null, 'min_rows_for_precision' => $p['min_rows_for_precision'] ?? null], 'is_numeric');
        $own = self::ownTypeOf($sources);
        // What the search API is sent for it: a type it does not take as one of its own (a shopping search) is a web search.
        $sent = \App\Lib\Harvester\Provider\UjeebuProvider::sentType($own, (array) ($catalog->knowledge()?->serpParams()['search_types'] ?? []));
        return self::size($own, $outcomes, $kind, $queriesPerRound, $settings, $sent);
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $outcomes
     * @param array<string, int|float> $settings min_per_round, min_credits, min_precision, min_rows_for_precision
     * @param ?string $sent the search type the API is sent for the own type (UjeebuProvider::sentType); web search: nothing to add
     */
    public static function size(string $ownType, array $outcomes, ?string $kind, int $queriesPerRound, array $settings = [], ?string $sent = null): self
    {
        $s = $settings + ['min_per_round' => 1, 'min_credits' => 100, 'min_precision' => 0.5, 'min_rows_for_precision' => 10];
        $own = strtolower(trim($ownType)) ?: self::WEB;
        $round = max(1, $queriesPerRound);
        if ($own === self::WEB || ($sent ?? $own) === self::WEB) { return new self($own, 0, $round, 'own'); }
        $half = max(1, intdiv($round, 2));
        $floor = min($half, max(1, (int) $s['min_per_round']));
        $web = ToolOutcomes::stats($outcomes, 'serp:' . self::WEB, $kind, (int) $s['min_rows_for_precision']);
        $mine = ToolOutcomes::stats($outcomes, 'serp:' . $own, $kind, (int) $s['min_rows_for_precision']);
        $scores = ['web' => self::score($web), 'own' => self::score($mine)];
        if ($web['precision'] !== null && $web['precision'] < (float) $s['min_precision']) {
            return new self($own, $floor, $round, 'poor', $scores);
        }
        $known = static fn(array $st): bool => $st['kind_data'] && $st['credits'] >= (float) $s['min_credits'] && $st['correct_per_100_credits'] !== null;
        if (!$known($web) || !$known($mine)) { return new self($own, $half, $round, 'turns', $scores); }
        $vw = (float) $web['correct_per_100_credits'];
        $vo = (float) $mine['correct_per_100_credits'];
        if ($vw >= $vo) { return new self($own, $half, $round, 'better', $scores); }
        $k = (int) round($vw / ($vw + $vo) * $round);
        return new self($own, max($floor, min($half, $k)), $round, 'worse', $scores);
    }

    /** The search's own search type (what a query with no type of its own searches). @param array<string, mixed> $sources */
    public static function ownTypeOf(array $sources): string
    {
        $own = $sources['serp_search_type'] ?? self::WEB;
        return strtolower(trim((string) (is_array($own) ? (reset($own) ?: self::WEB) : ($own ?: self::WEB)))) ?: self::WEB;
    }

    /** True when the search's own type is not web search: its plain queries get web searches beside them. */
    public function active(): bool
    {
        return $this->ownType !== self::WEB && $this->perRound > 0;
    }

    public function ownType(): string { return $this->ownType; }

    /** Web searches of every round's new searches (queries_per_round). */
    public function perRound(): int { return $this->perRound; }

    /**
     * True when the plan's $i-th plain query (0-based, in its order; a batch of follow-up queries
     * counts from 0 again) also runs on the web, just before it runs as the own type: perRound of
     * every round's searches are web searches, the first query's always (each round of
     * queries_per_round searches holds them).
     */
    public function twin(int $i): bool
    {
        if (!$this->active() || $i < 0) { return false; }
        $own = $this->round - $this->perRound;   // the own type's searches of a round
        return $own <= 0 || $i % $own < $this->perRound;
    }

    /**
     * The pass's inputs, plus each web search beside a query that an earlier pass of the search
     * already ran (a root of its frontier, searched): the share is sized again each pass, from
     * what was learned since, and a plan root missing from a pass's inputs is pruned with the
     * listings it found (Frontier::syncRoots). A web search that ran keeps its place and its
     * listings, read or not; one not run yet follows the share as sized now (nothing was paid).
     *
     * @param list<DiscoveryInput> $inputs the pass's inputs (DiscoveryComposer)
     * @return list<DiscoveryInput>
     */
    public function keepRan(array $inputs, \App\Lib\Harvester\Frontier\Frontier $frontier): array
    {
        if (!$this->active()) { return $inputs; }
        $key = static function (string $value, array $params): string { ksort($params); return $value . '|' . json_encode($params); };
        $have = [];
        $own = [];
        foreach ($inputs as $in) {
            if ($in->kind !== 'query') { continue; }
            $have[$key($in->value, $in->params)] = true;
            $type = strtolower((string) ($in->params['search_type'] ?? ''));
            if ($type === '' || $type === $this->ownType) { $own[$in->value] = true; }
        }
        foreach ($frontier->all() as $c) {
            if ($c->parent !== null || $c->origin !== \App\Lib\Harvester\Frontier\Cursor::FROM_PLAN || !$c->isQuery() || !$c->started()
                || ($c->params['search_type'] ?? null) !== self::WEB || !isset($own[$c->value]) || isset($have[$key($c->value, $c->params)])) { continue; }
            $inputs[] = new DiscoveryInput('query', $c->value, $c->params);
            $have[$key($c->value, $c->params)] = true;
        }
        return $inputs;
    }

    /** What the pass is told, in the What happened list. */
    public function notice(): string
    {
        $n = $this->perRound;
        $base = 'Web searches beside the ' . $this->ownType . ' searches: ' . $n . ' of every ' . $this->round . ' searches run a query on the web too';
        return $base . match ($this->why) {
            'turns' => ' (nothing learned yet for this kind of row: they take turns)',
            'better' => ' (web search gave as many right rows per credit for this kind or more: they take turns)',
            'worse' => ' (web search gave fewer right rows per credit for this kind: a smaller share, never none)',
            'poor' => ' (earlier searches of this kind found under half of web search\'s rows right: the least share, never none)',
            default => '',
        };
    }

    /** @return array<string, mixed> the pass's tool trace entry */
    public function trace(): array
    {
        return ['own_type' => $this->ownType, 'per_round' => $this->perRound, 'round' => $this->round, 'why' => $this->why, 'scores' => $this->scores];
    }

    /** @param array<string, mixed> $st ToolOutcomes::stats @return array<string, mixed> */
    private static function score(array $st): array
    {
        return ['calls' => $st['calls'], 'credits' => $st['credits'], 'correct' => $st['correct'], 'precision' => $st['precision'], 'correct_per_100_credits' => $st['correct_per_100_credits']];
    }
}
