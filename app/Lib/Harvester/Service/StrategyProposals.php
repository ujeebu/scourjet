<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Repository\SteeringProfileRepository;
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * The engine's strategy changes between passes, as proposals the person accepts or skips before they apply (the parked
 * change strategy_approval): the self-check's searches, hosts read last and columns read from a host's own pages
 * (SelfCheck), the searches a steering note adds or drops (ReviewWorkflow::noteToSearches), the exclude rules the
 * marks' reading adds (ReviewWorkflow::interpretMarksIfChanged); with change_cards instead, the self-check's alone
 * (betweenRuns()). Kept in the dataset's stats.proposals, each with an id, its kind, a label in plain words for the
 * person, its reason and where it came from; applied only when accepted, one by one or all at once (answer()), the searches
 * accepted at once as one new version of the plan (PlanWorkflow::reviseForChange), and what was applied kept for the plan
 * card (AppliedChange: "Changed since the last plan"), those that make no version too. Nothing waits on them: a pass that
 * starts with proposals open runs the plan as accepted so far.
 */
final class StrategyProposals
{
    /** The parked change that makes the strategy changes proposals (app/Config/parked.json). */
    public const SWITCH = 'strategy_approval';

    public const OPEN = 'open';
    public const ACCEPTED = 'accepted';
    public const SKIPPED = 'skipped';

