<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;

/**
 * The search's one change in words (PlanChange) as kept on its stats (KEY: {id, state, words, reading, from_plan, basis,
 * changes, run, offer, note, at}) and the states it moves through, each move taken under the record lock (patchDataset):
 *
 *   open      read, waiting for the person's answer
 *   applied   made (or saved as a note); taken once, so a double click makes one
 *   failed    applied as a re-plan (a new kind of row before the first run) whose planning failed: the search was given back as
 *             reviewed (ReplanSnapshot::restore, failedIn()), so nothing of it was made
 *   skipped   the person said no
 *   replaced  read against a plan that changed since: it applies to nothing any more (Read it again)
 *   reading   read again and not answered yet (reading_at, and the state it was read from as was): a second Read it again,
 *             an Apply or a Skip meanwhile asks nothing and says so. One older than READING_STALE_SEC is taken for a reading
 *             whose process died: it counts as the state it was read from (stateOf()), so it may be read again, applied or
 *             skipped as that state may.
 */
final class PlanChangeRecords
{
    /** Where the open change is kept on the search's stats. */
    public const KEY = 'plan_change';
    public const OPEN = 'open';
    public const APPLIED = 'applied';
    public const SKIPPED = 'skipped';
    public const REPLACED = 'replaced';
    public const READING = 'reading';
    public const FAILED = 'failed';
    /** After this long a reading in flight is taken for one that died (its process gone). */
    public const READING_STALE_SEC = 300;

    public function __construct(private readonly RunService $svc) {}

    /** $rec's state as it stands: a reading gone stale counts as the state it was read from. @param array<string, mixed> $rec */
    public static function stateOf(array $rec): string
    {
        $state = (string) ($rec['state'] ?? '');
        if ($state !== self::READING || !self::stale($rec)) { return $state; }
        return (string) ($rec['was'] ?? self::REPLACED);
    }

    /** Whether $rec is being read again now (a reading not gone stale). @param array<string, mixed> $rec */
    public static function beingRead(array $rec): bool
    {
        return ($rec['state'] ?? '') === self::READING && !self::stale($rec);
    }

    /** The search's change when it is $proposalId, else null (none, or another one). @return ?array<string, mixed> */
    public function get(string $datasetId, string $proposalId): ?array
    {
        $rec = $this->svc->getDataset($datasetId)->stats[self::KEY] ?? null;
        return is_array($rec) && ($rec['id'] ?? null) === $proposalId ? $rec : null;
    }

    /**
     * $record kept as the search's change (a newer reading replaces an open one), or, read again for $replaces, only while
     * that one is still the search's and being read: a change sent meanwhile is never overwritten. Whether it was kept.
     * @param array<string, mixed> $record
     */
    public function keep(string $datasetId, array $record, ?string $replaces = null): bool
    {
        $kept = false;
        $this->svc->patchDataset($datasetId, static function (Dataset $d) use ($record, $replaces, &$kept): array {
            $cur = $d->stats[self::KEY] ?? null;
            if ($replaces !== null && (!is_array($cur) || ($cur['id'] ?? '') !== $replaces || ($cur['state'] ?? '') !== self::READING)) { return []; }
            $kept = true;
            return ['stats' => array_replace($d->stats, [self::KEY => $record])];
        });
        return $kept;
    }

    /**
     * The open change $proposalId taken to be made (now applied), once: [the change as it was, or null; whether it is being
     * read again meanwhile]. A reading gone stale of an open change is taken as the open change.
     * @return array{0: ?array<string, mixed>, 1: bool}
     */
    public function claim(string $datasetId, string $proposalId): array
    {
        return $this->take($datasetId, $proposalId, [self::OPEN], static fn(array $r): array => self::without($r, ['state' => self::APPLIED]));
    }

    /**
     * The change $proposalId taken to be read again (now reading), while it is replaced (read against a plan that changed since:
     * the only card that offers Read it again; an open one is applied, edited or skipped): [the change as it was, or null; whether
     * it is being read again already]. Its state before is kept as was, for restore().
     * @return array{0: ?array<string, mixed>, 1: bool}
     */
    public function claimToRead(string $datasetId, string $proposalId): array
    {
        return $this->take($datasetId, $proposalId, [self::REPLACED],
            static fn(array $r): array => array_replace($r, ['state' => self::READING, 'reading_at' => Clock::now(), 'was' => self::stateOf($r)]));
    }

