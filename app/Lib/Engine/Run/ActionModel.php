<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;

/**
 * The action model (spec 6.4, source-selection 6.5): which action runs next, chosen in code, never by the AI.
 *
 * An action is an open cursor of the search's frontier (a search, a site's own search, a listing, a lead's page). The
 * next one is, in order:
 * 1. an action the person named, not run yet (pinned);
 * 2. a lead's own page, every other step (leads confirm rows: they never wait for the pass end);
 * 3. cold start: the first action of each kind of tool not tried yet (a web search, a rows search, a site's own search,
 *    a listing page...), then of each family not tried yet, in the plan's order;
 * 4. the first pages of a search family's results until it has read enough to be judged (action.explore_pages);
 * 5. then the action with the best expected useful rows per credit: its family's prior (the memory, else a default per
 *    kind of action) plus what the family did in this run; a page with no history of its own takes its search's rate. A
 *    kept row is worth the share of the request's wanted columns it fills (RowValue), so a source of bare names ranks
 *    below one whose rows fill the request at the same cost; rows stay what the zero-yield rule counts.
 * Ties go to the plan's rank, then to an action not started yet, then to the order the actions were found.
 *
 * A family is left (R6) after action.zero_streak settled actions in a row that kept no row: a search settles once its
 * links resolved and every page it found was read; a page that is no search's settles at once. A family holding an action the person named is never left by
 * code, and leads' pages never are.
 */
final class ActionModel
{
    /** @var array<string, FamilyStats> */
    private array $families = [];
    /** @var array<string, true> kinds of tool tried (Family::$tool) */
    private array $triedTools = [];
    /** @var array<string, true> families holding a pinned action */
    private array $pinnedFamilies = [];
    /** @var array<string, float> family key => the share of its judged sample that was right (weigh(); none: 1) */
    private array $weights = [];
    /** @var array<string, array{value: float, cost: float}> family key => its expected prior from a cost estimate (expect()) */
    private array $expected = [];
    /** @var array<string, int> root search id => rows its pages kept so far */
    private array $rootRows = [];
    /** @var array<string, true> root searches settled */
    private array $settledRoots = [];
    /** @var array<string, true> cursors that moved nothing this batch (not picked again in it) */
    private array $stalled = [];
    /** @var list<string> what the model has to say (a family left), drained by the loop */
    private array $notices = [];
    private bool $lastWasLead = false;
    private int $steps = 0;
    /** The most candidates a recorded decision lists (0: decisions are not recorded; the planning log is off). */
    private int $recordCandidates = 0;
    /** @var ?array{decided_by: string, total: int, pages: int, candidates: list<array<string, mixed>>} the last decision, as recorded */
    private ?array $lastDecision = null;
    private bool $recordFailed = false;
    /** What the install knows of reading each host's page types (the parked read_failure_feedback; null: off). */
    private ?\App\Lib\Engine\Access\ReadFeedback $reads = null;

    private readonly int $pagesPerStep;
    private readonly int $explorePages;
    private readonly int $zeroStreak;

    public function __construct(private readonly PlanPriors $priors)
    {
        $this->pagesPerStep = max(1, (int) Thresholds::get('action.pages_per_step'));
        $this->explorePages = max(1, (int) Thresholds::get('action.explore_pages'));
        $this->zeroStreak = max(1, (int) Thresholds::get('action.zero_streak'));
    }

    /**
     * The read facts weigh the actions that read a host's page (the parked read_failure_feedback): an avoided page type's are
     * not run, a doubtful one's rank lower (their expected rows a credit times reads.doubt_factor, and no cold-start turn),
     * a retry runs as any. Null: none.
     */
    public function useReads(?\App\Lib\Engine\Access\ReadFeedback $reads): void
    {
        $this->reads = $reads;
    }

    /** @var array<string, true> families whose rows wait to count: their actions go after every other (WeakRows, the parked weak_rows_wait) */
    private array $held = [];

