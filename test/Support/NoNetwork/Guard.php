<?php
namespace App\Test\Support\NoNetwork;

use App\Lib\Net\NoNetwork;
use PHPUnit\Event\Code\{Test, TestMethod, ThrowableBuilder};
use PHPUnit\Event\Facade as EventFacade;
use PHPUnit\Framework\AssertionFailedError;

/**
 * The phpunit run's side of the network guard (Extension). start() turns it on for the run and
 * every process a test starts: SJ_NO_NETWORK=1 and its refusal log; PHP_INI_SCAN_DIR naming an
 * ini file whose auto_prepend_file (prepend.php) puts the guard's hooks in place in each child PHP
 * process before its own code; and every proxy variable pointed at a closed local port, so a curl
 * no guard asks (a bare curl_exec, the curl command, a shell script) reaches nothing either.
 *
 * Each refusal, in this process or any child, is a line of the log. When a test ends, the lines
 * since it began fail it (settle()): a refusal the code caught fails its test all the same. A
 * line written after its test ended (a child still running) fails the test running when it is
 * read, naming the test it came from; one read after the last test fails the run.
 */
final class Guard
{
    /** Where every proxy variable points: a closed port on this machine. */
    public const DEAD_PROXY = 'http://127.0.0.1:9';
    /** The hosts no proxy is asked for: this machine. */
    public const LOCAL = 'localhost,127.0.0.1,127.0.0.0/8,::1,.localhost';

    private int $read = 0;
    private int $unreported = 0;
    private string $test = '';

    private function __construct(private readonly string $dir) {}

    public static function start(): self
    {
        $dir = sys_get_temp_dir() . '/sj-no-network-' . getmypid() . '-' . bin2hex(random_bytes(4));
        if (!mkdir($dir . '/php.d', 0777, true)) { throw new \RuntimeException("the network guard cannot make $dir"); }
        file_put_contents($dir . '/php.d/zz-sj-no-network.ini', 'auto_prepend_file=' . __DIR__ . '/prepend.php' . "\n");
        touch($dir . '/refusals.jsonl');
        foreach (self::environment($dir) as $k => $v) { putenv($k . '=' . $v); }
        NoNetwork::install();
        $guard = new self($dir);
        register_shutdown_function(static function () use ($dir): void {
            @unlink($dir . '/php.d/zz-sj-no-network.ini');
            @rmdir($dir . '/php.d');
            @unlink($dir . '/refusals.jsonl');
            @rmdir($dir);
        });
        return $guard;
    }

    /** The guard's environment for the run and its child processes. @return array<string, string> */
    public static function environment(string $dir): array
    {
        $scan = getenv('PHP_INI_SCAN_DIR');
        $env = [
            NoNetwork::ENV => '1',
            NoNetwork::LOG_ENV => $dir . '/refusals.jsonl',
            NoNetwork::ALLOW_ENV => '',
            NoNetwork::TEST_ENV => '',
            // An empty entry first keeps PHP's own scan directory (its extensions); the guard's ini comes after it.
            'PHP_INI_SCAN_DIR' => (is_string($scan) && $scan !== '' ? $scan : '') . PATH_SEPARATOR . $dir . '/php.d',
            'no_proxy' => self::LOCAL,
            'NO_PROXY' => self::LOCAL,
        ];
        foreach (['http_proxy', 'https_proxy', 'ftp_proxy', 'all_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'FTP_PROXY', 'ALL_PROXY'] as $k) { $env[$k] = self::DEAD_PROXY; }
        return $env;
    }

    /** A test is about to run: its name for every refusal, and the hosts it opted into (#[AllowsNetwork]). */
    public function beginTest(Test $test): void
    {
        $this->begin($test->id(), $test instanceof TestMethod ? $test->className() : null, $test instanceof TestMethod ? $test->methodName() : null);
    }

    public function begin(string $name, ?string $class, ?string $method): void
    {
        $this->test = $name;
        $hosts = $class !== null ? AllowsNetwork::hostsFor($class, $method) : [];
        putenv(NoNetwork::TEST_ENV . '=' . $name);
        putenv(NoNetwork::ALLOW_ENV . '=' . implode(',', $hosts));
        $noProxy = implode(',', array_merge([self::LOCAL], $hosts));
        putenv('no_proxy=' . $noProxy);
        putenv('NO_PROXY=' . $noProxy);
    }

    public function end(): void
    {
        $this->begin('', null, null);
    }

    /**
     * The test ended with $outcome (a failure's text; null: passed): the refusals since it began fail it,
     * unless its failure already is one of them (the refusal it did not catch).
     */
    public function settle(Test $test, ?string $outcome): void
    {
        $refusals = $this->unread();
        if ($refusals === []) { return; }
        if ($outcome !== null && str_contains($outcome, 'No network in tests') && count($refusals) === 1 && $refusals[0]['test'] === $test->id()) { return; }
        $text = [count($refusals) === 1 ? 'The test reached out: 1 call refused.' : 'The test reached out: ' . count($refusals) . ' calls refused.'];
        foreach ($refusals as $r) {
            if ($r['test'] !== $test->id()) { $r['test'] = ($r['test'] !== '' ? $r['test'] : 'no test') . ' (seen while ' . $test->id() . ' ran)'; }
            $text[] = NoNetwork::message($r);
        }
        EventFacade::emitter()->testFailed($test, ThrowableBuilder::from(new AssertionFailedError(implode("\n\n", $text))), null);
    }

    /** The run's tests are done: a refusal no test carried is said here, and fails the run (Extension). */
    public function finish(): void
    {
        $refusals = $this->unread();
        if ($refusals === []) { return; }
        $this->unreported += count($refusals);
        fwrite(STDERR, "\n\nNETWORK GUARD: " . count($refusals) . " call(s) refused outside any test that could carry them:\n\n"
            . implode("\n\n", array_map([NoNetwork::class, 'message'], $refusals)) . "\n\n");
    }

    public function unreported(): int
    {
        return $this->unreported;
    }

    /** @return list<array<string, mixed>> the log's lines since the last read */
    private function unread(): array
    {
        $raw = (string) @file_get_contents($this->dir . '/refusals.jsonl', false, null, $this->read);
        $end = strrpos($raw, "\n");
        if ($end === false) { return []; }
        $this->read += $end + 1;
        $out = [];
        foreach (explode("\n", substr($raw, 0, $end)) as $line) {
            $r = json_decode($line, true);
            if (is_array($r)) { $out[] = $r + ['test' => '', 'host' => '', 'url' => '', 'client' => '', 'caller' => '', 'trail' => [], 'process' => '', 'pid' => 0]; }
        }
        return $out;
    }
}
