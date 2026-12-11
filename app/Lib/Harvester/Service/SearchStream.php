<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Search-level SSE feed for the workbook. Yields JSON strings; Controller::sse() wraps each
 * in `data: ...\n\n`. Same conventions as RunEventStream: the events cursor's "seen nothing"
 * sentinel is -1 (seqs are 0-based), it polls every $sleepUs, gives up after $maxPolls, and
 * the final yield is always a done frame.
 *
 * Frames, typed by `kind`:
 *   {"kind":"state","status":..,"html":<_state partial>,"count":..,"complete":..,"credits":..}
 *       first poll, then whenever the state changes
 *   {"kind":"rows","rows":[{id,cells,complete,source_url,source_host,state,reason,sources,cell_sources}]}
 *       rows past the client's row-count cursor, in arrival order (cut rows count too),
 *       with `rev`, the client's new rev cursor, and `count`, its new row-count cursor (rows
 *       a merge removed count as well, so it can exceed what the client added)
 *   {"kind":"row_updates","rows":[...same shape...],"rev":..}
 *       rows the client already has (inside its count cursor) that were updated in place
 *       since its rev cursor (row rev > rev_after); `rev` is the new cursor. Updates never
 *       add or remove rows, so the count cursor is unchanged. The client applies an update
 *       only to a row it shows on its current sheet with a matching state: a row whose mark
 *       moved it to the other sheet (Results vs Cut), or whose "Why?" reason box is open, is
 *       skipped and shows its update after the next reload
 *   {"kind":"rows_removed","ids":[..],"into":{id: kept id},"rev":..}
 *       rows the client already has that a merge folded into another row (`into`) since its
 *       rev cursor: the client drops them. The kept row comes as a row update. The count
 *       cursor is unchanged: a removed row keeps its place in the arrival order
 *   {"kind":"activity","text":..,"ts":..,"run":..,"seq":..,"log":{key,run,seq,ts,kind,msg,credits,err}}
 *       run events of this search's current pass only; `log` is the line as the Log shows it (spec 2.4): its run's
 *       id (key) and number on screen (run), its seq, time, "stage.type", the message as the page may show it
 *       (LogRedactor, the same as the Log tab, at most 4,000 characters), credits and whether it is an error
 *   {"kind":"run_rows","run":..,"rows":..}
 *       the run going on and its new rows as the table has them (ResultRows: its own rows, none cut or waiting for a check),
 *       on the first poll and whenever they change: its block in the command center says them ("4 new rows so far")
 *   {"kind":"log","log":{key,run:null,seq,...}}
 *       a planning step (PlanningLog), for the Log's "Planning" lines while the search plans: those after
 *       $planAfter (null: from now on, no backlog)
 *   {"kind":"reload"}
 *       the client must re-render from the page; the stream ends. Sent when fewer rows exist
 *       than the client's cursor (the dataset's rows were cleared), or when the dataset's
 *       columns are no longer the ones the page's header shows ($columnsSig, Workbook::headSig:
 *       the planner wrote a new search's columns, a pass added the request's own, a column was
 *       added, removed, hidden or shown elsewhere). Rows are built from the dataset's columns as
 *       they are now, so streaming them under the page's old header would put values under the
 *       wrong names or under none at all
 *   ":keep-alive"  (KEEPALIVE, not JSON) sent as an SSE comment line (Production\EventStream) when
 *       nothing was sent for PING_SECONDS: proxies in front (Cloudflare cuts a connection silent
 *       for about 100 s) keep it open, and PHP notices a closed client
 *   {"kind":"done","status":..}
 *       the search is no longer planning/running, or $maxPolls ran out (status still
 *       active: the client reconnects with its cursors)
 */
final class SearchStream
{
    /** The longest message a live Log line carries (spec 2.4). */
    public const LOG_MAX = 4000;

    /**
     * A Log line as the Log tab shows it: $e's message already made safe for the viewer (Workbook::snapshot's
     * LogRedactor), its run's id and number on screen (null: planning).
     *
     * @param array<string,mixed> $e RunEvent::toArray()
     * @return array{key:string, run:?int, seq:int, ts:string, kind:string, msg:string, credits:float, err:bool}
     */
    public static function logLine(array $e, string $key, ?int $run): array
    {
        return ['key' => $key, 'run' => $run, 'seq' => (int) ($e['seq'] ?? 0), 'ts' => (string) ($e['ts'] ?? ''),
            'kind' => trim(($e['stage'] ?? '') . '.' . ($e['type'] ?? ''), '.'), 'msg' => mb_substr(trim((string) ($e['message'] ?? '')), 0, self::LOG_MAX),
            'credits' => (float) ($e['credits'] ?? 0), 'err' => ($e['type'] ?? '') === 'error'];
    }

