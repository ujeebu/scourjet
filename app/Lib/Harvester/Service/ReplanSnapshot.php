<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, Run, SearchState};
use App\Lib\Harvester\Repository\{PlanVersionRepository, RunEventRepository, SteeringProfileRepository};
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * What a search planned again with a change before its first run (PlanWorkflow::replanWith) was, so that a re-plan that fails
 * keeps the plan the person reviewed and says what failed (spec item 4, behind change_cards). Kept on the search's stats:
 *
 *   replan_from    {objective, name, schema, sources, providers, dedupKey, dedupKeyUserSet, budget, search, plan, plans, change,
 *                  card, at}, switch on: the search as the person reviewed it (its search waiting on its card, the plan its card
 *                  showed, every plan version's state) and the change card it came from (PlanChange's id, or null), taken as it
 *                  goes to planning (take()), kept while it plans
 *   replan_failed  {reason, error, change, basis, at}, switch on: the search was given back after its planning failed (restore());
 *                  the plan card says why while it still shows that plan (basis(): its lines and request as given back), the search
 *                  waiting on it for its first run (failed()). The change card it came from is closed with the same words
 *                  (PlanChangeRecords::failedIn, AssistLog::keepAnswer): nothing of it was made
 *   replanning     {change, at}, switch off: only that this planning is a re-plan's, so a failure that stops the search says
 *                  the change could not be planned, not "Nothing was lost" (failed())
 *
 * A planning that works leaves none of them (clear()). $change is the person's own words (the plan card's Edit fills the
 * prompt with them), never a request rewritten from them.
 *
 * What is given back is what planning owns while it plans: the fields it writes (FIELDS, as the synthesis overwrites them when
 * it works), the budget's planner-tuned keys only (PlanWorkflow::SYNTHESIZED_BUDGET_KEYS: the person's limits, edited meanwhile
 * or not, are as they are), the search and the plan versions' states (one made since is Superseded). What it spent stays spent
 * (stats.planning: charged with the first run, as any failed draft's AI is).
 */
final class ReplanSnapshot
{
    public const FROM = 'replan_from';
    public const FAILED = 'replan_failed';
    public const MARK = 'replanning';
    /** What the plan card says after the person's change could not be planned (with its reason before it: said()). */
    public const UNCHANGED = 'The plan you reviewed is unchanged.';
    /** What the stopped strip says instead of "Nothing was lost. Retry tries again." (switch off). */
    public const RETRY = 'Your change could not be planned. Retry plans again with it.';
    /** The search's fields planning writes, given back as they were. */
    private const FIELDS = ['objective', 'name', 'schema', 'sources', 'providers', 'dedupKey', 'dedupKeyUserSet'];

    /**
     * @param ?RunEventRepository $events where the search's command center log is (AssistLog), for the change card's answer; null: none
     * @param ?SteeringProfileRepository $steering the searches' steering (the plan card's Keep lines read it, basis()); null: none
     */
    public function __construct(private readonly DatasetRecords $records, private readonly PlanVersionRepository $plans,
        private readonly ?RunEventRepository $events = null, private readonly ?SteeringProfileRepository $steering = null) {}

    /**
     * $datasetId as it goes to planning again with $change (the person's words), kept in the one write that also makes $patch (the
     * request with the change): with the switch on what it is now, $plan the plan its card shows, $card the change card it came
     * from; off, only the mark. An earlier failure's word goes with the new attempt. Taken under the search lock
     * (PlanWorkflow::replanWith). @param array<string, mixed> $patch
     */
    public function take(string $datasetId, string $change, ?string $plan, array $patch, ?string $card = null): void
    {
        $at = gmdate('c', Clock::now());
        $on = ChangeCards::on();
        $plans = [];
        foreach ($on ? $this->plans->forDataset($datasetId) : [] as $pv) { $plans[$pv->id] = $pv->status->value; }
        $this->records->patch($datasetId, static function (Dataset $d) use ($change, $plan, $patch, $at, $on, $plans, $card): array {
            if (!$on) { return $patch + ['stats' => self::without($d->stats) + [self::MARK => ['change' => $change, 'at' => $at]]]; }
            $was = [];
            foreach (self::FIELDS as $f) { $was[$f] = $d->{$f}; }
            return $patch + ['stats' => self::without($d->stats) + [self::FROM => $was + ['budget' => $d->budget, 'search' => $d->search, 'plan' => $plan,
                'plans' => $plans, 'change' => $change, 'card' => $card, 'at' => $at]]];
        });
    }

    /**
     * With the switch on and a re-plan's snapshot on $datasetId: the search given back as the person reviewed it, and why its planning
     * failed kept ($stopReason, $error, as the stopped search would have said them), with the basis of the card it gives back; the
     * change card it came from closed with the same words. False when there is nothing to give back (no re-plan, or the switch off):
     * the caller stops the search as before. Taken under the search lock (PlanWorkflow).
     */
    public function restore(string $datasetId, string $stopReason, string $error): bool
    {
        if (!ChangeCards::on()) { return false; }
        $from = $this->records->get($datasetId)->stats[self::FROM] ?? null;
        if (!is_array($from) || !is_array($from['search'] ?? null) || $from['search'] === []) { return false; }
        $this->plansBack($datasetId, (array) ($from['plans'] ?? []));
        $card = (string) ($from['card'] ?? '');
        $failed = ['reason' => $stopReason, 'error' => $error, 'change' => (string) ($from['change'] ?? ''), 'at' => gmdate('c', Clock::now())];
        $plan = is_string($from['plan'] ?? null) ? $this->plans->find($from['plan']) : null;
        $steering = $this->steering?->find($datasetId);
        $this->records->patch($datasetId, static function (Dataset $d) use ($from, $failed, $card, $plan, $steering): array {
            $budget = $d->budget;
            foreach (PlanWorkflow::SYNTHESIZED_BUDGET_KEYS as $k) {
                if (array_key_exists($k, (array) ($from['budget'] ?? []))) { $budget[$k] = $from['budget'][$k]; } else { unset($budget[$k]); }
            }
            $back = array_intersect_key($from, array_flip(self::FIELDS)) + ['budget' => $budget, 'search' => $from['search']];
            $stats = PlanChangeRecords::failedIn($d->stats, $card);
            unset($stats[self::FROM]);
            // What the card shows as given back: the notice holds while it still shows that (failed()).
            return $back + ['stats' => $stats + [self::FAILED => $failed + ['basis' => self::basis($d->with($back), $plan, $steering)]]];
        });
        if ($card !== '' && $this->events !== null) {
            try {
                AssistLog::keepAnswer($this->events, $datasetId, $card, AssistReply::command('proposal', self::said(['reason' => self::words($stopReason, $error)])));
            } catch (\Throwable $e) {
                error_log('SJ command center: the answer of a change whose re-plan failed on ' . $datasetId . ': ' . $e->getMessage());
            }
        }
        return true;
    }

    /** Planned: nothing of a re-plan's snapshot, failure or mark is left (no write when there is none). */
    public function clear(string $datasetId): void
    {
        $stats = $this->records->get($datasetId)->stats;
        if (self::without($stats) === $stats) { return; }
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => self::without($d->stats)]);
    }

    /**
     * Why the person's change could not be planned, in words, for the plan card (switch on: the search given back and still waiting on
     * its card, the card still the one given back: $basis, the card's basis() now, asked only then) and the stopped strip (off:
     * stopped by a planning failure right after a re-plan, never run); null when it is not so.
     * @param list<Run> $runs @param \Closure(): string $basis @return ?array{reason: string, change: string}
     */
    public static function failed(Dataset $ds, ?SearchState $s, array $runs, bool $on, \Closure $basis): ?array
    {
        if ($s === null || !FirstLook::onlyLooks($runs)) { return null; }   // before the run: no pass but its first looks
        if ($on) {
            $f = $ds->stats[self::FAILED] ?? null;
            if (!is_array($f) || $s->status !== 'waiting' || empty($s->pending['review']) || ($f['basis'] ?? null) !== $basis()) { return null; }
            return ['reason' => self::reasonOf($f), 'change' => (string) ($f['change'] ?? '')];
        }
        $m = $ds->stats[self::MARK] ?? null;
        if (!is_array($m) || !PlanWorkflow::planningFailed($s)) { return null; }
        return ['reason' => self::words($s->stopReason, $s->error), 'change' => (string) ($m['change'] ?? '')];
    }

    /**
     * What the plan card shows of $ds with $plan and $steering, as one fingerprint: its lines (PlanCard::lines) and its request. Any
     * edit the person sees on the card changes it (a column, the place, a search, a Keep rule), a new estimate does not.
     */
    public static function basis(Dataset $ds, ?PlanVersion $plan, ?SteeringProfile $steering): string
    {
        $card = PlanCard::build($ds, $plan, [], $steering);
        return md5((string) json_encode([PlanCard::lines($card), $card['request']]));
    }

    /** The plan card's sentence for $ds's re-plan that failed and was given back (stats.replan_failed), null when there is none. */
    public static function saidOf(Dataset $ds): ?string
    {
        $f = $ds->stats[self::FAILED] ?? null;
        return is_array($f) ? self::said(['reason' => self::reasonOf($f)]) : null;
    }

    /** The plan card's sentence: "Your change could not be planned: {reason}. The plan you reviewed is unchanged." @param array{reason: string} $failed */
    public static function said(array $failed): string
    {
        $why = trim((string) ($failed['reason'] ?? ''));
        // The reason in the sentence's flow: its first letter lower, unless it starts a word in capitals.
        $why = $why !== '' && !preg_match('/^\p{Lu}{2}/u', $why) ? mb_strtolower(mb_substr($why, 0, 1)) . mb_substr($why, 1) : $why;
        return 'Your change could not be planned' . ($why !== '' ? ': ' . rtrim($why, '.') : '') . '. ' . self::UNCHANGED;
    }

    /** Each plan version back to the state it had ($was: id => state), the reviewed ones first; one made since is Superseded. @param array<string, string> $was */
    private function plansBack(string $datasetId, array $was): void
    {
        $versions = $this->plans->forDataset($datasetId);
        // An Approved one is put back before any is superseded, so the search always has an Approved plan (as PlanWorkflow::newVersion).
        usort($versions, static fn($a, $b): int => (int) !isset($was[$a->id]) <=> (int) !isset($was[$b->id]));
        foreach ($versions as $pv) {
            $state = isset($was[$pv->id]) ? (PlanStatus::tryFrom((string) $was[$pv->id]) ?? $pv->status) : PlanStatus::Superseded;
            if ($state !== $pv->status) { $this->plans->save($pv->with(['status' => $state])); }
        }
    }

    /** @param array<string, mixed> $f stats.replan_failed */
    private static function reasonOf(array $f): string
    {
        return self::words(self::str($f['reason'] ?? null), self::str($f['error'] ?? null));
    }

    /** A stop reason and an error in the words the search says them in (SearchCopy). */
    private static function words(?string $stopReason, ?string $error): string
    {
        return SearchCopy::stopReason($stopReason) ?: SearchCopy::errorCause($error);
    }

    private static function str(mixed $v): ?string
    {
        return is_string($v) && $v !== '' ? $v : null;
    }

    /** @param array<string, mixed> $stats @return array<string, mixed> */
    private static function without(array $stats): array
    {
        unset($stats[self::FROM], $stats[self::FAILED], $stats[self::MARK]);
        return $stats;
    }
}
