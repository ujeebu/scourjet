<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Clock;
use App\Lib\Engine\Log\PassRecorder;
use App\Lib\Engine\Log\PlanningEvents;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Frontier\Cursor;

/**
 * The v2 pass loop (spec 6.3): choose → act → (v1's extraction, checks and detail reads) → learn, in batches of
 * action.batch_steps steps. After each batch: v1's gap-fill round, the stop rules, and a reconsideration when one is
 * wired. Rounds keep v1's meaning (a round ends once every open action was visited in it): the pass's round cap and its
 * iteration records count them. It replaces v1's rounds (4 new searches a round, the plateau tolerance, the evaluator's
 * new queries); everything a step does is v1's (LoopParts). With the planning log on (PassRecorder), each choice of the
 * model, each step's outcome and the credits read outside the steps are recorded; recording changes nothing it does.
 */
final class ActionLoop
{
    /** @var list<array<string, mixed>> */
    private array $iterations = [];
    private ?Stop $stop = null;
    /** @var ?array<string, mixed> the last step's action line, as measured (the planning log on) */
    private ?array $stepLine = null;
    /** @var list<\App\Lib\Harvester\Domain\DatasetRow> the rows the last step saved (for its source's judged sample) */
    private array $stepRows = [];
    /** Credits one AI dollar weighs in a step's cost (aiWeight(), read once a pass). */
    private ?float $aiWeight = null;

    /**
     * @param list<string> $hidden the columns the person hid: no row is worth more for filling them (RowValue)
     * @param ?PassRecorder $log the pass's planning log (null: off)
     * @param ?SourceSamples $samples each source's first rows checked before more is spent on it (the parked source_samples; null: off)
     * @param ?\Closure(LoopParts): ?CrawlAction $crawl the pass's crawl action, when a crawl job is one more action of the model (the
     *        parked v2_crawl; CrawlAction::forPass: none without a crawl tool or the network); null: off
     */
    public function __construct(
        private readonly ActionModel $model,
        private readonly StopRules $rules = new StopRules(),
        private readonly ?Reconsideration $reconsider = null,
        private readonly array $hidden = [],
        private readonly ?PassRecorder $log = null,
        private readonly ?SourceSamples $samples = null,
        private readonly ?\Closure $crawl = null,
        /** What the install knows of reading each host's page types, noted after each step (the parked read_failure_feedback; null: off). */
        private readonly ?\App\Lib\Engine\Access\ReadFeedback $reads = null,
        /** Weak rows wait to count, and their family goes last, until nothing else may run (the parked weak_rows_wait; null: off). */
        private readonly ?WeakRows $weak = null,
        /** A first answer's cited pages, read as actions of their own and counted (the parked scout_answer; null: off, or none). */
        private readonly ?\App\Lib\Engine\Scout\ScoutReads $scout = null,
        /** The pass's account rate (read once a pass): a step's AI weighed at it (aiWeight()); null or unread: the stand-in weight. */
        private readonly ?\App\Lib\Harvester\Money\AccountRate $rate = null,
    ) {
        if ($this->log !== null) { $this->model->recordDecisions($this->log->maxCandidates()); }
        $this->model->useReads($this->reads);
    }

    /**
     * Whether a row whose value for a requested range is unknown waits to count toward the row target until a read settles
     * it (RowNormalizer::waitForUnknownRanges): with judged samples, a step reads only its sample's detail pages before the
     * sample is judged, so its other rows are settled later.
     */
    public function unknownRangesWait(): bool
    {
        return $this->samples !== null;
    }

    /** Run the pass's discovery; the stop reason, as the app reads it. */
    public function run(LoopParts $p): string
    {
        try {
            $reason = $this->loop($p);
        } catch (\Throwable $e) {
            $this->log?->loopEnded(null);
            throw $e;
        } finally {
            // What the pass learned of reading its hosts' pages is kept for the next searches, whatever ended it.
            $this->reads?->save();
        }
        // What the first answer's pages gave this pass, counted and said in the Log.
        $this->scout?->finish($p);
        $this->log?->loopEnded($reason, $this->stop?->rule);
        return $reason;
    }

