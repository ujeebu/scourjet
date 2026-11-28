<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Service\DatasetRecords;

/**
 * A reconsideration's suggestions as cards the person answers (the parked reconsider_cards; spec 6.10: strategy changes
 * wait for the person, never applied unapproved), kept on the search (stats.suggestions), each once (Suggestion::id):
 * - open: shown with Accept and Reject;
 * - accepted: shown with Undo until it takes effect: the action loop takes it at the start of the next round of a run
 *   (this one's, or the next run's first: takeAccepted), and applies it in code (Reconsider::beforeRound);
 * - applied (taken by a round: its run and round kept) or rejected: no longer shown.
 * Read and written by the web (the answers) and the pass's worker (new suggestions, the accepted ones taken) under the
 * search's record lock (DatasetRecords::patch), so an Undo and a round's take never both win.
 */
final class Suggestions
{
    /** The parked switch that makes a reconsideration's suggestions cards (app/Config/parked.json). */
    public const SWITCH = 'reconsider_cards';

    public const OPEN = 'open';
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const APPLIED = 'applied';

    /** The answers a card posts. */
    public const ANSWERS = ['accept', 'reject', 'undo'];

    /** The most suggestions a search keeps: past it the oldest answered ones go (the open and accepted ones always stay). */
    private const KEEP = 200;

    /** Where a search keeps them (its stats). */
    public const KEY = 'suggestions';

    public function __construct(private readonly DatasetRecords $records) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /**
     * Stores the suggestions not stored yet (in any state), open, with the run they were made in.
     *
     * @param list<Suggestion> $suggestions
     * @return list<array<string, mixed>> the ones added
     */
    public function propose(string $datasetId, array $suggestions, ?string $runId): array
    {
        if ($suggestions === []) { return []; }
        $added = [];
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $this->records->patch($datasetId, static function (Dataset $d) use ($suggestions, $runId, $at, &$added): array {
            $stored = self::stored($d);
            $have = array_fill_keys(array_column($stored, 'id'), true);
            foreach ($suggestions as $s) {
                $item = $s->toArray();
                if (isset($have[$item['id']])) { continue; }
                $have[$item['id']] = true;
                $item += ['state' => self::OPEN, 'run_id' => $runId, 'at' => $at];
                $stored[] = $item;
                $added[] = $item;
            }
            return $added === [] ? [] : ['stats' => array_replace($d->stats, [self::KEY => self::trimmed($stored)])];
        });
        return $added;
    }

    /** @return list<array<string, mixed>> every suggestion kept, oldest first */
    public function all(string $datasetId): array
    {
        return self::stored($this->records->get($datasetId));
    }

    /** @return list<array<string, mixed>> the ones the person still sees: open, and accepted ones not applied yet; newest first */
    public function shown(string $datasetId): array
    {
        return self::shownOf($this->records->get($datasetId));
    }

    /** @return list<array<string, mixed>> the latest reconsideration's first, each one's in the order it made them */
    public static function shownOf(Dataset $d): array
    {
        $out = array_values(array_filter(self::stored($d), static fn(array $s): bool => in_array($s['state'] ?? '', [self::OPEN, self::ACCEPTED], true)));
        $keyed = array_map(null, $out, array_keys($out));
        usort($keyed, static fn(array $a, array $b): int => [(string) ($b[0]['at'] ?? ''), $a[1]] <=> [(string) ($a[0]['at'] ?? ''), $b[1]]);
        return array_column($keyed, 0);
    }

