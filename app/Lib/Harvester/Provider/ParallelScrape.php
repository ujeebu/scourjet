<?php
namespace App\Lib\Harvester\Provider;

/**
 * A scrape provider that reads several pages side by side (the parked change parallel_reads):
 * each request is a page and the options its one-at-a-time fetch() would be given; at most $max
 * are out at once. Each page read sent reaches $done with its body, or with null and the error it
 * failed with (what the site answered: its caller tells a final 4xx from it, as the one-at-a-time
 * read does, EscalatingScrapeProvider::siteAnswer); a request never sent (the spend guard refused
 * it, its host is paused or cooling down, $stop) gets no answer. False when the provider, or the
 * transport under it, cannot send side by side: nothing was sent.
 */
interface ParallelScrape
{
    /**
     * @param list<array{url: string, opts: array<string, mixed>}> $requests
     * @param callable(int $i, ?string $body, ?string $error): void $done
     * @param ?callable(): bool $stop
     */
    public function fetchEach(array $requests, int $max, callable $done, ?callable $stop = null): bool;
}