    private function loop(LoopParts $p): string
    {
        $batch = max(1, (int) Thresholds::get('action.batch_steps'));
        $eligible = $p->stepper->eligible(...);
        $view = new LoopPassView($p, $this->model, $eligible);
        $round = 0;
        $visited = null;   // ids visited in the round under way (null: none under way)
        $recorded = true;
        // A crawl job as one more action (v2_crawl): weighed by the model, ordered by it, stopped by its rules (none: no crawl tool, no network).
        $crawl = $this->crawl !== null ? ($this->crawl)($p) : null;
        $crawl?->start($p, $this->model);
        // A first answer's cited pages join the frontier as reads of their own, ranked with the other actions (scout_answer).
        $this->scout?->start($p);
        // The rows' empty required columns filled from their own pages after each batch (column_fill): of the columns shown.
        $p->columns?->begin($this->hidden);
        // A host the person stopped in an earlier round or run is crawled no more from the start.
        $this->stopCrawlsOfLeftHosts($p);
        if ($this->weak !== null) {
            // Weak rows past their share of the target wait to count (WeakRows), the rows the pass still has to find.
            $this->weak->start((int) ($p->scheduler->rowsLeft() ?? 0));
            $p->tally->deferWhen($this->weak->defers(...));
        }
        while (true) {
            if ($visited === null) {
                if (($this->stop = $this->rules->before($view)) !== null) { break; }
                $round = $p->scheduler->beginRound();
                $p->tally->beginRound();
                $p->frontier->beginRound();
                // What the person accepted since the last round (or run) applies from this round on (reconsider_cards).
                $this->reconsider?->beforeRound($p, $this->model, $round);
                $this->stopCrawlsOfLeftHosts($p);
                $visited = [];
                $recorded = false;
            } elseif (($this->stop = $this->rules->within($view)) !== null) {
                break;
            }
            $this->model->beginBatch();
            $this->log?->batch($round);
            $pages = 0;
            if ($visited === []) {
                // A host's rows not read on their detail pages yet come first in a round, as in v1; never on a host the person or
                // a judged sample stopped.
                $before = $this->log !== null ? $p->meter->total() : 0.0;
                foreach ($p->details->backlogHosts() as $h) {
                    if ($p->scheduler->stopNow()) { break; }
                    if ($this->model->stoppedHost($h)) { continue; }
                    $pages += $p->stepper->backlog($h)->pages;
                }
                $this->log?->spent('backlog', $p->meter->total() - $before);
            }
            $rows = 0;
            $joined = 0;
            $steps = 0;
            $nothing = false;
            while ($steps < $batch && !$p->scheduler->stopNow()) {
                $next = $this->model->next($p->frontier, $eligible);
                if ($next === null) {
                    // Nothing else to run while search links wait: they are waited for (until due, within the caps) and join the
                    // frontier (free), so the batch goes on with them. A link answer is tried at most twice, so this ends.
                    if ($p->stepper->hasUnresolved()) {
                        $before = $this->log !== null ? $p->meter->total() : 0.0;
                        $found = $p->stepper->resolveLinks($p->scheduler->stopNow(...), true)->joined;
                        $this->log?->spent('links', $p->meter->total() - $before);
                        $p->stepper->save();
                        if ($found > 0 || ($p->stepper->hasUnresolved() && !$p->scheduler->stopNow())) { continue; }
                    }
                    // Nothing else may run: the weak families' rows count now, and they run as any family again.
                    if ($this->releaseWeak($p) > 0) { continue; }
                    $nothing = true;
                    break;
                }
                [$cursor, $n] = $next;
                $visited[$cursor->id()] = true;
                if ($this->log !== null && ($d = $this->model->lastDecision()) !== null) { $this->log->decision($d); }
                $left = $this->log !== null ? $this->leftFamilies() : [];
                $readBefore = \App\Lib\Engine\Access\ReadFeedback::before($cursor);
                $this->weak?->step(Family::of($cursor)->key);
                $o = $this->step($p, $cursor, $n);
                $this->weak?->step(null);
                $this->reads?->after($cursor, $readBefore);
                if ($this->weak !== null) {
                    // What the step's rows fill, as it saved them; a family whose rows now wait goes after the others.
                    $this->weak->observe(Family::of($cursor)->key, $this->weakRows);
                    foreach ($this->weak->drainHeld() as $f) {
                        $this->model->hold($f);
                        $p->events->notice('Rows of ' . ($this->model->families()[$f]->label ?? $f) . ' wait to count toward the target: they fill few of the columns asked about; the other sources are read first');
                    }
                }
                $this->model->observe($cursor, $p->frontier, $o, $p->stepper->unresolvedIds());
                if ($this->log !== null && $this->stepLine !== null) {
                    // The step's line, with the family the zero-yield rule left after it (null: none).
                    $this->log->action($this->stepLine + ['left_family' => array_key_first(array_diff_key($this->leftFamilies(), $left))]);
                    $this->stepLine = null;
                }
                foreach ($this->model->drainNotices() as $line) { $p->events->notice($line); }
                foreach ($this->reads?->drainNotices() ?? [] as $line) { $p->events->notice($line); }
                if ($this->samples !== null) {
                    // The step's source: its first rows checked once there are enough, before more is spent on it.
                    $this->samples->afterStep($cursor, $this->stepRows, $this->model);
                    foreach ($this->samples->drainNotices() as $line) { $p->events->notice($line); }
                }
                if ($crawl !== null) {
                    // A crawl family the model left has its job stopped (no billing runs on), what it cost read apart.
                    $before = $this->log !== null ? $p->meter->total() : 0.0;
                    $crawl->afterStep($p, $this->model);
                    $this->log?->spent('crawl', $p->meter->total() - $before);
                }
                $this->stopCrawlsOfLeftHosts($p);
                $pages += $o->pages;
                $rows += $o->rows;
                $joined += $o->joined;
                $steps++;
            }
            // After the batch: one fill attempt for the stored rows with empty fields, within the caps and the fill's share.
            if (!$p->scheduler->isHalted()) {
                $before = $this->log !== null ? $p->meter->total() : 0.0;
                $p->fill->round(null, $p->scheduler->fillReads($pages), $p->details->drops());
                $this->log?->spent('fill', $p->meter->total() - $before);
                if ($p->columns !== null) {
                    // The rows' empty required columns, each read while its useful values a credit hold against the best other
                    // action, within its share and as many pages as the batch read (column_fill).
                    $before = $this->log !== null ? $p->meter->total() : 0.0;
                    $p->columns->round($this->model, $p->frontier, $eligible, $pages);
                    $this->log?->spent('fill', $p->meter->total() - $before);   // a fill's credits, read apart from the steps'
                }
            }
            if ($crawl !== null) {
                // The crawls the batch and its fill made candidates of, weighed and started now (their quotes and starts are free).
                $before = $this->log !== null ? $p->meter->total() : 0.0;
                $crawl->afterBatch($p, $this->model);
                $this->log?->spent('crawl', $p->meter->total() - $before);
            }
            if ($nothing || array_diff($this->model->runnable($p->frontier, $eligible), array_keys($visited)) === []) {
                // Every open action was visited: the round is over, recorded as v1 records one.
                $this->iterations[] = ($p->afterBatch)($round);
                $recorded = true;
                $visited = null;
            }
            if (($this->stop = $this->rules->after($view, $rows, $joined)) !== null) { break; }
            if ($p->scheduler->stopNow()) { continue; }   // a cap or the deadline: named by the next check, with no AI asked
            if ($nothing || $steps === 0) {
                // Nothing may run: the deciding model may add actions; else the pass ends.
                $added = $this->reconsider?->between($p, $this->model, Reconsideration::NOTHING_LEFT) ?? 0;
                $this->stopCrawlsOfLeftHosts($p);
                if ($added === 0 && $this->model->runnable($p->frontier, $eligible) === [] && !$p->stepper->hasUnresolved()) {
                    $this->stop = $this->rules->nothingLeft();
                    break;
                }
                continue;
            }
            $this->reconsider?->between($p, $this->model, Reconsideration::BATCH);
            $this->stopCrawlsOfLeftHosts($p);
        }
        if (!$recorded) { $this->iterations[] = ($p->afterBatch)($round); }
        if ($this->stop->words !== null) { $p->events->notice($this->stop->words); }
        return $this->stop->reason;
    }

