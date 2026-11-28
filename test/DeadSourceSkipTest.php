<?php

namespace App\Test;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * G2 — dead-source heuristic: once a host is walked and yields nothing, its remaining URLs
 * are skipped for the rest of the run (so bot-walled/timing-out hosts aren't re-fetched
 * once per query).
 */
final class DeadSourceSkipTest extends TestCase
{
    public function test_dead_host_skipped_after_zero_yield_this_run(): void
    {
        // Two queries whose SERP results are two URLs on the SAME wall host.
        $serp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array
            {
                return $query === 'q1'
                    ? [['link' => 'https://wall.test/a']]
                    : [['link' => 'https://wall.test/b']];
            }
        };
        // A reader that always yields nothing; its calls record what it was asked to walk.
        $extractor = new FakePageReader(fn(string $url) => []);

        $disc = new Discoverer($serp, $extractor);
        $rows = $disc->discover(['q1', 'q2']);

        $this->assertSame([], $rows, 'a walled host yields no rows');
        $this->assertSame(
            ['https://wall.test/a'],
            array_column($extractor->calls, 'url'),
            'the wall host is walked once (query 1); query 2 URL on the same host is skipped',
        );
    }

    public function test_productive_host_is_never_marked_dead(): void
    {
        $serp = new class implements SerpProvider {
            public function search(string $query, array $opts = []): array
            {
                return $query === 'q1'
                    ? [['link' => 'https://good.test/a']]
                    : [['link' => 'https://good.test/b']];
            }
        };
        // Yields a row for /a, nothing for /b — but the host already produced, so /b is still walked.
        $extractor = new FakePageReader(fn(string $url) => str_contains($url, '/a') ? [['name' => 'Acme']] : []);

        $disc = new Discoverer($serp, $extractor);
        $disc->discover(['q1', 'q2']);

        // /a is walked (and may paginate); crucially /b is NOT skipped — the host produced rows.
        $this->assertContains('https://good.test/a', array_column($extractor->calls, 'url'));
        $this->assertContains('https://good.test/b', array_column($extractor->calls, 'url'),
            'a host that produced rows is never marked dead, even if a later URL is empty');
    }
}
