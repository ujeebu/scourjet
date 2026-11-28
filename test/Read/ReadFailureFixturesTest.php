<?php
namespace App\Test\Read;

use App\Lib\Engine\Access\ReadError;
use App\Test\Eval\Corpus\ReadFailureFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The page reader's failure handling on the failed reads live runs recorded (test/fixtures/read-failures/failures.json, from
 * the offline corpus: bin/corpus.php --failure-fixtures): each recorded raw answer served to the real reader for every request
 * it makes, with the parked read_retries off and on. Its requests (a retry, a step-up to js or the stronger proxy, a read again
 * with a wait), the error it ends with and how that error is read (its ReadError reason, a fact about the host or not, a
 * passing failure or not) are what they were when the fixtures were exported; and the rules the operator relies on hold.
 * Tested once here, apart from the battery replay (which replays such a page as its recorded failure).
 */
final class ReadFailureFixturesTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function set(): array
    {
        return (array) json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/' . ReadFailureFixtures::FILE), true);
    }

    /** @return list<array<string, mixed>> the fixtures of a kind */
    private static function ofKind(string $kind, ?string $path = null): array
    {
        return array_values(array_filter((array) self::set()['fixtures'], static fn(array $x): bool => $x['kind'] === $kind && ($path === null || $x['path'] === $path)));
    }

    public function test_the_fixtures_cover_the_failures_live_reads_meet(): void
    {
        $kinds = array_count_values(array_column((array) self::set()['fixtures'], 'kind'));
        foreach (['the site answered 403', 'the site answered 404', 'the site answered 402', 'the site did not answer', 'transport error', 'rate limit', 'bot verification page',
            'provider error', 'could not be fetched', 'block page', 'app shell'] as $k) {
            $this->assertArrayHasKey($k, $kinds, "no fixture of kind \"$k\"");
        }
        $this->assertGreaterThanOrEqual(300, (int) self::set()['recorded'], 'the fixtures group every failed read recorded');
    }

    public function test_the_reader_handles_each_recorded_failure_as_it_did_when_exported(): void
    {
        foreach ((array) self::set()['fixtures'] as $x) {
            foreach (['read_retries_off' => false, 'read_retries_on' => true] as $k => $retries) {
                $this->assertSame($x['expect'][$k], ReadFailureFixtures::outcome($x, $retries), "{$x['id']} ({$x['kind']}, {$x['path']}) with $k");
            }
        }
    }

    public function test_a_site_that_refused_the_plain_proxy_is_stepped_up_once_and_read_as_blocked_by_the_host(): void
    {
        foreach ([...self::ofKind('the site answered 403', '/markdown'), ...self::ofKind('bot verification page', '/markdown')] as $x) {
            $o = ReadFailureFixtures::outcome($x, false);
            $this->assertSame(['/markdown', '/markdown proxy_type=advanced'], $o['requests'], $x['id']);
            $this->assertSame([ReadError::BLOCKED, true, false], [$o['reason'], $o['host_fact'], $o['transient']], $x['id']);
        }
    }

    public function test_a_passing_failure_is_read_again_once_only_with_read_retries_on(): void
    {
        foreach ([...self::ofKind('the site did not answer'), ...self::ofKind('transport error'), ...self::ofKind('could not be fetched', '/markdown')] as $x) {
            $off = ReadFailureFixtures::outcome($x, false);
            $on = ReadFailureFixtures::outcome($x, true);
            $this->assertTrue($off['transient'], $x['id']);
            $this->assertCount(1, $off['requests'], $x['id']);
            $this->assertSame([$on['requests'][0], $on['requests'][0]], $on['requests'], "{$x['id']}: once more, with the same options");
        }
    }

    public function test_a_page_that_is_not_there_a_payment_wall_and_a_rate_limit_are_never_read_again(): void
    {
        foreach ([...self::ofKind('the site answered 404'), ...self::ofKind('the site answered 402'), ...self::ofKind('rate limit')] as $x) {
            foreach ([false, true] as $retries) {
                $o = ReadFailureFixtures::outcome($x, $retries);
                $this->assertFalse($o['transient'], $x['id']);
                $this->assertNotNull($o['reason'], $x['id']);
            }
        }
        foreach (self::ofKind('the site answered 404') as $x) { $this->assertSame(ReadError::NOT_FOUND, ReadFailureFixtures::outcome($x, true)['reason'], $x['id']); }
        foreach (self::ofKind('rate limit') as $x) { $this->assertSame(ReadError::RATE_LIMITED, ReadFailureFixtures::outcome($x, true)['reason'], $x['id']); }
    }

    public function test_an_app_shell_is_read_again_with_a_wait_with_read_retries_on_then_fails_as_an_app_shell(): void
    {
        foreach (self::ofKind('app shell') as $x) {
            $this->assertTrue(ReadFailureFixtures::outcome($x, false)['read'], "{$x['id']}: without retries the shell is read as it is");
            $on = ReadFailureFixtures::outcome($x, true);
            $this->assertSame('/markdown', $on['requests'][0], $x['id']);
            $this->assertStringContainsString('js=1', $on['requests'][1] ?? '', $x['id']);
            $this->assertStringContainsString('wait=', $on['requests'][1] ?? '', $x['id']);
            $this->assertSame([ReadError::APP_SHELL, true], [$on['reason'], $on['host_fact']], $x['id']);
        }
    }
}
