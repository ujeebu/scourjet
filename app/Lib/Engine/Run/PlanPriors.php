<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Plan\SourcePlan;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Discovery\SeedUrlsStrategy;
use App\Lib\Harvester\Frontier\Cursor;

/**
 * What the action model knows before the run's own numbers (spec 6.4, the plan proposes and the action model decides):
 * - each planned action's rank, and whether the person named it (pinned: it runs first). The person's sources are what
 *   their request's own words named (the plan's check) and what they added to the plan in Setup (v2.person,
 *   Engine\Plan\PersonEdits); the setup's own seed list (sources.seed_urls) is the model's, never pinned;
 * - each family's prior yield, as pseudo-evidence in useful rows (each kept row by the share of the wanted columns it
 *   fills, RowValue): the memory's numbers for this kind of row when it has them (past runs feed in; a figure the memory
 *   holds at a lower weight, such as a host's figures learned on v1's passes, is worth that share of the evidence), else
 *   the default for its kind of action (thresholds.json `prior`, in kept rows, each counted action.default_fill).
 */
final class PlanPriors
{
    /** @var array<string, array{rank: int, pinned: bool}> planned action by its key */
    private array $planned = [];
    /** @var array<string, array{rows: float, cost: float, value?: float, weight?: float}> family key => remembered rows, value and cost */
    private array $remembered = [];
    /** The playbook parts the plan combines (the parked playbook_parts; null: none). */
    private ?\App\Lib\Engine\Plan\Playbook\Playbook $book = null;

    /**
     * @param list<array<string, mixed>> $actions the plan's ranked actions (its `v2.actions`), best first
     * @param array<string, array{rows: float, cost: float, value?: float, weight?: float}> $remembered the memory's numbers by
     *        family key (SourceMemory::familyPriors)
     * @param list<string> $person the person's own searches and pages (run first, pinned)
     */
    public function __construct(array $actions = [], array $remembered = [], array $person = [])
    {
        foreach (array_values($person) as $v) {
            $key = preg_match('#^https?://#i', $v) || str_contains($v, '/') && !str_contains($v, ' ') ? 'url:' . SeedUrlsStrategy::key($v) : 'q:search:' . self::norm($v);
            $this->planned[$key] ??= ['rank' => -1, 'pinned' => true];
        }
        foreach (array_values($actions) as $rank => $a) {
            $key = self::actionKey($a);
            if ($key === null) { continue; }
            if (isset($this->planned[$key])) {
                $this->planned[$key]['pinned'] = $this->planned[$key]['pinned'] || !empty($a['pinned']);
                continue;
            }
            $this->planned[$key] = ['rank' => $rank, 'pinned' => !empty($a['pinned'])];
        }
        $this->remembered = $remembered;
    }

    /** The plan's own priors from its body (a v1 plan has no v2 block: its order alone ranks its actions). */
    public static function fromPlanBody(array $body, array $remembered = []): self
    {
        $actions = is_array($body['v2']['actions'] ?? null) ? $body['v2']['actions'] : [];
        $person = array_map('strval', (array) ($body['v2']['person'] ?? []));
        $p = new self(array_values(array_filter($actions, 'is_array')), $remembered, array_values(array_filter($person, 'strlen')));
        // A first answer's cited pages (the parked scout_answer: Engine\Scout\ScoutReads) take the plan's ranks in turn with its
        // actions, the page the most rows cite first: its i-th page ranks with the plan's i-th action, so the cold start reads
        // them among the plan's own sources, never only once every search's pages had their turn. A page the plan ranks itself
        // keeps the plan's rank.
        if (is_array($body['v2']['scout']['pages'] ?? null) && \App\Lib\Engine\Scout\Scout::on()) {
            foreach (array_values($body['v2']['scout']['pages']) as $rank => $page) {
                if (is_array($page) && is_string($page['url'] ?? null) && trim($page['url']) !== '') {
                    $p->planned['url:' . SeedUrlsStrategy::key($page['url'])] ??= ['rank' => $rank, 'pinned' => false];
                }
            }
        }
        // The playbook patterns the plan was made with weigh its families (the parked playbook_parts).
        if (is_array($body['v2']['patterns'] ?? null) && $body['v2']['patterns'] !== [] && \App\Lib\Engine\Plan\Playbook\Playbooks::on()) {
            $p->book = \App\Lib\Engine\Plan\Playbook\Playbooks::installed()->compose(array_values(array_map('strval', $body['v2']['patterns'])));
        }
        return $p;
    }

    /** The playbook parts the plan combines weigh a family by its tool (1: none, or no part weighs it). */
    public function factor(string $familyKey): float
    {
        $tool = self::toolOfFamily($familyKey);
        return $this->book !== null && $tool !== null ? $this->book->factor($tool) : 1.0;
    }

    /** True when the plan's playbook parts give a family's tool the verification role (it confirms rows, it does not find them). */
    public function verifies(string $familyKey): bool
    {
        $tool = self::toolOfFamily($familyKey);
        return $this->book !== null && $tool !== null && $this->book->role($tool) === 'verification';
    }