    /** @var list<\App\Lib\Harvester\Domain\DatasetRow> the rows the last step saved (what its family's rows fill: WeakRows) */
    private array $weakRows = [];

    /**
     * Nothing else may run: every weak family is released, its waiting rows count toward the target now and its actions run
     * as any family's again (said in the Log). The number of families released.
     */
    private function releaseWeak(LoopParts $p): int
    {
        if ($this->weak === null || $this->weak->holding() === []) { return 0; }
        $released = $this->weak->releaseAll();
        foreach ($released as $f) {
            $n = $p->tally->releaseDeferred($f);
            $this->model->release($f);
            $p->events->notice('Rows of ' . ($this->model->families()[$f]->label ?? $f) . ' count now (' . $n . ' waited): no other source is left to read');
        }
        return count($released);
    }

    /** @var array<string, true> host families whose crawls were stopped (stopCrawlsOfLeftHosts) */
    private array $crawlsStopped = [];

    /**
     * A host whose pages or own search the model left (the person, a judged sample, a reconsideration or the zero-yield rule)
     * is crawled no more this pass: its crawl jobs of either tool are stopped, one still running cancelled (no billing runs
     * on), and none is started for it (CrawlTool::stopHost). Its jobs of earlier passes are never polled again (ActionModel).
     */
    private function stopCrawlsOfLeftHosts(LoopParts $p): void
    {
        $tool = $p->stepper->crawl();
        if ($tool === null) { return; }
        foreach ($this->model->families() as $key => $s) {
            if (!$s->left() || isset($this->crawlsStopped[$key]) || !in_array($s->type, [Family::PAGE, Family::SITE], true)) { continue; }
            $this->crawlsStopped[$key] = true;
            $host = substr($key, strpos($key, ':') + 1);
            if ($host === '') { continue; }
            $why = match ($s->leftBecause) {
                'person' => 'you stopped ' . $s->label,
                'sample' => 'its judged sample failed',
                'zero_streak' => 'its pages stopped paying',
                default => 'it was left',
            };
            foreach ([\App\Lib\Harvester\Campaign\CrawlTool::TOOL, \App\Lib\Harvester\Campaign\CrawlTool::SITEMAP] as $t) { $tool->stopHost($t, $host, $why, $p->events); }
        }
    }

