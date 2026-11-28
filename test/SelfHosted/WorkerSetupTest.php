<?php
namespace App\Test\SelfHosted;

use App\Lib\Net\NoNetwork;
use App\Lib\Settings\SettingsStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The self-hosted workers start on any working setup the install's Settings hold, not on two fixed keys: with OpenAI and the
 * built-in fetcher (no Anthropic or Ujeebu key anywhere) the planning and run workers go on to their work; with nothing set
 * they stop at once, saying what is missing in the setup's own words. Real processes, no network.
 */
final class WorkerSetupTest extends TestCase
{
    private const PREFIX = 'sj_worker_setup_';
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = TestDir::make(self::PREFIX);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, self::PREFIX);
    }

    /** @return array{code: int, err: string} */
    private function worker(string $script, string $id): array
    {
        $root = dirname(__DIR__, 2);
        $p = proc_open([PHP_BINARY, $root . '/bin/' . $script, $id, $this->dir], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root,
            NoNetwork::childEnv(['PATH' => (string) getenv('PATH'), 'HOME' => $this->dir, 'TMPDIR' => sys_get_temp_dir()]));
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return ['code' => proc_close($p), 'err' => (string) $err . (string) $out];
    }

    public function test_with_nothing_set_each_worker_stops_saying_what_is_missing(): void
    {
        foreach (['scourjet-plan.php' => '0123456789abcdef', 'scourjet-run.php' => 'fedcba9876543210'] as $script => $id) {
            $r = $this->worker($script, $id);
            $this->assertSame(1, $r['code'], $script . ': ' . $r['err']);
            $this->assertStringContainsString(\App\Lib\Settings\Routing::NEEDS_AI, $r['err'], $script);
            $this->assertStringContainsString('Add a way to read pages', $r['err'], $script);
            $this->assertStringNotContainsString('ANTHROPIC_API_KEY', $r['err'], $script . ': no fixed key asked for');
        }
    }

    public function test_openai_and_the_built_in_fetcher_are_enough_to_start(): void
    {
        (new SettingsStore($this->dir))->save('default', ['llm' => ['mode' => 'hosted', 'provider' => 'OpenAI', 'key' => 'sk-fake-openai-0123456789'],
            'fetch' => ['builtin' => true]]);
        $plan = $this->worker('scourjet-plan.php', '0123456789abcdef');
        $this->assertStringNotContainsString('Choose the AI', $plan['err']);
        $this->assertStringNotContainsString('required env var', $plan['err']);
        $this->assertStringContainsString('dataset 0123456789abcdef: planning failed: Dataset not found', $plan['err'], 'past the key check, to the planning itself (no search by that id)');
        $run = $this->worker('scourjet-run.php', 'fedcba9876543210');
        $this->assertStringNotContainsString('Choose the AI', $run['err']);
        $this->assertStringNotContainsString('required env var', $run['err']);
        $this->assertStringContainsString('run fedcba9876543210 failed', $run['err'], 'past the key check, to the run itself (none by that id)');
    }
}
