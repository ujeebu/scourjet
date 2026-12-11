<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow};

/**
 * The look for duplicates after each pass: a dry run of the re-match over the stored rows, by its rules alone (Rematch::check:
 * local, no AI, no credits), whose pairs the workbook's line says ("2 rows may be duplicates · Review", _state/dupes). Review
 * shows them with their merge (_duplicates_preview); Dismiss there keeps them apart for good. Kept on the search, in
 * Dataset::$stats['duplicates']:
 *   pairs      the [keep, merged] row ids it found (at most MAX_PAIRS kept)
 *   at, rev    when it looked and the row rev it read: a pass that changed no row is not looked at again
 *   complete   false when its time (SECONDS) ran out first: the pairs are those it found until then
 *   ms         how long it took
 *   dismissed  the pairs the person dismissed (pairKey), never offered again and never merged by a re-match
 *   likely     the rows that may be one entity although the rules keep them apart (LikelyDuplicates: one website, one
 *              street address), [a, b, why, value]: offered on the same line, merged or kept apart one pair at a time
 * A merge or a dismissal of the rules' pairs from Review empties them; a likely pair answered leaves the list. The line is
 * gone once neither holds a pair, until a later pass finds others.
 */
final class DuplicateCheck
{
    public const KEY = 'duplicates';
    /**
     * The longest one look after a pass takes; past it, the pairs found so far are kept. A look at 2,000 rows took 2.5 to 6 s
     * (Rematch::check): this lets one of about 3,000 rows finish on a slower server.
     */
    public const SECONDS = 10.0;
    /**
     * From how many rows its pass says the look as it starts and once it is done (afterPass's $said): below it the look takes
     * well under a second, and two lines a pass about it would only crowd the run's lines.
     */
    public const SAID_FROM_ROWS = 500;
    /** Most pairs kept from one look (the line says how many of them are still there). */
    private const MAX_PAIRS = 500;
    /** Most dismissed pairs kept, the latest. */
    private const MAX_DISMISSED = 2000;

    public function __construct(
        private readonly Rows $rows,
        private readonly DatasetRecords $records,
        private readonly array $genericTokens = [],
    ) {}

    /** A pair's key, whichever row comes first: the two ids in order, "a|b". */
    public static function pairKey(string $a, string $b): string
    {
        return strcmp($a, $b) <= 0 ? $a . '|' . $b : $b . '|' . $a;
    }

    /** @return array{pairs?: list<array{0: string, 1: string}>, at?: string, rev?: int, complete?: bool, ms?: int, dismissed?: list<string>, likely?: list<array{0: string, 1: string, 2: string, 3: string}>} */
    public static function of(Dataset $ds): array
    {
        return is_array($ds->stats[self::KEY] ?? null) ? $ds->stats[self::KEY] : [];
    }

    /** @return array<string, true> the pairs the person dismissed, by pairKey */
    public static function dismissedOf(Dataset $ds): array
    {
        return array_fill_keys(array_map('strval', (array) (self::of($ds)['dismissed'] ?? [])), true);
    }

    /**
     * How many rows the line says may be duplicates: the stored pairs whose two rows are both still there and both shown
     * (neither cut since, nor merged away).
     *
     * @param list<DatasetRow> $rows the dataset's rows, cut ones included
     */
    public static function count(Dataset $ds, array $rows): int
    {
        $pairs = [...(array) (self::of($ds)['pairs'] ?? []), ...(array) (self::of($ds)['likely'] ?? [])];
        if ($pairs === []) { return 0; }
        $shown = [];
        foreach ($rows as $r) { if ($r->reviewState !== 'cut') { $shown[$r->id] = true; } }
        $n = 0;
        foreach ($pairs as $p) {
            if (is_array($p) && isset($shown[(string) ($p[0] ?? '')], $shown[(string) ($p[1] ?? '')])) { $n++; }
        }
        return $n;
    }

