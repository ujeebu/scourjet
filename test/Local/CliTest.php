<?php
namespace App\Test\Local;

use App\Lib\Local\{Cli, DemoSearch, Maintenance, SessionList, SetupState};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * `bin/scourjet`, the commands the installer and the container call: stable exit codes, versioned JSON on stdout with
 * --json, messages on stderr, and the setup state's rules (no link once set up, no password before).
 */
class CliTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_cli_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        putenv('SCOURJET_PORT=18095');
        putenv('SCOURJET_PUBLIC_URL');
    }

    protected function tearDown(): void
    {
        putenv('SCOURJET_STORAGE');
        putenv('SCOURJET_PORT');
        putenv('SCOURJET_PUBLIC_URL');
        TestDir::remove($this->dir, 'sj_cli_');
    }

    /** @return array{0: int, 1: string, 2: string} [exit code, stdout, stderr] */
    private function cli(array $args, string $stdin = ''): array
    {
        $in = fopen('php://memory', 'w+');
        fwrite($in, $stdin);
        rewind($in);
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new Cli($in, $out, $err))->run($args);
        rewind($out);
        rewind($err);
        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function test_env_init_prints_a_fresh_env_and_touches_no_storage(): void
    {
        [$code, $out] = $this->cli(['env:init']);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('/^SCOURJET_MODE=production$/m', $out);
        $this->assertMatchesRegularExpression('/^SCOURJET_HASH_SALT=[A-Za-z0-9_-]{48}$/m', $out);
        $this->assertMatchesRegularExpression('/^SCOURJET_APP_KEY=[a-f0-9]{64}$/m', $out);
        $this->assertNotSame($out, $this->cli(['env:init'])[1], 'new secrets each time');
        $this->assertSame(['.', '..'], scandir($this->dir));
        [, $json] = $this->cli(['env:init', '--json']);
        $this->assertSame(1, json_decode($json, true)['v']);
    }

    public function test_setup_token_prints_the_link_with_the_code_in_the_fragment(): void
    {
        [$code, $out] = $this->cli(['setup:token']);
        $this->assertSame(0, $code);
        $this->assertMatchesRegularExpression('#http://localhost:18095/setup\#t=sjs_[A-Za-z0-9_-]{43}#', $out);
        $this->assertStringContainsString('within 60 minutes', $out);
        putenv('SCOURJET_PUBLIC_URL=https://app.example.com');
        [, $json] = $this->cli(['setup:token', '--json']);
        $j = json_decode($json, true);
        $this->assertSame(1, $j['v']);
        $this->assertStringStartsWith('https://app.example.com/setup#t=sjs_', $j['url']);
        $this->assertStringEndsWith($j['token'], $j['url']);
        $this->assertTrue(SetupState::app()->redeem($j['token'], \App\Lib\Clock::now())['ok'], 'the newest link works');
        [, $st] = $this->cli(['setup:status', '--json']);
        $this->assertSame('in-progress', json_decode($st, true)['state']);
    }

    public function test_once_set_up_no_link_is_made_and_the_password_can_be_reset(): void
    {
        [$code, , $err] = $this->cli(['password'], "a new password\n");
        $this->assertSame(Cli::REFUSED, $code, 'no password before setup: the link does that');
        $this->assertStringContainsString('Setup is not finished', $err);

        $s = SetupState::app();
        $r = $s->redeem($s->mint(\App\Lib\Clock::now()), \App\Lib\Clock::now());
        $s->complete($r['sid'], 'the first password', \App\Lib\Clock::now());
        SessionList::app()->add(str_repeat('a', 32), \App\Lib\Clock::now() + 3600, \App\Lib\Clock::now());

        [$code, $out, $err] = $this->cli(['setup:token', '--json']);
        $this->assertSame(Cli::REFUSED, $code);
        $this->assertStringContainsString('scourjet password', $err);
        $this->assertSame(Cli::REFUSED, json_decode($out, true)['code']);

        $this->assertSame(Cli::USAGE, $this->cli(['password'], "short\n")[0]);
        $this->assertTrue($s->verifyPassword('the first password'), 'a refused password changes nothing');
        [$code, $out] = $this->cli(['password', '--json'], "the second password\n");
        $this->assertSame(0, $code);
        $this->assertSame(['v' => 1, 'changed' => true, 'sessions_ended' => 1], json_decode($out, true));
        $this->assertTrue($s->verifyPassword('the second password'));
        $this->assertFalse(SessionList::app()->has(str_repeat('a', 32), \App\Lib\Clock::now()), 'every browser signed out');
        $this->assertSame('initialized', json_decode($this->cli(['setup:status', '--json'])[1], true)['state']);
    }

    public function test_logout_all_and_maintenance(): void
    {
        SessionList::app()->add(str_repeat('b', 32), \App\Lib\Clock::now() + 3600, \App\Lib\Clock::now());
        $this->assertSame(['v' => 1, 'sessions_ended' => 1], json_decode($this->cli(['logout-all', '--json'])[1], true));
        $this->assertSame(0, $this->cli(['maintenance', 'on', '--note=upgrade'])[0]);
        $this->assertTrue((new Maintenance($this->dir . '/meta'))->isOn());
        $st = json_decode($this->cli(['maintenance', 'status', '--json'])[1], true);
        $this->assertTrue($st['on']);
        $this->assertSame('upgrade', $st['note']);
        $this->cli(['maintenance', 'off']);
        $this->assertFalse((new Maintenance($this->dir . '/meta'))->isOn());
        $this->assertSame(Cli::USAGE, $this->cli(['maintenance', 'sideways'])[0]);
    }

    public function test_demo_import_is_once_and_unknown_commands_are_usage_errors(): void
    {
        $first = json_decode($this->cli(['demo:import', '--json'])[1], true);
        $this->assertTrue($first['imported']);
        $this->assertSame($first['dataset'], (new DemoSearch($this->dir))->datasetId());
        $this->assertFalse(json_decode($this->cli(['demo:import', '--json'])[1], true)['imported']);
        $this->assertSame(Cli::USAGE, $this->cli(['frobnicate'])[0]);
        $this->assertSame(Cli::USAGE, $this->cli([])[0]);
        [$code, $out] = $this->cli(['help']);
        $this->assertSame(0, $code);
        foreach (['env:init', 'setup:token', 'setup:status', 'password', 'logout-all', 'maintenance', 'runs:reconcile', 'demo:import'] as $c) {
            $this->assertStringContainsString($c, $out);
        }
    }

    public function test_the_script_runs_as_the_installer_calls_it(): void
    {
        $root = dirname(__DIR__, 2);
        $p = proc_open([PHP_BINARY, $root . '/bin/scourjet', 'setup:status', '--json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
            \App\Lib\Net\NoNetwork::childEnv(['SCOURJET_STORAGE' => $this->dir, 'PATH' => (string) getenv('PATH')]));
        $out = stream_get_contents($pipes[1]);
        $code = proc_close($p);
        $this->assertSame(0, $code);
        $this->assertSame(['v' => 1, 'state' => 'uninitialized', 'token' => null, 'setup_session' => false], json_decode((string) $out, true));
    }
}
