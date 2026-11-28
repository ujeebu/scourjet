<?php
namespace App\Lib\Harvester\Service\Spend;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{CostEntry, Dataset, Run};
use App\Lib\Harvester\Service\BudgetLedger;

/**
 * The cost lines the spend is read from, kept for as long as this ledger lives (built by SpendRoot for a request or a
 * stream): a stream draws the state every half second, and reading the lines each time is what this saves.
 *
 * A dataset's lines are read again as soon as one is written by any process (its write mark), a run moves on or the
 * planning is charged, and at the latest after TTL seconds. The live pass's own lines leave the mark as it was: its
 * events already count them (SpendSummary rule 4), so its frames never read for them, and the lines kept may be behind
 * its events, which is harmless.
 *
 * Hosted, the action lines whose debits are held until Ujeebu confirms their ids count nowhere (notCharged).
 */
final class SpendLedger
{
    public const TTL = 15;

    /** The datasets whose lines are kept at once; the oldest goes past it (a long stream that read many). */
    private const KEPT = 64;

    /** @var array<string, array{key: string, at: int, lines: list<CostEntry>}> dataset id => its lines as last read */
    private array $read = [];

    public function __construct(private readonly CostLines $costs, private readonly HeldDebits $held) {}

    /**
     * @param list<Run> $runs the dataset's runs
     * @param ?string $liveRunId the pass going on now, whose own lines its events count
     * @return list<CostEntry> the dataset's lines: read again when the key changes or after TTL seconds; [] with no ledger
     */
    public function lines(Dataset $ds, array $runs, ?string $liveRunId = null): array
    {
        $mark = $this->costs->writeMark($ds->id, $liveRunId ?? '');   // first: lines read after it are never older than it
        if ($mark === null) { return []; }
        $key = self::key($ds, $runs, $mark);
        $now = Clock::now();
        $kept = $this->read[$ds->id] ?? null;
        if ($kept === null || $kept['key'] !== $key || $now - $kept['at'] >= self::TTL) {
            unset($this->read[$ds->id]);
            if (count($this->read) >= self::KEPT) { unset($this->read[array_key_first($this->read)]); }
            $kept = $this->read[$ds->id] = ['key' => $key, 'at' => $now, 'lines' => $this->costs->lines($ds->id)];
        }
        return $kept['lines'];
    }

    /**
     * Hosted: the ids of $lines whose debits are held until Ujeebu confirms them: an action's or a content check's, whose
     * line id is ai_<action id> and whose debit is HostedActionBilling::debitId(dataset, action id). [] self-hosted.
     *
     * @param list<CostEntry> $lines the dataset's lines
     * @return list<string>
     */
    public function notCharged(Dataset $ds, array $lines, bool $hosted): array
    {
        if (!$hosted) { return []; }
        $held = $this->held->held();
        if ($held === []) { return []; }
        $ids = [];
        foreach ($lines as $l) {
            if ($l->provider !== 'LLM' || !(BudgetLedger::isActionOp($l->op) || $l->op === BudgetLedger::POLICY_OP)) { continue; }
            if (isset($held[\App\Lib\Edition\Extensions::billing()->actionDebitId($ds->id, substr($l->id, 3))])) { $ids[] = $l->id; }
        }
        return $ids;
    }

    /** The next read of each dataset comes from the ledger again. */
    public function forget(): void
    {
        $this->read = [];
    }

    /** @param list<Run> $runs */
    private static function key(Dataset $ds, array $runs, string $mark): string
    {
        $moves = array_map(static fn(Run $r): array => [$r->id, $r->status->value, $r->finishedAt, $r->summary['credits'] ?? null, $r->summary['llmUsd'] ?? null], $runs);
        return md5((string) json_encode([$mark, $moves, $ds->stats['planning'] ?? null, $ds->stats['planning_charged'] ?? null]));
    }
}