    /** The keep-alive chunk: a comment line on the wire, ignored by the browser. */
    public const KEEPALIVE = ':keep-alive';
    /** At most this many seconds pass without a frame while the stream is open. */
    public const PING_SECONDS = 15;

    /**
     * @param int      $rowsAfter    rows the client already has (count, cut rows included)
     * @param int      $eventsAfter  last event seq the client saw in $eventsRun (-1 = none)
     * @param ?string  $eventsRun    pass the cursor belongs to; another pass resets it to -1
     * @param callable(array):string $renderState  renders the `_state` partial from Workbook::state()
     * @param ?int     $revAfter     the row rev (RunService::rowRev) the client's rows reflect (null = now:
     *                               no backlog of updates)
     * @param ?\Closure():float $clock now, in seconds (tests); null: microtime
     * @param ?string  $columnsSig   the columns the page's header shows (Workbook::headSig, its tr.letters
     *                               data-sig); null: not checked (a client that does not say)
     */
    public static function frames(
        RunService $svc,
        string $datasetId,
        int $rowsAfter,
        int $eventsAfter,
        ?string $eventsRun,
        callable $renderState,
        int $maxPolls,
        int $sleepUs,
        ?int $revAfter = null,
        ?\Closure $clock = null,
        ?string $columnsSig = null,
        ?int $planAfter = null,
    ): \Generator {
        $clock ??= static fn(): float => Clock::micro();
        $wb = new Workbook($svc);
        $rowsAfter = max(0, $rowsAfter);
        $signature = null;
        $status = '';
        $lastSent = $clock();
        $runRows = null;   // [the run going on, its new rows] as last sent (run_rows)

        for ($polls = 0; $polls < $maxPolls; $polls++) {
            try {
                $snap = $wb->snapshot($datasetId);
            } catch (\Throwable $e) {
                if (!$svc->datasetExists($datasetId)) {
                    yield self::json(['kind' => 'done', 'status' => 'stopped']);   // deleted meanwhile
                    return;
                }
                // A transient bad read (a record caught mid-write, a malformed state): log it and
                // treat this poll as "no change" — the next poll reads it again.
                error_log('SJ search stream read failed for ' . $datasetId . ': ' . $e::class . ': ' . $e->getMessage());
                if ($sleepUs > 0) { usleep($sleepUs); }
                continue;
            }
            $sent = 0;

            // The row cursor is a COUNT into the arrival-ordered list (Workbook::rows, cut rows
            // included, and the rows a merge removed, which keep their place as tombstones). It
            // only works because nothing leaves that list one by one: marking keep/cut updates
            // rows in place, and a merge leaves a tombstone. The one bulk delete
            // (RunService::clearRows) shrinks the list, which we answer with a reload.
            $arrived = self::arrivalWithTombstones($snap['rows'], $snap['tombstones'] ?? []);
            // The page's header and the rows below it come from one set of columns: when the
            // dataset's are not the ones the header shows, the page renders both again.
            if (count($arrived) < $rowsAfter || ($columnsSig !== null && Workbook::headSig($snap['dataset']) !== $columnsSig)) {
                yield self::json(['kind' => 'reload']);
                yield self::json(['kind' => 'done', 'status' => $snap['state']['status']]);
                return;
            }
            $cols = $snap['columns']; $hidden = $snap['hidden']; $showSources = $snap['showSources'];
            $grid = static fn($r) => Workbook::gridRow($r, $cols, $hidden, $showSources);

            // Rows the client already has that changed in place since its rev cursor, and those a
            // merge removed since then. The cursor then moves to the row rev read before these
            // rows, never past a write this snapshot may have missed (the repository writes the
            // row before the counter).
            $revAfter ??= $snap['rev'];
            $have = array_slice($arrived, 0, $rowsAfter);
            $updated = array_values(array_filter($have, static fn($e): bool => $e instanceof DatasetRow && $e->rev > $revAfter));
            if ($updated !== []) {
                yield self::json(['kind' => 'row_updates', 'rows' => array_map($grid, $updated), 'rev' => max($revAfter, $snap['rev'])]);
                $sent++;
            }
            $removed = [];
            foreach ($have as $e) {
                if (is_array($e) && $e['rev'] > $revAfter) { $removed[$e['id']] = $e['merged_into']; }
            }
            if ($removed !== []) {
                yield self::json(['kind' => 'rows_removed', 'ids' => array_keys($removed), 'into' => $removed, 'rev' => max($revAfter, $snap['rev'])]);
                $sent++;
            }
            $revAfter = max($revAfter, $snap['rev']);

            $past = array_slice($arrived, $rowsAfter);
            if ($past !== []) {
                $new = array_values(array_filter($past, static fn($e): bool => $e instanceof DatasetRow));
                $rowsAfter += count($past);
                if ($new !== []) {
                    yield self::json(['kind' => 'rows', 'rows' => array_map($grid, $new), 'rev' => $revAfter, 'count' => $rowsAfter]);
                    $sent++;
                }
            }

            $pass = $snap['pass'];
            // The run going on: its new rows as the table has them (ResultRows), when they change (its block's "N new rows so far").
            if ($pass !== null && in_array($pass->status->value, ['running', 'queued'], true)) {
                $found = 0;
                foreach ($snap['rows'] as $r) { if ($r->cycle === $pass->cycle && ResultRows::is($r)) { $found++; } }
                if ($runRows !== [$pass->id, $found]) {
                    $runRows = [$pass->id, $found];
                    yield self::json(['kind' => 'run_rows', 'run' => $pass->id, 'rows' => $found]);
                    $sent++;
                }
            }
            if ($pass !== null) {
                if ($eventsRun !== null && $eventsRun !== $pass->id) { $eventsAfter = -1; }
                $eventsRun = $pass->id;
                foreach ($snap['events'] as $e) {
                    if ($e['seq'] <= $eventsAfter) { continue; }
                    yield self::json(['kind' => 'activity', 'text' => ($e['type'] ?? '') === 'notice' ? SearchCopy::notice((string) $e['message']) : (string) $e['message'], 'ts' => (string) $e['ts'],
                        'run' => $pass->id, 'seq' => $e['seq'], 'log' => self::logLine($e, $pass->id, $pass->cycle)]
                        + (\App\Lib\Harvester\Campaign\StepStarted::isStarted($e) ? ['started' => true] : [])
                        + ['now' => gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now())]);   // the server's clock, for a step's time going (sj.js)
                    $eventsAfter = $e['seq'];
                    $sent++;
                }
            }

            // Planning's steps, for the Log (no run yet while it plans): those past the client's planning cursor.
            try {
                $planning = $svc->runEvents(PlanningLog::runId($datasetId), $planAfter === null ? 0 : $planAfter + 1);
                if ($planAfter === null) {
                    $planAfter = $planning === [] ? -1 : max(array_map(static fn($e): int => $e->seq, $planning));
                } else {
                    foreach ($planning as $e) {
                        $a = $e->toArray();
                        yield self::json(['kind' => 'log', 'log' => self::logLine($a, PlanningLog::runId($datasetId), null)]);
                        $planAfter = max($planAfter, $e->seq);
                        $sent++;
                    }
                }
            } catch (\Throwable $e) {
                error_log('SJ search stream planning log for ' . $datasetId . ': ' . $e->getMessage());
            }

            $state = $snap['state'];
            $status = $state['status'];
            if ($state['signature'] !== $signature) {
                $signature = $state['signature'];
                yield self::json(['kind' => 'state', 'status' => $status, 'html' => $renderState($state),
                    'count' => $state['count'], 'complete' => $state['complete'], 'credits' => $state['credits']]);
                $sent++;
            }

            if (!$state['active']) {
                yield self::json(['kind' => 'done', 'status' => $status]);
                return;
            }

            // Time, not polls: a slow read must not stretch the silence past what a proxy allows.
            $now = $clock();
            if ($sent > 0) {
                $lastSent = $now;
            } elseif ($now - $lastSent >= self::PING_SECONDS) {
                $lastSent = $now;
                yield self::KEEPALIVE;
            }
            if ($sleepUs > 0) { usleep($sleepUs); }
        }

        yield self::json(['kind' => 'done', 'status' => $status]);
    }

    /**
     * The rows and the tombstones (rows a merge removed) in arrival order, (cycle, id): a row as
     * itself, a tombstone as {id, merged_into, rev}.
     *
     * @param list<DatasetRow> $rows
     * @param array<string, array{merged_into:string, rev:int, cycle:int}> $tombstones
     * @return list<DatasetRow|array{id:string, merged_into:string, rev:int}>
     */
    private static function arrivalWithTombstones(array $rows, array $tombstones): array
    {
        if ($tombstones === []) { return $rows; }
        $keyed = array_map(static fn(DatasetRow $r): array => [[$r->cycle, $r->id], $r], $rows);
        foreach ($tombstones as $id => $t) {
            $keyed[] = [[(int) $t['cycle'], (string) $id], ['id' => (string) $id, 'merged_into' => (string) $t['merged_into'], 'rev' => (int) $t['rev']]];
        }
        usort($keyed, static fn(array $a, array $b): int => Workbook::arrivalCompare($a[0][0], $a[0][1], $b[0][0], $b[0][1]));
        return array_column($keyed, 1);
    }

    private static function json(array $frame): string
    {
        return (string) json_encode($frame, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