    /** The plan tool a family's actions are (null: a page, a lead, a crawl: no plan tool weighs them). */
    private static function toolOfFamily(string $key): ?string
    {
        if (str_starts_with($key, 'site:')) { return 'site_search'; }
        if (str_starts_with($key, Family::DATA_API . ':')) { return SourcePlan::DATA_API; }
        if (!str_starts_with($key, 'search:')) { return null; }
        $type = explode(':', $key)[1] ?? 'search';
        return $type === 'search' ? 'web_search' : $type . '_search';
    }

    /** The planned rank of a root action (null: not planned in the v2 block). */
    public function rank(Cursor $c): ?int
    {
        return $this->planned[self::cursorKey($c)]['rank'] ?? null;
    }

    public function pinned(Cursor $c): bool
    {
        return $this->planned[self::cursorKey($c)]['pinned'] ?? false;
    }

    /** The prior of a family as pseudo-evidence: useful rows and the cost (credits) they are worth. @return array{value: float, cost: float} */
    public function prior(string $familyKey, string $familyType): array
    {
        $weight = (float) Thresholds::get('action.prior_weight_credits');
        $mem = $this->remembered[$familyKey] ?? null;
        if ($mem !== null && $mem['cost'] > 0.0) {
            // The memory's rate, worth at most the prior's weight of evidence (a long history is no reason to ignore this run),
            // and a figure held at a lower weight that share of it.
            $rate = (float) ($mem['value'] ?? RowValue::unread((float) $mem['rows'])) / $mem['cost'];
            $w = $weight * min(1.0, max(0.0, (float) ($mem['weight'] ?? 1.0)));
            return ['value' => $rate * $w, 'cost' => $w];
        }
        $rate = RowValue::unread((float) Thresholds::get('prior.' . self::priorKey($familyType)));
        return ['value' => $rate * $weight, 'cost' => $weight];
    }

    /** @return array<string, array{rows: float, cost: float, value?: float, weight?: float}> */
    public function remembered(): array
    {
        return $this->remembered;
    }

    private static function priorKey(string $type): string
    {
        return match ($type) {
            Family::ROWS_SEARCH => 'rows_search',
            Family::SITE => 'site_search',
            Family::PAGE, Family::CRAWL, Family::SCOUT => 'page',
            Family::LEAD => 'lead',
            Family::DATA_API => 'data_api',
            default => 'web_search',
        };
    }

    /**
     * A plan action's key: what the cursor it becomes is keyed by (its address; the site whose own search it is; or its
     * search type and words: a maps search and a web search with the same words are two actions).
     */
    public static function actionKey(array $a): ?string
    {
        $tool = (string) ($a['tool'] ?? '');
        // A data API action (data_apis) is its API and its filters (the pass's action of them: cursorKey).
        if ($tool === SourcePlan::DATA_API) {
            return is_string($a['api'] ?? null) && $a['api'] !== '' ? \App\Lib\Engine\DataApi\DataApiTool::actionKey($a['api'], (array) ($a['filters'] ?? [])) : null;
        }
        // A planned crawl (planner_crawl) is the crawl job the pass starts for it on its site (cursorKey).
        if ($tool === SourcePlan::CRAWL_SITE) {
            $host = Family::bare(is_string($a['site'] ?? null) && trim($a['site']) !== '' ? $a['site'] : Cursor::hostOf((string) ($a['url'] ?? '')));
            return $host !== '' ? 'crawl:' . $host : null;
        }
        if (is_string($a['url'] ?? null) && trim($a['url']) !== '') {
            return 'url:' . SeedUrlsStrategy::key($a['url']);
        }
        if (is_string($a['site'] ?? null) && trim($a['site']) !== '' && str_starts_with($tool, 'site_search:')) {
            return 'site:' . Family::bare($a['site']);
        }
        if (is_string($a['query'] ?? null) && trim($a['query']) !== '') {
            return 'q:' . (SourcePlan::SEARCH_TOOLS[$tool] ?? 'search') . ':' . self::norm($a['query']);
        }
        return null;
    }

    public static function cursorKey(Cursor $c): string
    {
        // A data API action (data_apis): the plan's action of its API and filters.
        if (\App\Lib\Engine\DataApi\DataApiTool::isApi($c)) {
            return \App\Lib\Engine\DataApi\DataApiTool::actionKey((string) $c->params[\App\Lib\Engine\DataApi\DataApiTool::PARAM], (array) ($c->params['filters'] ?? []));
        }
        // The crawl job a planned crawl started (Campaign\CrawlTool::startPlanned): the plan's crawl of its site.
        if (\App\Lib\Harvester\Campaign\CrawlTool::isPlanned($c)) {
            return 'crawl:' . Family::bare(Cursor::hostOf((string) ($c->params['crawl_request']['urls'][0] ?? '')));
        }
        if ($c->kind === Cursor::SITE_SEARCH) {
            return 'site:' . Family::bare($c->host);
        }
        if (!$c->isQuery()) {
            return 'url:' . SeedUrlsStrategy::key($c->value);
        }
        return 'q:' . Family::searchType($c) . ':' . self::norm($c->value);
    }

    private static function norm(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }
}
