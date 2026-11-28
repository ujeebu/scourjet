<?php
namespace Test\Net;

use App\Lib\Harvester\Http\CurlHttpTransport;
use App\Lib\Net\NoNetwork;
use PHPUnit\Framework\TestCase;

/** Requests sent side by side (CurlHttpTransport::getEach) pass the network guard one by one, as get() does. */
final class ParallelCurlGuardTest extends TestCase
{
    public function test_the_curl_transport_passes_every_request_sent_side_by_side_through_the_network_guard(): void
    {
        // This test's refusals go to a log of its own (as NoNetworkTest's do), so they do not fail it.
        $dir = sys_get_temp_dir() . '/sj_parallel_guard_' . bin2hex(random_bytes(4));
        mkdir($dir, 0777, true);
        $log = $dir . '/refusals.jsonl';
        $runLog = (string) getenv(NoNetwork::LOG_ENV);
        putenv(NoNetwork::LOG_ENV . '=' . $log);
        $refused = [];
        try {
            (new CurlHttpTransport(5, 2))->getEach([['url' => 'https://example.com/a', 'headers' => []], ['url' => 'https://example.com/b', 'headers' => []]], 2,
                static fn(int $i): float => 0.0, function (int $i, $r) use (&$refused): void { $refused[$i] = $r instanceof \Throwable; });
        } finally {
            putenv(NoNetwork::LOG_ENV . '=' . $runLog);
        }
        $lines = is_file($log) ? file($log, FILE_IGNORE_NEW_LINES) : [];
        @unlink($log);
        @rmdir($dir);
        $this->assertSame([0 => true, 1 => true], $refused, 'no test reaches out: each refused before it leaves');
        $this->assertCount(2, $lines, 'both refused by the guard, named');
    }
}