    /**
     * After a pass: looks again when a row changed since the last look, and keeps what it found. Never throws. $said: told the
     * rows' count as the look starts, and what it found once it is done (a few seconds on a large search: its pass says both,
     * StepStarted and its result line).
     * @param ?\Closure(int, ?array{pairs: int, complete: bool}): void $said
     */
    public function afterPass(string $datasetId, ?\Closure $said = null): void
    {
        $rows = 0;
        try {
            // The rev is read before the rows: a write that lands meanwhile makes the next pass look again.
            $rev = $this->rows->rowRev($datasetId);
            $ds = $this->records->get($datasetId);
            $was = self::of($ds);
            if (isset($was['rev']) && (int) $was['rev'] === $rev) { return; }
            if ($said !== null) {
                $rows = (int) ($ds->stats['rows'] ?? 0);
                $rows = $rows > 0 ? $rows : $this->rows->visibleCount($datasetId);
                $said($rows, null);
            }
            $t = hrtime(true);
            $found = (new Rematch($this->rows, $this->records, $this->genericTokens))->check($datasetId, self::SECONDS);
            $likely = $this->likely($datasetId, $found['pairs']);
            $ms = (int) round((hrtime(true) - $t) / 1e6);
            $this->keep($datasetId, $found['pairs'], $rev, $found['complete'], $ms, $likely);
            if ($said !== null) { $said($rows, ['pairs' => count($found['pairs']), 'complete' => (bool) $found['complete']]); }
            if (!$found['complete']) {
                error_log('SJ duplicate check of ' . $datasetId . ' stopped at its ' . self::SECONDS . ' s limit (' . $found['rows'] . ' rows, ' . count($found['pairs']) . ' pairs so far)');
            }
        } catch (\Throwable $e) {
            error_log('SJ duplicate check failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
        }
    }

    /**
     * The rows that may be one entity although the rules keep them apart (LikelyDuplicates), as the dataset's rows stand: the
     * rules' own pairs ($pairs) and the pairs the person dismissed left out.
     *
     * @param list<array{0: string, 1: string}> $pairs the rules' pairs
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    public function likely(string $datasetId, array $pairs): array
    {
        $ds = $this->records->get($datasetId);
        $skip = self::dismissedOf($ds);
        foreach ($pairs as $p) { $skip[self::pairKey((string) $p[0], (string) $p[1])] = true; }
        return LikelyDuplicates::pairs($ds, $this->rows->rows($datasetId, ['includeCut' => true]), $skip);
    }

    /**
     * Keeps a look's pairs (after a pass, or Review's own full dry run), and the likely ones beside them.
     *
     * @param list<array{0: string, 1: string}> $pairs
     * @param list<array{0: string, 1: string, 2: string, 3: string}> $likely
     */
    public function keep(string $datasetId, array $pairs, int $rev, bool $complete, int $ms = 0, array $likely = []): void
    {
        $pairs = array_slice(array_values($pairs), 0, self::MAX_PAIRS);
        $likely = array_slice(array_values($likely), 0, self::MAX_PAIRS);
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [self::KEY => [
            'pairs' => $pairs, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'rev' => $rev, 'complete' => $complete, 'ms' => $ms,
        ] + ($likely !== [] ? ['likely' => $likely] : []) + array_intersect_key(self::of($d), ['dismissed' => true])])]);
    }

    /** The pairs merged from Review: the line goes until a later pass finds others (the likely pairs stay until answered). */
    public function merged(string $datasetId): void
    {
        if ((self::of($this->records->get($datasetId))['pairs'] ?? []) === []) { return; }
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [self::KEY => ['pairs' => []] + self::of($d)])]);
    }

    /**
     * The person dismissed these [keep, merged] pairs: never offered or merged again, and the line goes. The number of
     * pairs dismissed. $likely: they are likely pairs (LikelyDuplicates): those leave the list, the rules' pairs stay.
     *
     * @param list<array{0: string, 1: string}> $pairs
     */
    public function dismiss(string $datasetId, array $pairs, bool $likely = false): int
    {
        $keys = self::keysOf($pairs);
        $this->records->patch($datasetId, static function (Dataset $d) use ($keys, $likely): array {
            $was = self::of($d);
            $all = array_values(array_unique([...array_map('strval', (array) ($was['dismissed'] ?? [])), ...array_keys($keys)]));
            $now = $likely ? ['likely' => self::without((array) ($was['likely'] ?? []), $keys)] : ['pairs' => []];
            return ['stats' => array_replace($d->stats, [self::KEY => $now + ['dismissed' => array_slice($all, -self::MAX_DISMISSED)] + $was])];
        });
        return count($keys);
    }

    /** These likely pairs were answered (merged): they leave the list. @param list<array{0: string, 1: string}> $pairs */
    public function likelyAnswered(string $datasetId, array $pairs): void
    {
        $keys = self::keysOf($pairs);
        if ($keys === []) { return; }
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [self::KEY => ['likely' => self::without((array) (self::of($d)['likely'] ?? []), $keys)] + self::of($d)])]);
    }

    /** @param list<array{0: string, 1: string}> $pairs @return array<string, true> */
    private static function keysOf(array $pairs): array
    {
        $keys = [];
        foreach ($pairs as $p) {
            if ((string) ($p[0] ?? '') !== '' && (string) ($p[1] ?? '') !== '' && $p[0] !== $p[1]) { $keys[self::pairKey((string) $p[0], (string) $p[1])] = true; }
        }
        return $keys;
    }

    /** @param list<mixed> $list @param array<string, true> $keys @return list<array> */
    private static function without(array $list, array $keys): array
    {
        return array_values(array_filter($list, static fn($p): bool => is_array($p) && !isset($keys[self::pairKey((string) ($p[0] ?? ''), (string) ($p[1] ?? ''))])));
    }
}
