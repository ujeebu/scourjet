<?php
namespace App\Test\Local\Container;

use App\Lib\Local\{Cli, Maintenance, StorageFormat};
use App\Lib\Local\Container\{EnvBridge, Serve, Workers};
use App\Lib\Production\EnvFile;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * What the container does before it serves (Container\Serve) and what it hands PHP-FPM (EnvBridge): the allowlisted
 * environment, read back exactly by EnvFile; the storage checks; the storage format stamp; the maintenance the last stop
 * set (and only that one) turned off; the scheduler's interval; the workers found by their bin folder only; and
 * `scourjet runs:active` for the upgrade's drain.
 */
class ContainerStartTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_container_');
    }

    protected function tearDown(): void
    {
        foreach (['SJ_TEST_BRIDGE_A', 'SJ_TEST_BRIDGE_B', 'SJ_TEST_BRIDGE_C', 'SCOURJET_STORAGE'] as $k) { putenv($k); }
        TestDir::remove($this->dir, 'sj_container_');
    }

    public function test_only_the_allowlisted_names_reach_the_web_workers_and_each_value_reads_back_exactly(): void
    {
        $env = [
            'SCOURJET_HASH_SALT' => 'salt with spaces # and a hash',
            'ANTHROPIC_API_KEY' => '"quoted"',
            'UJEEBU_PROD_KEY' => "it's",
            'SJ_GITHUB_TOKEN' => '',
            'SCOURJET_ENV_FILE' => '/run/scourjet/env',
            'SCOURJET_BROKEN' => "two\nlines",
            'PATH' => '/usr/bin',
            'AWS_SECRET_ACCESS_KEY' => 'never',
            'scourjet_lower' => 'never',
        ];
        $r = EnvBridge::render($env);
        $this->assertSame(['ANTHROPIC_API_KEY', 'SCOURJET_HASH_SALT', 'SJ_GITHUB_TOKEN', 'UJEEBU_PROD_KEY'], $r['names']);
        $this->assertSame(['SCOURJET_BROKEN'], $r['skipped']);
        $this->assertStringNotContainsString('never', $r['text']);
        $this->assertStringNotContainsString('two', $r['text'], 'a skipped value is never written');

        // Written 600 in a 700 folder, and read back by the app's own loader into an environment that lacks them.
        $file = $this->dir . '/run/env';
        EnvBridge::write($file, ['SJ_TEST_BRIDGE_A' => ' padded # value ', 'SJ_TEST_BRIDGE_B' => '"keep the quotes"', 'SJ_TEST_BRIDGE_C' => "it's"]);
        $this->assertSame(0600, fileperms($file) & 0777);
        $this->assertSame(0700, fileperms(dirname($file)) & 0777);
        $this->assertSame(3, EnvFile::load($file, $this->dir . '/elsewhere'));
        $this->assertSame(' padded # value ', getenv('SJ_TEST_BRIDGE_A'));
        $this->assertSame('"keep the quotes"', getenv('SJ_TEST_BRIDGE_B'));
        $this->assertSame("it's", getenv('SJ_TEST_BRIDGE_C'));
    }

    public function test_the_storage_is_made_private_and_an_unwritable_one_is_named_with_its_fix(): void
    {
        $this->assertNull(Serve::storageProblem($this->dir . '/data/storage'));
        $this->assertSame(0700, fileperms($this->dir . '/data/storage') & 0777);
        $this->assertSame(['.', '..'], scandir($this->dir . '/data/storage'), 'the write probe is removed');
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) { $this->markTestSkipped('root writes anywhere'); }
        mkdir($this->dir . '/locked', 0500);
        $p = (string) Serve::storageProblem($this->dir . '/locked');
        $this->assertStringContainsString('is not writable by this container\'s user', $p);
        $this->assertStringContainsString('chown', $p);
        chmod($this->dir . '/locked', 0700);
    }

    public function test_the_storage_format_is_stamped_once_and_a_newer_or_older_one_is_refused(): void
    {
        $f = new StorageFormat($this->dir . '/meta');
        $this->assertNull($f->problem(1000));
        $this->assertSame(['v' => 1, 'format' => StorageFormat::CURRENT, 'since' => 1000], json_decode((string) file_get_contents($this->dir . '/meta/format.json'), true));
        $this->assertSame(0600, fileperms($this->dir . '/meta/format.json') & 0777);
        $this->assertNull($f->problem(2000));
        $this->assertSame(1000, json_decode((string) file_get_contents($this->dir . '/meta/format.json'), true)['since'], 'stamped once');

        file_put_contents($this->dir . '/meta/format.json', json_encode(['v' => 1, 'format' => StorageFormat::CURRENT + 1]));
        $this->assertStringContainsString('written by a newer ScourJet', (string) $f->problem(3000));
        file_put_contents($this->dir . '/meta/format.json', json_encode(['v' => 1, 'format' => StorageFormat::CURRENT - 1]));
        $this->assertStringContainsString('needs migrating', (string) $f->problem(3000));
        file_put_contents($this->dir . '/meta/format.json', '{cut');
        $this->assertStringContainsString('cannot be read', (string) $f->problem(3000));
    }

    public function test_only_the_maintenance_the_last_stop_set_is_turned_off_at_start(): void
    {
        $m = new Maintenance($this->dir . '/meta');
        $this->assertSame('maintenance is off', Serve::clearOwnMaintenance($m, 10));
        $m->set(true, 10, Serve::STOP_NOTE);
        $this->assertStringStartsWith('maintenance off', Serve::clearOwnMaintenance($m, 20));
        $this->assertFalse($m->status()['on']);
        $m->set(true, 30, 'upgrade to 1.0.1');
        $this->assertStringContainsString('upgrade to 1.0.1', Serve::clearOwnMaintenance($m, 40));
        $this->assertTrue($m->status()['on'], 'an upgrade\'s maintenance stays on');
    }

    public function test_the_scheduler_interval(): void
    {
        $this->assertSame(900, Serve::schedulerInterval(''));
        $this->assertSame(900, Serve::schedulerInterval('soon'));
        $this->assertSame(0, Serve::schedulerInterval('0'));
        $this->assertSame(0, Serve::schedulerInterval('off'));
        $this->assertSame(60, Serve::schedulerInterval('5'), 'a minute at least');
        $this->assertSame(3600, Serve::schedulerInterval('3600'));
    }

    public function test_workers_are_found_by_their_bin_folder_and_kind(): void
    {
        $w = new Workers('/app/bin');
        $this->assertSame(Workers::PASS, $w->kindOf("php\0/app/bin/scourjet-run.php\0run_1\0/data/storage\0"));
        $this->assertSame(Workers::RECORD, $w->kindOf("/usr/local/bin/php\0/app/bin/scourjet-run.php\0--record-failure\0run_1\0/data/storage\0worker_error\0"));
        $this->assertSame(Workers::PLAN, $w->kindOf("php\0/app/bin/scourjet-plan.php\0ds_1\0/data/storage\0"));
        $this->assertSame(Workers::PASS_END, $w->kindOf("php\0/app/bin/scourjet-pass-end.php\0run_1\0/data/storage\0"));
        $this->assertNull($w->kindOf("php\0/home/dev/scourjet/bin/scourjet-run.php\0run_1\0"), 'another install\'s worker');
        $this->assertNull($w->kindOf("php\0/app/bin/scourjet-scheduler.php\0/data/storage\0"));
        $this->assertNull($w->kindOf("vim\0/app/bin/scourjet-run.php.bak\0"));

        // In a process table: a live stand-in worker is listed and counted; once it is gone, nothing is.
        mkdir($this->dir . '/bin');
        file_put_contents($this->dir . '/bin/scourjet-run.php', '<?php sleep(30);');
        $p = proc_open([PHP_BINARY, $this->dir . '/bin/scourjet-run.php', 'run_x', $this->dir], [0 => ['file', '/dev/null', 'r']], $pipes);
        try {
            $found = new Workers($this->dir . '/bin');
            for ($i = 0; $i < 50 && $found->alive() === []; $i++) { usleep(20000); }
            $this->assertSame([['pid' => proc_get_status($p)['pid'], 'kind' => Workers::PASS]], $found->alive());
            $this->assertSame(['pass' => 1, 'plan' => 0, 'pass-end' => 0, 'record' => 0], $found->counts());
        } finally {
            proc_terminate($p, 9);
            for ($i = 0; $i < 50 && proc_get_status($p)['running']; $i++) { usleep(20000); }
            proc_close($p);
        }
        $this->assertSame([], (new Workers($this->dir . '/bin'))->alive());
    }

    public function test_runs_active_says_what_runs_for_the_upgrade_drain(): void
    {
        putenv('SCOURJET_STORAGE=' . $this->dir);
        [$code, $out] = $this->cli(['runs:active', '--json']);
        $this->assertSame(0, $code);
        $this->assertSame(['v' => 1, 'passes' => 0, 'planning' => 0, 'pass_ends' => 0], json_decode($out, true));
        [, $text] = $this->cli(['runs:active']);
        $this->assertSame("Nothing is running.\n", $text);
        [, $help] = $this->cli(['help']);
        $this->assertStringContainsString('runs:active', $help);
    }

    /** @return array{0: int, 1: string} */
    private function cli(array $args): array
    {
        $in = fopen('php://memory', 'r');
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        $code = (new Cli($in, $out, $err))->run($args);
        rewind($out);
        return [$code, (string) stream_get_contents($out)];
    }
}
