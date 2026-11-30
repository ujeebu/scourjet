<?php
namespace App\Lib\Harvester\Http;

/**
 * A transport that sends several GET requests side by side (bin/head-to-head.php reads cited pages so).
 * Requests go out in their order, at most $max in flight at once; each is offered to $gate first,
 * which answers 0.0 to send it now, a number of seconds to ask again later (its turn has not come:
 * the others in flight go on meanwhile), or a negative number to leave it unsent (no answer). Each
 * sent request's outcome reaches $done once, in the order
 * they complete: its response, or the error it failed with. With $stop answering true, nothing
 * more is sent; the requests in flight are waited for and answered. A request never sent gets no
 * answer: its caller reads it later, one at a time, as it always did.
 */
interface ParallelTransport
{
    /**
     * @param list<array{url: string, headers: array<string, string>}> $requests
     * @param callable(int $i): float $gate
     * @param callable(int $i, HttpResponse|\Throwable $outcome): void $done
     * @param ?callable(): bool $stop
     */
    public function getEach(array $requests, int $max, callable $gate, callable $done, ?callable $stop = null): void;
}