    /** A weak family's actions go after every other one's until it is released (WeakRows): next() leaves them while others may run. */
    public function hold(string $familyKey): void
    {
        $this->held[$familyKey] = true;
    }

    public function release(string $familyKey): void
    {
        unset($this->held[$familyKey]);
    }

    /** The local reranker's prior on the result pages not read yet (the parked model_rank; null: off). */
    private ?PageRanker $ranker = null;

    /** A search's result pages not read yet are weighed by the local reranker's score against the request (PageRanker). Null: none. */
    public function useRanker(?PageRanker $ranker): void
    {
        $this->ranker = $ranker;
    }

    /** The read facts' verdict on a cursor's page (ok without them). */
    private function readVerdict(Cursor $c): string
    {
        return $this->reads?->verdict($c) ?? \App\Lib\Engine\Access\ReadFacts::OK;
    }

    public function beginBatch(): void
    {
        $this->stalled = [];
    }

    /**
     * Each choice next() makes is kept for the planning log (lastDecision): every runnable candidate, at most $max of them in
     * the order the model ranked them, with what it knew of each then. 0: none is kept. Recording changes no choice.
     */
    public function recordDecisions(int $max): void
    {
        $this->recordCandidates = max(0, $max);
    }

    /**
     * The last choice of next() (null: none recorded, or nothing could run): how it was decided (the tier of the action
     * chosen, or a lead's turn), how many candidates there were, the pages the chosen one may read, and the candidates
     * best first, the chosen one first, each with its features and scores at decision time. The choice is deterministic:
     * the chosen one's probability is 1, every other's 0, and none is an exploration.
     *
     * @return ?array{decided_by: string, total: int, pages: int, candidates: list<array<string, mixed>>}
     */
    public function lastDecision(): ?array
    {
        return $this->lastDecision;
    }