    /**
     * What one AI dollar weighs in a step's cost, in credits, so a step's AI and its page credits are one unit: at the pass's
     * account rate when it has one (hosted: what the customer's plan makes a dollar of AI, CreditRate::perUsd), else the fixed
     * stand-in action.ai_credits_per_usd (self-hosted, or a hosted rate that could not be read). Read once a pass.
     */
    private function aiWeight(): float
    {
        if ($this->aiWeight === null) {
            $perUsd = $this->rate?->get()?->perUsd() ?? 0.0;
            $this->aiWeight = $perUsd > 0.0 ? $perUsd : (float) Thresholds::get('action.ai_credits_per_usd');
        }
        return $this->aiWeight;
    }

    /** One action through v1's stepper, measured around it. */
    private function step(LoopParts $p, Cursor $c, int $pages): StepOutcome
    {
        $credits = $p->meter->total();
        $usd = ($p->aiUsd)();
        $rows = $c->roundNew + $c->roundMerged;
        $first = !$c->started();
        $state = [$c->state, $c->pagesRead, $c->page, $c->next];
        // A row stored past the row target (keep_accepted_rows) is worth nothing to its source: held, cut unless it ranks among the results.
        $value = StepValue::start($p->rows, $this->hidden, $p->fails, $p->tally->waitsPastTarget(...));
        [$new, $merged, $at] = [$c->newEntities, $c->merged, $this->log !== null ? Clock::micro() : 0.0];
        // A source whose judged sample is still to come reads little before it (source_samples): a page and its sample's detail pages.
        $detail = null;
        if (($cap = $this->samples?->beforeJudged($c)) !== null) { [$pages, $detail] = [min($pages, $cap[0]), $cap[1]]; }
        $r = $p->stepper->step($c, $pages, $detail);
        $cost = ($p->meter->total() - $credits) + (($p->aiUsd)() - $usd) * $this->aiWeight();
        $moved = $r->pages > 0 || $r->joined > 0 || $cost > 0.0 || $state !== [$c->state, $c->pagesRead, $c->page, $c->next];
        $kept = max(0, $c->roundNew + $c->roundMerged - $rows);
        $o = new StepOutcome($cost, $kept, $r->pages, $r->joined, $first, $moved, $value->after($kept));
        $this->stepRows = $this->samples !== null && $kept > 0 ? $value->savedRows() : [];
        $this->weakRows = $this->weak !== null && $kept > 0 ? $value->savedRows() : [];
        if ($this->log !== null) {
            // What the step did, for the planning log: raw yield kept apart (each new entity once, merges, detail fills).
            $end = Clock::micro();
            $newRows = max(0, $c->newEntities - $new);
            $mergedRows = max(0, $c->merged - $merged);
            $this->stepLine = ActionModel::described($c, Family::of($c)) + [
                'first' => $first, 'started_at' => PlanningEvents::iso($at), 'ended_at' => PlanningEvents::iso($end),
                'latency_ms' => (int) round(1000 * max(0.0, $end - $at)),
                'credits' => round($p->meter->total() - $credits, 4), 'ai_usd' => round(($p->aiUsd)() - $usd, 6), 'cost' => round($cost, 4),
                'pages' => $r->pages, 'results' => $r->joined, 'new_unique_rows' => $newRows, 'merged_rows' => $mergedRows,
                'filled_rows' => max(0, $kept - $newRows - $mergedRows), 'rows' => $kept, 'value' => round($o->value, 4),
                'status' => $c->state, 'error_type' => self::errorType($c), 'error' => $c->lastError, 'moved' => $moved,
            ];
        }
        return $o;
    }