    /** The change $proposalId, read again and not answered, back to $state, while it is still the one being read. */
    public function restore(string $datasetId, string $proposalId, string $state): void
    {
        $this->move($datasetId, $proposalId, static fn(array $r): bool => ($r['state'] ?? '') === self::READING, $state);
    }

    /** The change $proposalId set to $state (open again, or replaced), whatever it was. */
    public function mark(string $datasetId, string $proposalId, string $state): void
    {
        $this->move($datasetId, $proposalId, static fn(array $r): bool => true, $state);
    }

    /** The change $proposalId, taken to be made and not made after all (a note the steering path did not save), open again. */
    public function reopen(string $datasetId, string $proposalId): void
    {
        $this->move($datasetId, $proposalId, static fn(array $r): bool => ($r['state'] ?? '') === self::APPLIED, self::OPEN);
    }

    /**
     * The change $proposalId skipped, while it is open or replaced: SKIPPED, or READING while it is being read again (its new
     * card comes with the reading), or '' when it is not open any more.
     */
    public function skip(string $datasetId, string $proposalId): string
    {
        $said = '';
        $this->svc->patchDataset($datasetId, static function (Dataset $d) use ($proposalId, &$said): array {
            $r = $d->stats[self::KEY] ?? null;
            if (!is_array($r) || ($r['id'] ?? '') !== $proposalId) { return []; }
            if (self::beingRead($r)) { $said = self::READING; return []; }
            if (!in_array(self::stateOf($r), [self::OPEN, self::REPLACED], true)) { return []; }
            $said = self::SKIPPED;
            return ['stats' => array_replace($d->stats, [self::KEY => self::without($r, ['state' => self::SKIPPED])])];
        });
        return $said;
    }

    /**
     * $stats with the change $proposalId moved from applied to failed (its re-plan's planning failed: ReplanSnapshot::restore, in
     * its own write); as they are when the search's change is another one or was not applied. @param array<string, mixed> $stats
     * @return array<string, mixed>
     */
    public static function failedIn(array $stats, string $proposalId): array
    {
        $r = $stats[self::KEY] ?? null;
        if ($proposalId === '' || !is_array($r) || ($r['id'] ?? '') !== $proposalId || ($r['state'] ?? '') !== self::APPLIED) { return $stats; }
        return array_replace($stats, [self::KEY => self::without($r, ['state' => self::FAILED])]);
    }

    // ── Parts ───────────────────────────────────────────────────────────────

    /**
     * The change $proposalId moved by $to when its state (stateOf) is one of $from: [it as it was, or null; whether it is being
     * read again, so not taken]. @param list<string> $from @param \Closure(array): array $to @return array{0: ?array, 1: bool}
     */
    private function take(string $datasetId, string $proposalId, array $from, \Closure $to): array
    {
        $rec = null;
        $busy = false;
        $this->svc->patchDataset($datasetId, static function (Dataset $d) use ($proposalId, $from, $to, &$rec, &$busy): array {
            $r = $d->stats[self::KEY] ?? null;
            if (!is_array($r) || ($r['id'] ?? '') !== $proposalId) { return []; }
            if (self::beingRead($r)) { $busy = true; return []; }
            if (!in_array(self::stateOf($r), $from, true)) { return []; }
            $rec = $r;
            return ['stats' => array_replace($d->stats, [self::KEY => $to($r)])];
        });
        return [$rec, $busy];
    }

    /** The change $proposalId set to $state when $when says so of it. @param \Closure(array): bool $when */
    private function move(string $datasetId, string $proposalId, \Closure $when, string $state): void
    {
        $this->svc->patchDataset($datasetId, static function (Dataset $d) use ($proposalId, $when, $state): array {
            $r = $d->stats[self::KEY] ?? null;
            if (!is_array($r) || ($r['id'] ?? '') !== $proposalId || !$when($r)) { return []; }
            return ['stats' => array_replace($d->stats, [self::KEY => self::without($r, ['state' => $state])])];
        });
    }

    /** $r with $set, its reading's marks gone (a state other than reading has none). @param array<string, mixed> $r @param array<string, mixed> $set */
    private static function without(array $r, array $set): array
    {
        unset($r['reading_at'], $r['was']);
        return array_replace($r, $set);
    }

    /** @param array<string, mixed> $rec */
    private static function stale(array $rec): bool
    {
        return Clock::now() - (int) ($rec['reading_at'] ?? 0) > self::READING_STALE_SEC;
    }
}