    /**
     * The next action and the pages it may read, or null when none may run.
     *
     * @param callable(Cursor): bool $eligible v1's own rules on what may run now (paused hosts, the lead reserve, the candidate bound)
     * @return ?array{0: Cursor, 1: int}
     */
    public function next(Frontier $frontier, callable $eligible): ?array
    {
        $this->lastDecision = null;
        $all = $frontier->all();
        // The result pages found since the last choice are scored against the request, in one call (model_rank).
        $this->ranker?->scoreNew($all);
        $order = [];
        foreach ($all as $i => $c) { $order[$c->id()] = $i; }
        $candidates = [];
        $leads = [];
        $waiting = [];   // host => its listings that may run now (a host's pages are spread over them, as in v1)
        foreach ($all as $i => $c) {
            if (!$c->isOpen() || isset($this->stalled[$c->id()]) || !$eligible($c)) { continue; }
            if (!$c->isQuery() && $c->host !== '' && !$c->isLeadFollowUp()) { $waiting[$c->host] = ($waiting[$c->host] ?? 0) + 1; }
            $fam = Family::of($c);
            $root = $this->rootOf($c, $frontier);
            $rootFam = Family::of($root);
            if ($this->pinned($root)) { $this->pinnedFamilies[$fam->key] = true; }
            if ($this->stats($fam)->left() || $this->crawlLeft($c)) { continue; }
            // A weak family whose rows wait to count goes after the others (the loop releases it once nothing else may run).
            if (isset($this->held[$fam->key])) { continue; }
            // The pages a left search family found, not read yet, are left with it.
            if ($root !== $c && !$c->started() && $this->stats($rootFam)->left()) { continue; }
            $read = $this->readVerdict($c);
            if ($read === \App\Lib\Engine\Access\ReadFacts::AVOID) { continue; }
            if ($c->isLeadFollowUp() && !$c->started()) {
                $leads[] = [$c->isQuery() ? 1 : 0, $i, $c];
                continue;
            }
            $rank = $this->priors->rank($root) ?? 1000 + ($order[$root->id()] ?? $i);
            $tier = $this->tier($c, $root, $fam, $rootFam);
            $score = -$this->score($c, $fam, $rootFam);
            if ($read === \App\Lib\Engine\Access\ReadFacts::DOUBT) {
                // A page type that failed once: behind the sources that read, by its expected rate only.
                $tier = 4;
                $score *= \App\Lib\Engine\Access\ReadFeedback::doubtFactor();
            }
            // The cold start follows the plan's order (its rank, then the expected rate); once tried, the expected rate leads
            // and the rank breaks ties. Then an action not started before the next page of one that was (every source touched
            // before any is read deep, as in v1), then the order found.
            $candidates[] = [$tier, $tier < 4 ? $rank : $score, $tier < 4 ? $score : $rank, $c->started() ? 1 : 0, $i, $c, $root];
        }
        if ($candidates === [] && $leads === []) { return null; }
        if ($leads !== [] && ($candidates === [] || !$this->lastWasLead)) {
            usort($leads, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $this->lastWasLead = true;
            if ($this->recordCandidates > 0) {
                usort($candidates, static fn(array $a, array $b): int => array_slice($a, 0, 5) <=> array_slice($b, 0, 5));
                $this->record('lead', $leads, $candidates, 1);
            }
            return [$leads[0][2], 1];
        }
        $this->lastWasLead = false;
        usort($candidates, static fn(array $a, array $b): int => array_slice($a, 0, 5) <=> array_slice($b, 0, 5));
        $c = $candidates[0][5];
        // Every listing of a host is touched before any is read deep: a host's step pages are spread over its listings. A first
        // answer's cited page is read one page a step: the page its rows cite first, its next pages ranked as any action.
        $pages = $c->isQuery() || $c->host === '' || \App\Lib\Engine\Scout\ScoutReads::isScout($c) ? 1 : max(1, intdiv($this->pagesPerStep, max(1, $waiting[$c->host] ?? 1)));
        if ($this->recordCandidates > 0) {
            usort($leads, static fn(array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);
            $this->record(self::TIERS[$candidates[0][0]] ?? 'score', $leads, $candidates, $pages);
        }
        return [$c, $pages];
    }

    /** The tiers of next()'s order, by number, as a recorded decision names them. */
    private const TIERS = [0 => 'pinned', 1 => 'untried_tool', 2 => 'untried_family', 3 => 'explore_pages', 4 => 'score'];

    /**
     * Keeps the choice next() made (lastDecision): the chosen group first (the leads on a lead's turn, else the ranked
     * actions), each group in its order, at most recordCandidates in all. It reads the model's numbers, never makes a
     * family's: recording changes nothing the model does.
     *
     * @param list<array<int, mixed>> $leads next()'s leads, sorted
     * @param list<array<int, mixed>> $ranked next()'s other candidates, sorted
     */
    private function record(string $decidedBy, array $leads, array $ranked, int $pages): void
    {
        $out = [];
        $groups = $decidedBy === 'lead' ? [[$leads, true], [$ranked, false]] : [[$ranked, false], [$leads, true]];
        try {
            foreach ($groups as [$group, $isLead]) {
                foreach ($group as $x) {
                    if (count($out) >= $this->recordCandidates) { break 2; }
                    $out[] = $isLead ? $this->leadCandidate($x[2], $x[1]) : $this->candidate($x[5], $x[6], (int) $x[0], (int) $x[4]);
                }
            }
        } catch (\Throwable $e) {
            // The choice stands: recording never fails it; said once for the pass.
            if (!$this->recordFailed) { error_log('SJ planning log: a decision was not recorded (' . $e::class . ')'); }
            $this->recordFailed = true;
            return;
        }
        if ($out !== []) {
            $out[0]['selected'] = true;
            $out[0]['selection_probability'] = 1.0;
        }
        $this->lastDecision = ['decided_by' => $decidedBy, 'total' => count($leads) + count($ranked), 'pages' => $pages, 'candidates' => $out];
    }

    /** @return array<string, mixed> a ranked candidate as the model saw it */
    private function candidate(Cursor $c, Cursor $root, int $tier, int $order): array
    {
        $fam = Family::of($c);
        $rootFam = Family::of($root);
        $s = $this->families[$fam->key] ?? null;
        $p = $this->expected[$fam->key] ?? $this->priors->prior($fam->key, $fam->type);
        return self::described($c, $fam) + [
            'rank' => $this->priors->rank($root),
            'tier' => self::TIERS[$tier] ?? 'score',
            'order' => $order,
            'started' => $c->started(),
            'pages_read' => $c->pagesRead,
            'prior_score' => round($p['value'] / max(1e-9, $p['cost']), 6),
            'score' => round($this->score($c, $fam, $rootFam), 6),
        ] + ($this->ranker?->score($c) !== null ? ['rank_score' => round((float) $this->ranker->score($c), 4)] : []) + [
            'evidence' => ['rows' => $s?->rows ?? 0, 'value' => round($s?->value ?? 0.0, 4), 'cost' => round($s?->cost ?? 0.0, 4),
                'pages' => $s?->pages ?? 0, 'steps' => $s?->steps ?? 0, 'settled' => $s?->settled ?? 0, 'dry_streak' => $s?->dryStreak ?? 0],
            'selected' => false,
            'selection_probability' => 0.0,
            'exploration' => false,
        ];
    }

    /** @return array<string, mixed> a lead's page, as next() weighs it (by its turn, never by a score) */
    private function leadCandidate(Cursor $c, int $order): array
    {
        return self::described($c, Family::of($c)) + ['rank' => null, 'tier' => 'lead', 'order' => $order, 'started' => $c->started(),
            'pages_read' => $c->pagesRead, 'prior_score' => null, 'score' => null, 'evidence' => null,
            'selected' => false, 'selection_probability' => 0.0, 'exploration' => false];
    }

    /** @return array<string, mixed> what an action is: its id, its tool and family, its host and language, its words or address */
    public static function described(Cursor $c, Family $fam): array
    {
        $lang = is_string($c->params['lang'] ?? null) ? strtolower(trim($c->params['lang'])) : '';
        return ['action_id' => $c->id(), 'parent_id' => $c->parent, 'kind' => $c->kind, 'origin' => $c->origin, 'tool' => $fam->tool,
            'family' => $fam->key, 'family_type' => $fam->type, 'host' => Family::bare($c->host !== '' ? $c->host : ($c->isQuery() ? '' : Cursor::hostOf($c->value))),
            'language' => $lang] + ($c->isQuery() || $c->kind === Cursor::SITE_SEARCH ? ['query' => $c->value] : ['url' => $c->value]);
    }

    /**
     * The actions that may run now and that the model would pick (open, eligible, not stalled in this batch, their family
     * not left): a round is over once each was visited.
     *
     * @param callable(Cursor): bool $eligible
     * @return list<string> their ids
     */
    public function runnable(Frontier $frontier, callable $eligible): array
    {
        $out = [];
        foreach ($frontier->all() as $c) {
            if (!$c->isOpen() || isset($this->stalled[$c->id()]) || !$eligible($c)) { continue; }
            $root = $this->rootOf($c, $frontier);
            if ($this->stats(Family::of($c))->left() || $this->crawlLeft($c) || ($root !== $c && !$c->started() && $this->stats(Family::of($root))->left())) { continue; }
            if ($this->readVerdict($c) === \App\Lib\Engine\Access\ReadFacts::AVOID) { continue; }
            $out[] = $c->id();
        }
        return $out;
    }

    /**
     * What a step did, learned: its family's and its search's numbers, and the zero-yield rule.
     *
     * @param array<string, true> $pending the searches whose links still wait to resolve (none of them settles yet)
     */
    public function observe(Cursor $c, Frontier $frontier, StepOutcome $o, array $pending = []): void
    {
        $this->steps++;
        $fam = Family::of($c);
        $s = $this->stats($fam);
        $s->steps++;
        $s->cost += $o->cost;
        $s->rows += $o->rows;
        $s->value += $o->value;
        $s->pages += $o->pages;
        if ($o->first) {
            $s->started++;
            $this->triedTools[$fam->tool] = true;
        }
        if (!$o->moved) { $this->stalled[$c->id()] = true; }

        $root = $this->rootOf($c, $frontier);
        if ($root !== $c && Family::of($root)->key !== $fam->key) {
            // A page's rows and cost are its search's too: a search family is judged on what its results gave (a page of the
            // same family as its root, a seed's next listing on its host, is counted once).
            $rs = $this->stats(Family::of($root));
            $rs->cost += $o->cost;
            $rs->rows += $o->rows;
            $rs->value += $o->value;
            $rs->pages += $o->pages;
        }
        if ($root->isQuery() && !$root->isLeadFollowUp()) {
            $this->rootRows[$root->id()] = ($this->rootRows[$root->id()] ?? 0) + $o->rows;
            $this->settleRoot($root, $frontier, $pending);
        } elseif (!$c->isQuery() && $o->moved && $o->joined === 0 && !($s->type === Family::CRAWL && \App\Lib\Harvester\Campaign\CrawlTool::isRoot($c))) {
            // A page that is no search's (a seed, a site's own search) settles at once; a search's pages settle with their
            // search (one that handed on pages to read gave something: it is not dry). A crawl job's own step (a poll that
            // hands on the pages it read) is no page: only its pages settle.
            $s->settle($o->rows);
            $this->maybeLeave($s);
        }
    }

    /**
     * A search settles once it ran, its links resolved and every page it found was read: it kept rows, or it was dry.
     *
     * @param array<string, true> $pending
     */
    private function settleRoot(Cursor $root, Frontier $frontier, array $pending): void
    {
        $id = $root->id();
        if (isset($this->settledRoots[$id]) || !$root->started() || isset($pending[$id])) { return; }
        foreach ($frontier->all() as $x) {
            if ($x->parent === $id && $x->isOpen() && !$x->started()) { return; }
        }
        $this->settledRoots[$id] = true;
        $s = $this->stats(Family::of($root));
        $s->settle($this->rootRows[$id] ?? 0);
        $this->maybeLeave($s);
    }

    private function maybeLeave(FamilyStats $s): void
    {
        if ($s->left() || $s->type === Family::LEAD || isset($this->pinnedFamilies[$s->key]) || $s->dryStreak < $this->zeroStreak) { return; }
        $what = in_array($s->type, [Family::PAGE, Family::CRAWL, Family::SCOUT], true) ? 'pages read' : 'searches';
        $s->leftBecause = 'zero_streak';
        $this->notices[] = 'Stopped reading ' . $s->label . ': its last ' . $s->dryStreak . ' ' . $what . ' kept no row';
    }

    /**
     * A crawl's job, or a page it handed on, whose host's pages are left (the person or a judged sample stopped them, or they
     * stopped paying): a stopped source is crawled no more, and its job, of this pass or an earlier one, is never polled again.
     */
    private function crawlLeft(Cursor $c): bool
    {
        $host = Family::crawlHost($c);
        return $host !== '' && ($this->families['page:' . $host] ?? null)?->left() === true;
    }

    /**
     * True when the person or a judged sample stopped one of $host's families (its pages, its own search, its crawl): nothing
     * more is read on it, its rows' own pages included (a round's backlog of detail pages). A host whose pages only stopped
     * paying (the zero-yield rule) still has the rows it gave completed.
     */
    public function stoppedHost(string $host): bool
    {
        $h = Family::bare($host);
        if ($h === '') { return false; }
        foreach (['page:', 'site:', \App\Lib\Harvester\Campaign\CrawlTool::TOOL . ':', \App\Lib\Harvester\Campaign\CrawlTool::SITEMAP . ':'] as $prefix) {
            if (in_array($this->families[$prefix . $h]?->leftBecause ?? null, ['person', 'sample'], true)) { return true; }
        }
        return false;
    }

    /** True when the family holds an action the person named (code never leaves it). */
    public function named(string $familyKey): bool
    {
        return isset($this->pinnedFamilies[$familyKey]);
    }

    /** Leave a family on another's word (a reconsideration the code applied), with the reason said; never a named one. */
    public function leave(string $familyKey, string $why): bool
    {
        $s = $this->families[$familyKey] ?? null;
        if ($s === null || $s->left() || isset($this->pinnedFamilies[$familyKey])) { return false; }
        $s->leftBecause = 'reconsidered';
        $this->notices[] = 'Stopped reading ' . $s->label . ': ' . $why;
        return true;
    }

    /**
     * Leave a family on the person's word (a suggestion they accepted: Suggestions), one they named included, and before the
     * run touched it (a family of an earlier run): its numbers start empty. False when it was left already.
     */
    public function leaveForPerson(string $familyKey, string $label): bool
    {
        if ($familyKey === '') { return false; }
        $s = $this->families[$familyKey] ??= new FamilyStats($familyKey, Family::typeOfKey($familyKey), $label !== '' ? $label : $familyKey);
        if ($s->left()) { return false; }
        $s->leftBecause = 'person';
        return true;
    }

    /**
     * Leave a family whose judged sample showed rows of another kind (SourceSamples), never one the person named, with the
     * reason said. False when it was not left (named, or left already).
     */
    public function leaveForSample(string $familyKey, string $why): bool
    {
        $s = $this->families[$familyKey] ?? null;
        if ($s === null || $s->left() || isset($this->pinnedFamilies[$familyKey])) { return false; }
        $s->leftBecause = 'sample';
        $this->notices[] = 'Stopped reading ' . $s->label . ': ' . $why;
        return true;
    }

    /**
     * Weigh a family's useful rows by $share (0 to 1): the share of its judged sample that was right (SourceSamples). Its
     * actions are then ranked by what that share of their rows is worth; the zero-yield rule still counts every row.
     */
    public function weigh(string $familyKey, float $share): void
    {
        $this->weights[$familyKey] = max(0.0, min(1.0, $share));
    }

    /** @return list<string> */
    public function drainNotices(): array
    {
        $n = [...$this->notices, ...($this->ranker?->drainNotices() ?? [])];
        $this->notices = [];
        return $n;
    }

    /** @return array<string, FamilyStats> */
    public function families(): array
    {
        return $this->families;
    }

    public function steps(): int
    {
        return $this->steps;
    }

    /**
     * True once every action that may run was started at least once (v1's breadth first): the actions of a left family
     * are none of them.
     *
     * @param callable(Cursor): bool $eligible
     */
    public function breadthDone(Frontier $frontier, callable $eligible): bool
    {
        $ids = array_flip($this->runnable($frontier, $eligible));
        foreach ($frontier->all() as $c) {
            if (isset($ids[$c->id()]) && !$c->started()) { return false; }
        }
        return true;
    }

    /** @return array{steps: int, families: list<array<string, mixed>>} */
    public function trace(): array
    {
        $out = array_map(static fn(FamilyStats $s): array => $s->toArray(), array_values($this->families));
        usort($out, static fn(array $a, array $b): int => [$b['rows'], $a['family']] <=> [$a['rows'], $b['family']]);
        return ['steps' => $this->steps, 'families' => $out];
    }

    /**
     * 0 pinned, 1 the first action of an untried kind of tool, 2 the first action of an untried family, 3 a search
     * family's first pages, 4 the rest by score.
     */
    private function tier(Cursor $c, Cursor $root, Family $fam, Family $rootFam): int
    {
        if ($c->started()) { return 4; }
        if ($this->pinned($root)) { return 0; }
        // A family the plan's playbook gives the verification role has no cold-start turn: it runs after the discovery sources.
        if ($this->priors->verifies($fam->key) || $this->priors->verifies($rootFam->key)) { return 4; }
        if (!isset($this->triedTools[$fam->tool])) { return 1; }
        if ($this->stats($fam)->started === 0) { return 2; }
        if ($root !== $c && $root->isQuery() && $this->stats($rootFam)->pages < $this->explorePages) { return 3; }
        return 4;
    }

    /** Expected useful rows per credit of an action: its family's prior plus the run's evidence. */
    private function score(Cursor $c, Family $fam, Family $rootFam): float
    {
        $s = $this->stats($fam);
        if ($fam->type === Family::PAGE && $s->cost <= 0.0 && $rootFam->key !== $fam->key) {
            // A host not read yet: its search's rate stands for it, weighed by the local reranker's score of the result
            // against the request (model_rank; 1 without it).
            $p = $this->priors->prior($fam->key, $fam->type);
            $r = $this->stats($rootFam);
            $prior = $this->priors->remembered()[$fam->key] ?? null;
            $weight = $this->ranker?->factor($c) ?? 1.0;
            if ($prior === null && $r->cost > 0.0) {
                return $weight * ($p['value'] + $r->value) / ($p['cost'] + $r->cost);
            }
            return $weight * $p['value'] / max(1e-9, $p['cost']);
        }
        $p = $this->expected[$fam->key] ?? $this->priors->prior($fam->key, $fam->type);
        // The plan's playbook parts weigh the family by its tool (1 without them).
        return ($this->weights[$fam->key] ?? 1.0) * $this->priors->factor($fam->key) * ($p['value'] + $s->value) / max(1e-9, $p['cost'] + $s->cost);
    }

    /**
     * What a family is expected to give before it has its own numbers, from its cost estimate (a crawl job's quote and its
     * host's measured rows a page: CrawlAction): $rate useful rows a credit, worth the prior's weight of evidence, in place of
     * the default for its kind of action.
     */
    public function expect(string $familyKey, float $rate): void
    {
        $weight = (float) Thresholds::get('action.prior_weight_credits');
        $this->expected[$familyKey] = ['value' => max(0.0, $rate) * $weight, 'cost' => $weight];
    }

    /**
     * The best expected useful rows a credit among the actions that may run now, those of $except's families aside (a crawl's
     * own): what a new action's estimate is weighed against (CrawlAction). Null when none may run.
     *
     * @param callable(Cursor): bool $eligible
     * @param callable(string): bool $except a family key that is no alternative
     */
    public function bestScore(Frontier $frontier, callable $eligible, callable $except): ?float
    {
        $best = null;
        foreach ($frontier->all() as $c) {
            if (!$c->isOpen() || $c->isLeadFollowUp() || !$eligible($c)) { continue; }
            $fam = Family::of($c);
            if ($except($fam->key) || $this->stats($fam)->left() || $this->crawlLeft($c)) { continue; }
            $root = $this->rootOf($c, $frontier);
            if ($root !== $c && !$c->started() && $this->stats(Family::of($root))->left()) { continue; }
            if ($this->readVerdict($c) === \App\Lib\Engine\Access\ReadFacts::AVOID) { continue; }
            $s = $this->score($c, $fam, Family::of($root));
            $best = $best === null ? $s : max($best, $s);
        }
        return $best;
    }

    /** What the model knows of a host's pages: their useful rows over their kept rows (null: none kept yet). */
    public function fillOf(string $familyKey): ?float
    {
        $s = $this->families[$familyKey] ?? null;
        return $s !== null && $s->rows > 0 ? $s->value / $s->rows : null;
    }

    private function pinned(Cursor $root): bool
    {
        return $this->priors->pinned($root);
    }

    private function stats(Family $f): FamilyStats
    {
        return $this->families[$f->key] ??= FamilyStats::for($f);
    }

    /** The action a cursor descends from (itself for a root): a listing's search, a lead's page's finder. */
    private function rootOf(Cursor $c, Frontier $frontier): Cursor
    {
        $seen = [];
        $x = $c;
        while ($x->parent !== null && !isset($seen[$x->id()])) {
            $seen[$x->id()] = true;
            $up = $frontier->get($x->parent);
            if ($up === null) { break; }
            $x = $up;
        }
        return $x;
    }
}