    /** @return array<string, true> the families left so far */
    private function leftFamilies(): array
    {
        $out = [];
        foreach ($this->model->families() as $key => $s) {
            if ($s->left()) { $out[$key] = true; }
        }
        return $out;
    }

    /** A step's failure as a word: its HTTP status, or the state it closed its action in (null: none). */
    private static function errorType(Cursor $c): ?string
    {
        if ($c->lastError === null || $c->lastError === '') { return null; }
        if (preg_match('/\b(?:HTTP|status)\D{0,3}([1-5]\d\d)\b/i', $c->lastError, $m) === 1) { return 'http_' . $m[1]; }
        return $c->state !== Cursor::OPEN ? $c->state : 'error';
    }

    /** @return list<array<string, mixed>> the rounds' records, as v1's */
    public function iterations(): array
    {
        return $this->iterations;
    }

    /** @return array<string, mixed> what the loop did: its stop rule and the families' numbers */
    public function trace(): array
    {
        return ['engine' => 'v2', 'stop_rule' => $this->stop?->rule] + $this->model->trace()
            + ($this->reconsider !== null ? ['reconsider' => $this->reconsider->trace()] : [])
            + ($this->samples !== null ? ['samples' => $this->samples->trace()] : [])
            + ($this->scout !== null ? ['scout' => $this->scout->trace()] : []);
    }
}