    /** Each kind of proposal: what accepting it does (apply()). */
    public const KINDS = ['add_query', 'drop_query', 'lower_host', 'detail_fields', 'exclude_rule'];

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly PlanWorkflow $plans,
        private readonly FrontierService $frontiers,
        private readonly ?SteeringProfileRepository $steering = null,
        /** The search's runs: the run an applied change is for (AppliedChange::nextRun); null: the first. */
        private readonly ?\App\Lib\Harvester\Repository\RunRepository $runs = null,
    ) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * The self-check's changes after a run wait as proposals, on the card and its route (spec item 2): with this switch,
     * or with change_cards (ChangeCards), which makes only the self-check's changes wait. Neither switch turns the other
     * on: on() stays strategy_approval's own, and the steering's and the marks' changes wait only with it (preflight C15).
     */
    public static function betweenRuns(): bool
    {
        return self::on() || ChangeCards::on();
    }

    /** A proposal's label for the person, in plain words. @param array<string,mixed> $p */
    public static function label(array $p): string
    {
        return match ((string) ($p['kind'] ?? '')) {
            'add_query' => "Search also: '" . (string) ($p['query'] ?? '') . "'",
            'drop_query' => "Stop searching: '" . (string) ($p['query'] ?? '') . "'",
            'lower_host' => 'Read last: ' . (string) ($p['host'] ?? ''),
            'detail_fields' => 'Read ' . implode(', ', array_map('strval', (array) ($p['fields'] ?? []))) . ' from ' . (string) ($p['host'] ?? '') . "'s own pages",
            'exclude_rule' => 'Leave out rows whose ' . (string) ($p['rule']['field'] ?? '') . (isset($p['rule']['equals'])
                ? " is '" . (string) $p['rule']['equals'] . "'" : " contains '" . (string) ($p['rule']['contains'] ?? '') . "'"),
            default => '',
        };
    }

    /**
     * Store the proposals, open, each once (one already stored, whatever its state, is not proposed again).
     *
     * @param list<array<string,mixed>> $proposals each {kind, source, why, and its payload: query | host | host+fields | rule}
     * @return list<array<string,mixed>> the proposals added
     */
    public function propose(string $datasetId, array $proposals): array
    {
        $added = [];
        $this->records->patch($datasetId, static function (Dataset $d) use ($proposals, &$added): array {
            $stored = array_values((array) ($d->stats['proposals'] ?? []));
            $have = array_fill_keys(array_column($stored, 'id'), true);
            foreach ($proposals as $p) {
                if (!in_array($p['kind'] ?? '', self::KINDS, true)) { continue; }
                $payload = array_intersect_key($p, array_flip(['kind', 'query', 'host', 'fields', 'rule']));
                $id = substr(hash('sha256', (string) json_encode($payload)), 0, 12);
                if (isset($have[$id])) { continue; }
                $have[$id] = true;
                $item = ['id' => $id] + $payload + ['label' => self::label($payload), 'why' => mb_substr(trim((string) ($p['why'] ?? '')), 0, 200),
                    'source' => (string) ($p['source'] ?? ''), 'state' => self::OPEN, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
                $stored[] = $item;
                $added[] = $item;
            }
            return ['stats' => array_replace($d->stats, ['proposals' => $stored])];
        });
        return $added;
    }

    /** The proposals not answered yet. @return list<array<string,mixed>> */
    public function open(string $datasetId): array
    {
        return array_values(array_filter((array) ($this->records->get($datasetId)->stats['proposals'] ?? []),
            static fn($p): bool => is_array($p) && ($p['state'] ?? '') === self::OPEN));
    }

    /**
     * Accept and skip proposals: $accept and $skip are lists of ids, or ['all'] for every open one. An accepted one is
     * applied now (apply()), a skipped one never is; an id answered already, or unknown, is left as it is.
     *
     * @param list<string> $accept
     * @param list<string> $skip
     * @return array{accepted: list<string>, skipped: list<string>}
     */
    public function answer(string $datasetId, array $accept, array $skip = []): array
    {
        $open = $this->open($datasetId);
        $ids = array_column($open, 'id');
        $acceptIds = $accept === ['all'] ? $ids : array_values(array_intersect($ids, array_map('strval', $accept)));
        $skipIds = $skip === ['all'] ? array_values(array_diff($ids, $acceptIds)) : array_values(array_diff(array_intersect($ids, array_map('strval', $skip)), $acceptIds));
        $accepted = array_values(array_filter($open, static fn(array $p): bool => in_array($p['id'], $acceptIds, true)));
        if ($accepted !== []) { $this->applyAll($datasetId, $accepted); }
        $now = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $this->records->patch($datasetId, static function (Dataset $d) use ($acceptIds, $skipIds, $now): array {
            $stored = array_values((array) ($d->stats['proposals'] ?? []));
            foreach ($stored as $i => $p) {
                if (($p['state'] ?? '') !== self::OPEN) { continue; }
                if (in_array($p['id'] ?? '', $acceptIds, true)) { $stored[$i] = ['state' => self::ACCEPTED, 'answered_at' => $now] + $p; }
                elseif (in_array($p['id'] ?? '', $skipIds, true)) { $stored[$i] = ['state' => self::SKIPPED, 'answered_at' => $now] + $p; }
            }
            return ['stats' => array_replace($d->stats, ['proposals' => $stored])];
        });
        return ['accepted' => $acceptIds, 'skipped' => $skipIds];
    }

    /**
     * What accepting proposals does, all at once: the changes the engine would have made itself with the switch off. Their
     * searches are added and dropped as one new version of the plan (never its last search: dropping every one leaves the
     * first), the rest each as it is; then what changed is kept for the run they are for (AppliedChange): the card's lines
     * that differ, and a line for each change the card does not show (a site read last, columns read from a site's pages).
     *
     * @param list<array<string,mixed>> $accepted
     */
    private function applyAll(string $datasetId, array $accepted): void
    {
        $from = $this->plans->approvedPlan($datasetId);
        $before = $this->card($datasetId, $from);
        $adds = $drops = $lines = [];
        foreach ($accepted as $p) {
            match ($p['kind']) {
                'add_query' => $adds[] = (string) $p['query'],
                'drop_query' => $drops[] = (string) $p['query'],
                default => $lines[] = $this->apply($datasetId, $p),
            };
        }
        if (($adds !== [] || $drops !== []) && $from !== null) {
            $have = array_values(array_map('strval', (array) ($from->body['queries'] ?? [])));
            $next = PlanEdits::searches($have, $drops, $adds, true);
            // The plan of the next run, a version of its own, as any change applied (the run that went on keeps its plan).
            if ($next !== $have) { $this->plans->reviseForChange($datasetId, array_replace($from->body, ['queries' => $next]), 'proposal'); }
            // Each search a stop was accepted for leaves the frontier too, unless it is the one the plan keeps.
            $dropped = array_values(array_unique(array_diff($drops, $next)));
            if ($dropped !== []) { $this->frontiers->dropQueries($datasetId, $dropped); }
        }
        $to = $this->plans->approvedPlan($datasetId);
        $changes = [...PlanCard::changes($before, $this->card($datasetId, $to)), ...array_values(array_filter($lines))];
        if ($changes === []) { return; }
        $run = AppliedChange::nextRun($this->runs?->forDataset($datasetId) ?? []);
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => AppliedChange::kept($d->stats, $from?->id, $to?->id, $run, $changes)]);
    }

    /** The plan card of $datasetId's search with $plan, as the person reads it (PlanCard::build, its steering's rules). @return array<string,mixed> */
    private function card(string $datasetId, ?\App\Lib\Harvester\Domain\PlanVersion $plan): array
    {
        return PlanCard::build($this->records->get($datasetId), $plan, [], $this->steering?->find($datasetId));
    }

    /**
     * What accepting a proposal that is no search does: the change the engine would have made itself with the switch off. Its
     * line for the plan card when the card does not show it (a site read last, columns read from a site's pages), else null.
     * @param array<string,mixed> $p @return ?array{key: string, what: string, from: string, to: string, detail: list<string>}
     */
    private function apply(string $datasetId, array $p): ?array
    {
        switch ($p['kind']) {
            case 'lower_host':
                $lowered = [];
                foreach ((array) ($this->frontiers->frontier($datasetId)['lowered'] ?? []) as $host => $reasons) {
                    if (in_array(SelfCheck::LOWERED, (array) $reasons, true)) { $lowered[] = (string) $host; }
                }
                $this->frontiers->lowerHosts($datasetId, SelfCheck::LOWERED, array_values(array_unique([...$lowered, (string) $p['host']])));
                return ['key' => 'read_last', 'what' => 'Read last', 'from' => '', 'to' => (string) $p['host'], 'detail' => []];
            case 'detail_fields':
                $this->frontiers->holdDetailFields($datasetId, (string) $p['host'], array_map('strval', (array) $p['fields']));
                return ['key' => 'detail_fields', 'what' => 'Read from its own pages', 'from' => '',
                    'to' => implode(', ', array_map(static fn($f): string => Workbook::label((string) $f), (array) $p['fields'])) . ' from ' . (string) $p['host'], 'detail' => []];
            case 'exclude_rule':
                if ($this->steering === null) { return null; }
                $profile = $this->steering->find($datasetId) ?? SteeringProfile::empty();
                $rules = $profile->excludeRules;
                if (!in_array($p['rule'], $rules, false)) { $rules[] = (array) $p['rule']; }
                $this->steering->save($datasetId, new SteeringProfile($profile->guidance, $rules, $profile->positives, $profile->negatives,
                    $profile->reextractRules, $profile->notes, $profile->droppedRules));
                return null;   // the card's Keep line says it
        }
        return null;
    }
}
