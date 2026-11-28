<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Account\Edition;
use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostEntry, Dataset, Run, SearchState};
use App\Lib\Harvester\Service\RunService;

/**
 * A search's AI in dollars as its page's header counts it (SpendSummary over the service's cost lines, SpendLedger), for the
 * credit limits' count of what the header says (LimitCredits): each debit of a pass, each content check of a search
 * session, and the session's debits held until Ujeebu confirms them. Its lines, runs and held debits are read once, when
 * first asked. The price is never read here: LimitCredits turns the dollars into credits at the search's rate.
 */
final class HeaderAi
{
    /** @var array{0: Dataset, 1: array<string, Run>, 2: list<CostEntry>, 3: SpendPricing, 4: list<string>}|null */
    private ?array $read = null;

    public function __construct(private readonly RunService $svc, private readonly string $datasetId) {}

    /**
     * Each debit of the pass $runId in dollars, the planning charged with it included (SpendSummary::passDebitsUsd: none for a
     * pass given back, each debit its pass end made apart on its own); [] for a run it can't find.
     * @return list<float>
     */
    public function pass(string $runId): array
    {
        [$ds, $byId, $lines, $pricing, $held] = $this->read();
        $run = $byId[$runId] ?? null;
        return $run === null ? [] : SpendSummary::passDebitsUsd($run, $lines, $pricing, $held, (array) ($ds->search['passLog'][$runId] ?? []));
    }

    /**
     * Each content check the search session $s paid apart in dollars (SpendSummary::checksUsd: its lines from the session's
     * start on), held ones too.
     * @return list<float>
     */
    public function checks(SearchState $s): array
    {
        return SpendSummary::checksUsd($this->read()[2], self::since($s));
    }

    /**
     * Each debit of the search session $s held until Ujeebu confirms it, in dollars (SpendSummary::heldUsd: an action's or a
     * content check's), which the header leaves out until then.
     * @return list<float>
     */
    public function held(SearchState $s): array
    {
        [, , $lines, , $notCharged] = $this->read();
        return SpendSummary::heldUsd($lines, $notCharged, self::since($s));
    }

    /** The session's start in epoch seconds, 0 when it can't be read (every line counts). */
    private static function since(SearchState $s): int
    {
        $at = $s->startedAt !== '' ? strtotime($s->startedAt, Clock::now()) : false;
        return $at === false ? 0 : $at;
    }

    /** @return array{0: Dataset, 1: array<string, Run>, 2: list<CostEntry>, 3: SpendPricing, 4: list<string>} */
    private function read(): array
    {
        if ($this->read === null) {
            $ds = $this->svc->getDataset($this->datasetId);
            $runs = $this->svc->runs($this->datasetId);
            $ledger = SpendRoot::ledger($this->svc);
            $lines = $ledger->lines($ds, $runs);
            $hosted = Edition::isHosted();
            $byId = [];
            foreach ($runs as $r) { $byId[$r->id] = $r; }
            $this->read = [$ds, $byId, $lines, new SpendPricing($hosted, null), $ledger->notCharged($ds, $lines, $hosted)];
        }
        return $this->read;
    }
}
