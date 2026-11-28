<?php

namespace App\Lib\Harvester\Service;

/**
 * Testable generator that yields SSE data-payload strings for a run's events.
 *
 * Each yielded string is a raw JSON chunk — the caller passes the generator
 * directly to Controller::sse(), which wraps every string in `data: ...\n\n`.
 *
 * Frame shapes:
 *   {"type":"runevent","seq":<int>,"stage":"...","message":"...","credits":<float>,"metrics":{...}}
 *   {"type":"done","status":"complete"|"halted"|"failed"}
 */
final class RunEventStream
{
    /**
     * @param RunService $svc       Fully-built service instance.
     * @param string     $runId     Run to stream.
     * @param int        $sinceSeq  Only events with seq > sinceSeq are yielded.
     * @param int        $maxPolls  Safety cap — stop after this many poll cycles.
     * @param int        $sleepUs   Microseconds to sleep between polls (0 in tests).
     *
     * @return \Generator  Yields JSON strings; the final yield is always the done frame.
     */
    public static function frames(
        RunService $svc,
        string $runId,
        int $sinceSeq,
        int $maxPolls,
        int $sleepUs
    ): \Generator {
        $polls = 0;

        while ($polls < $maxPolls) {
            $polls++;

            $events = $svc->runEvents($runId, $sinceSeq);

            $newEvents = 0;
            foreach ($events as $e) {
                $arr = $e->toArray();
                if ($arr['seq'] <= $sinceSeq) {
                    continue;
                }
                yield json_encode([
                    'type'    => 'runevent',
                    'seq'     => $arr['seq'],
                    'stage'   => $arr['stage'],
                    'message' => $arr['message'],
                    'credits' => $arr['credits'],
                    'metrics' => $arr['metrics'],
                ]);
                $sinceSeq = $arr['seq'];
                $newEvents++;
            }

            // Check if the run has reached a terminal state
            $status = $svc->getRun($runId)->status->value;
            $isTerminal = in_array($status, ['complete', 'halted', 'failed'], true);

            if ($isTerminal && $newEvents === 0) {
                // No more new events and run is done — emit the done frame and stop
                yield json_encode(['type' => 'done', 'status' => $status]);
                return;
            }

            if ($sleepUs > 0) {
                usleep($sleepUs);
            }
        }

        // $maxPolls exhausted (a still-running run that never reached a terminal
        // state within the cap). Emit a best-effort done frame so the contract
        // "the final yield is always a done frame" holds and the client can
        // close + update the status pill instead of hanging.
        $status = $svc->getRun($runId)->status->value;
        yield json_encode(['type' => 'done', 'status' => $status]);
    }
}