    /**
     * The person's answer to one: accept (an open one; a note is never accepted: the person sends its words as a change),
     * reject (an open one), undo (an accepted one not applied yet: open again). False when it changed nothing (unknown, or
     * not in a state the answer takes).
     */
    public function answer(string $datasetId, string $id, string $answer): bool
    {
        if (!in_array($answer, self::ANSWERS, true)) { return false; }
        $done = false;
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $this->records->patch($datasetId, static function (Dataset $d) use ($id, $answer, $at, &$done): array {
            $stored = self::stored($d);
            foreach ($stored as $i => $s) {
                if (($s['id'] ?? '') !== $id) { continue; }
                $state = (string) ($s['state'] ?? '');
                $next = match (true) {
                    $answer === 'accept' && $state === self::OPEN && ($s['kind'] ?? '') !== Suggestion::NOTE => self::ACCEPTED,
                    $answer === 'reject' && $state === self::OPEN => self::REJECTED,
                    $answer === 'undo' && $state === self::ACCEPTED => self::OPEN,
                    default => null,
                };
                if ($next === null) { break; }
                $stored[$i] = ['state' => $next, 'answered_at' => $at] + $s;
                $done = true;
                break;
            }
            return $done ? ['stats' => array_replace($d->stats, [self::KEY => $stored])] : [];
        });
        return $done;
    }

    /**
     * The accepted ones not applied yet, taken by a round of a run: marked applied (with the run and the round), returned
     * for the loop to apply. Under the record lock: an Undo sent meanwhile either came first (not taken) or after (too late).
     *
     * @return list<array<string, mixed>>
     */
    public function takeAccepted(string $datasetId, ?string $runId, int $round): array
    {
        // Most rounds find none: the search's record is read, and written only when one waits.
        if (array_filter(self::stored($this->records->get($datasetId)), static fn(array $s): bool => ($s['state'] ?? '') === self::ACCEPTED) === []) { return []; }
        $taken = [];
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        $this->records->patch($datasetId, static function (Dataset $d) use ($runId, $round, $at, &$taken): array {
            $stored = self::stored($d);
            foreach ($stored as $i => $s) {
                if (($s['state'] ?? '') !== self::ACCEPTED) { continue; }
                $stored[$i] = ['state' => self::APPLIED, 'applied_at' => $at, 'applied_run_id' => $runId, 'applied_round' => $round] + $s;
                $taken[] = $s;
            }
            return $taken === [] ? [] : ['stats' => array_replace($d->stats, [self::KEY => $stored])];
        });
        return $taken;
    }

    /**
     * The families the person stopped in an earlier round or run (applied leave suggestions): every later run leaves them
     * from its start. @return list<array{family: string, label: string}>
     */
    public static function leftByPerson(Dataset $d): array
    {
        $out = [];
        foreach (self::stored($d) as $s) {
            if (($s['state'] ?? '') === self::APPLIED && ($s['kind'] ?? '') === Suggestion::LEAVE && is_string($s['family'] ?? null) && $s['family'] !== '') {
                $out[] = ['family' => $s['family'], 'label' => (string) ($s['family_label'] ?? '')];
            }
        }
        return $out;
    }

    /** The box a pass's reconsideration uses for $datasetId's run $runId. */
    public function box(string $datasetId, ?string $runId): SuggestionBox
    {
        $store = $this;
        return new class ($store, $datasetId, $runId) implements SuggestionBox {
            public function __construct(private readonly Suggestions $store, private readonly string $datasetId, private readonly ?string $runId) {}

            public function propose(array $suggestions): array
            {
                return $this->store->propose($this->datasetId, $suggestions, $this->runId);
            }

            public function takeAccepted(int $round): array
            {
                return $this->store->takeAccepted($this->datasetId, $this->runId, $round);
            }
        };
    }

    /** @return list<array<string, mixed>> */
    private static function stored(Dataset $d): array
    {
        return array_values(array_filter((array) ($d->stats[self::KEY] ?? []), static fn($s): bool => is_array($s) && is_string($s['id'] ?? null) && $s['id'] !== ''));
    }

    /** @param list<array<string, mixed>> $stored @return list<array<string, mixed>> at most KEEP, the oldest answered ones dropped first */
    private static function trimmed(array $stored): array
    {
        $over = count($stored) - self::KEEP;
        if ($over <= 0) { return $stored; }
        foreach ($stored as $i => $s) {
            if ($over <= 0) { break; }
            if (!in_array($s['state'] ?? '', [self::OPEN, self::ACCEPTED], true)) { unset($stored[$i]); $over--; }
        }
        return array_values($stored);
    }
}
