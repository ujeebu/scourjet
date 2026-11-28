<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Log\PassRecorder;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Campaign\CrawlTool;

/**
 * A crawl job as one more action of engine v2's action model (spec 6.4, "when crawling pays"; the parked v2_crawl). The
 * crawl tool (Campaign\CrawlTool, docs/crawl-tool.md: on with crawl_tool) still finds the candidates (a productive host's
 * listing whose walk ended with pages unread, a host's sitemap) and checks the free quote against the pass's remaining
 * credits and the host's own reads; here the action model has the last word and the order:
 * - its cost estimate: the quote's credits a page; its value: the host's measured rows a page, each worth what its rows
 *   fill so far; a walk starts only when that many useful rows a credit is no worse than the best action the pass may run
 *   otherwise (ActionModel::bestScore), and once started that estimate is the crawl family's prior (ActionModel::expect);
 * - its order: the job and the pages it hands on are a family of their own (Family: crawl:<host>, crawl:sitemap:<host>),
 *   ranked with every other action by their useful rows a credit (only the job's own polls keep their cadence);
 * - its stop rules: the zero-yield rule leaves the family after action.zero_streak pages in a row that kept nothing (a
 *   judged sample may too), and its job is then cancelled (CrawlTool::stopHost); the pass's caps, its deadline and its end
 *   stop it as before;
 * - candidates are weighed after each batch and its fill round, as v1 weighs them after each round, and after a step of the
 *   plan's own tools on a host (the crawl tool's own trigger);
 * - the planning log gets a crawl line for each decision (start, skip and why, stop), with the estimate it was made on.
 * No call where the network is refused (forPass: \App\Lib\Net\NoNetwork, the suite and the offline gate).
 */
final class CrawlAction
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'v2_crawl';

    /** @var array<string, true> crawl families whose job was stopped */
    private array $stopped = [];
    /** How many of the crawl tool's decisions are in the planning log already. */
    private int $logged = 0;
    /** @var array<string, array<string, float>> "tool|host" => the estimate a walk was weighed on */
    private array $estimates = [];

    public function __construct(private readonly CrawlTool $tool, private readonly ?PassRecorder $log = null) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * The pass's crawl action: null with the switch off, with no crawl tool (crawl_tool off, no Ujeebu key), or where the
     * network is refused ($network false; null: \App\Lib\Net\NoNetwork::active() says).
     */
    public static function forPass(?CrawlTool $tool, ?PassRecorder $log = null, ?bool $network = null): ?self
    {
        if (!self::on() || $tool === null) { return null; }
        if (!($network ?? !\App\Lib\Net\NoNetwork::active())) { return null; }
        return new self($tool, $log);
    }

    /** Before the loop: the model orders the crawl's pages, and weighs each walk the quote fits against the other actions. */
    public function start(LoopParts $p, ActionModel $m): void
    {
        $p->stepper->crawlOrderedByModel(true);
        $this->tool->useStartGate(fn(string $tool, string $host, float $creditsPerPage, float $rowsPerPage): ?string
            => $this->weigh($p, $m, $tool, $host, $creditsPerPage, $rowsPerPage));
    }

    /**
     * After a batch and its fill round: the crawls the data makes candidates of now (any host, and the hosts whose detail
     * pages the fill read), started and joined to the frontier. @return int the actions added
     */
    public function afterBatch(LoopParts $p, ActionModel $m): int
    {
        if ($p->scheduler->isHalted() || $p->scheduler->stopNow()) { return 0; }
        $added = 0;
        foreach ([...$this->tool->afterRound($p->frontier, $p->tally, $p->scheduler, $p->events), ...$this->tool->afterFill($p->frontier, $p->tally, $p->scheduler, $p->events)] as $root) {
            if ($p->frontier->add($root)) { $added++; }
        }
        if ($added > 0) { $p->stepper->save(); }
        $this->record($p);
        return $added;
    }

    /** After each step: a crawl family the model left has its job stopped; the crawl tool's new decisions are logged. */
    public function afterStep(LoopParts $p, ActionModel $m): void
    {
        foreach ($m->families() as $key => $s) {
            if ($s->type !== Family::CRAWL || !$s->left() || isset($this->stopped[$key])) { continue; }
            $this->stopped[$key] = true;
            $tool = str_starts_with($key, CrawlTool::SITEMAP . ':') ? CrawlTool::SITEMAP : CrawlTool::TOOL;
            $this->tool->stopHost($tool, substr($key, strlen($tool) + 1), $s->leftBecause === 'zero_streak' ? 'its pages stopped paying' : 'it was left (' . (string) $s->leftBecause . ')', $p->events);
        }
        $this->record($p);
    }

    /**
     * A walk the quote fits, weighed against the other actions: null (it starts, and its estimate is its family's prior), or
     * why it does not.
     */
    private function weigh(LoopParts $p, ActionModel $m, string $tool, string $host, float $creditsPerPage, float $rowsPerPage): ?string
    {
        $fill = $m->fillOf('page:' . Family::bare($host)) ?? (float) Thresholds::get('action.default_fill');
        $rate = $creditsPerPage > 0.0 ? $rowsPerPage * $fill / $creditsPerPage : 0.0;
        $best = $m->bestScore($p->frontier, $p->stepper->eligible(...), static fn(string $key): bool => Family::typeOfKey($key) === Family::CRAWL);
        $this->estimates[$tool . '|' . Family::bare($host)] = ['credits_per_page' => round($creditsPerPage, 4), 'rows_per_page' => round($rowsPerPage, 4),
            'expected_per_credit' => round($rate, 6), 'best_other_per_credit' => $best !== null ? round($best, 6) : null];
        if ($best !== null && $rate < $best) {
            return sprintf('a crawled page is expected to give %.3f useful rows a credit (%.1f rows a page for %s credits), less than the %.3f of the best other action',
                $rate, $rowsPerPage, rtrim(rtrim(number_format($creditsPerPage, 2, '.', ''), '0'), '.'), $best);
        }
        $m->expect($tool . ':' . Family::bare($host), $rate);
        return null;
    }

    /** The crawl tool's decisions not logged yet, each a crawl line with the estimate it was weighed on. */
    private function record(LoopParts $p): void
    {
        if ($this->log === null) { return; }
        $decisions = (array) ($this->tool->trace()['decisions'] ?? []);
        foreach (array_slice($decisions, $this->logged) as $d) {
            $host = Family::bare((string) ($d['host'] ?? ''));
            $tool = (string) ($d['tool'] ?? '');
            try {
                $this->log->crawl(['tool' => $tool, 'host' => $host, 'family' => $host !== '' ? $tool . ':' . $host : null, 'decided' => (string) ($d['action'] ?? ''),
                    'why' => (string) ($d['why'] ?? ''), 'max_pages' => $d['max_pages'] ?? null, 'max_credits' => $d['max_credits'] ?? null]
                    + ($this->estimates[$tool . '|' . $host] ?? []));
            } catch (\Throwable $e) {
                $this->log->log()->failed($e);
            }
        }
        $this->logged = count($decisions);
    }
}
