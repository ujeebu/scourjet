<?php
namespace Test\Training;

use App\Lib\Harvester\{CostMeter, HarvesterConfig};
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Provider\{Providers, SerpProvider, UjeebuProvider};
use App\Test\Support\FakePageReader;
use App\Lib\Harvester\Reveal\RevealResult;
use App\Lib\Harvester\Service\EngineRunExecutor;
use App\Lib\Harvester\Training\{ControlLog, ControlRecords};
use PHPUnit\Framework\TestCase;

/**
 * The page-control training log: one record per considered control in a fixed schema, nothing
 * personal in it (digits masked, no e-mail or web address, no names, a link only as its kind,
 * the nonce only hashed), one file per day under a size cap, old days pruned, and the config
 * switch.
 */
final class ControlLogTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj-controls-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** A reveal whose controls carry what a page may show: numbers, an e-mail, a web address, a name. */
    public static function reveal(bool $left = false, ?string $barrier = null): RevealResult
    {
        $f = static fn(array $over): array => $over + ['tag' => 'button', 'role' => 'button', 'type' => 'button', 'aria' => '', 'by' => '', 'title' => '',
            'text' => '', 'value' => '', 'data' => [], 'dv' => [], 'href' => 'none', 'pos' => 'main', 'vis' => true, 'form' => false, 'shadow' => 'none', 'near' => ''];
        $log = [
            ['label' => 'Afficher le téléphone', 'path' => 'div.card > button.tel', 'kind' => 'contact', 'phrase' => 'afficher le telephone', 'decision' => 'clicked', 'changed' => true,
                'f' => $f(['text' => 'Afficher le téléphone 06 11 22 33 44', 'aria' => 'Call Jeanne Dupontel at +212 522-334455', 'data' => ['type', 'id'],
                    'dv' => ['type' => 'call', 'id' => '8812'], 'near' => 'Dr Jeanne Dupontel, jeanne.dupontel@mail.example, 05 22 33 44 55, https://cabinet.example/rdv?jour=3 www.cabinet.example/x'])],
            ['label' => 'Voir plus', 'path' => 'form > button', 'kind' => 'expand', 'phrase' => 'voir plus', 'decision' => 'skipped', 'reason' => 'in_form', 'f' => $f(['text' => 'Voir plus', 'form' => true, 'type' => 'submit'])],
            ['label' => 'Se connecter pour voir le numéro', 'path' => 'header > button', 'kind' => 'contact', 'decision' => 'skipped', 'reason' => 'denied',
                'f' => $f(['text' => 'Se connecter pour voir le numéro', 'pos' => 'header'])],
        ];
        if ($barrier !== null) {
            $log[] = ['decision' => 'stopped', 'reason' => $barrier];
        }
        $others = [
            ['reason' => 'unmatched', 'path' => 'nav > a', 'f' => $f(['tag' => 'a', 'role' => 'link', 'text' => 'Partenaire', 'href' => 'offsite', 'pos' => 'nav', 'title' => 'see example.com/p?a=1'])],
            ['reason' => 'max_clicks', 'kind' => 'expand', 'phrase' => 'read more', 'path' => 'main > a', 'f' => $f(['tag' => 'a', 'role' => 'link', 'text' => 'Read more', 'href' => 'fragment', 'vis' => false])],
        ];
        return new RevealResult('<!DOCTYPE html><html lang="fr-MA"><body>…</body></html>', $log, [['url' => 'https://dir.test/api/c', 'status' => 200, 'json' => []]], 5, 1.0,
            false, $barrier, true, 'custom_js', $left, 'a1b2c3d4e5f60718', $others);
    }

    public function test_a_record_per_control_in_the_schema(): void
    {
        $recs = ControlRecords::installed()->build(self::reveal(), 'https://www.dir.test/doctor/dentist/casa/dr-jeanne-dupontel-12345?x=1', 'auto', ['contact', 'expand'],
            ['read' => true, 'fields' => ['phone'], 'final' => ['phone' => 'filled', 'email' => 'not']], strtotime('2026-11-13T10:00:00Z'));

        $this->assertCount(5, $recs, 'three log entries and two controls left');
        $r = $recs[0];
        $this->assertSame(['v', 'ts', 'host', 'layout', 'lang', 'lang_from', 'driver', 'source', 'run', 'kinds', 'replay', 'n', 'i', 'control', 'decision', 'reason', 'outcome'], array_keys($r));
        $this->assertSame('2026-11-13T10:00:00Z', $r['ts']);
        $this->assertSame('dir.test', $r['host']);
        $this->assertSame('/doctor/dentist/casa/{slug}', $r['layout']);
        $this->assertSame(['fr', 'html'], [$r['lang'], $r['lang_from']]);
        $this->assertSame(['custom_js', 'auto', false, 5], [$r['driver'], $r['source'], $r['replay'], $r['n']]);
        $this->assertSame(substr(hash('sha256', 'a1b2c3d4e5f60718'), 0, 16), $r['run']);
        $this->assertSame(['tag', 'role', 'type', 'label', 'data', 'data_values', 'href', 'pos', 'visible', 'in_form', 'shadow', 'near', 'path', 'kind', 'phrase', 'deny'], array_keys($r['control']));
        $this->assertSame(['aria', 'by', 'title', 'text', 'value'], array_keys($r['control']['label']));
        $this->assertSame(['clicked', null], [$r['decision'], $r['reason']]);
        $this->assertSame(['class' => 'field_revealed', 'changed' => true, 'fields' => ['phone'], 'navigated_away' => false, 'barrier' => null, 'page_barrier' => null,
            'captured' => 1, 'final' => ['phone' => 'filled', 'email' => 'not']], $r['outcome']);
        $this->assertSame('afficher le telephone', $r['control']['phrase']);

        $this->assertSame(['skipped', 'in_form', 'skipped'], [$recs[1]['decision'], $recs[1]['reason'], $recs[1]['outcome']['class']]);
        $this->assertTrue($recs[1]['control']['in_form']);
        $this->assertSame('denied:login', $recs[2]['reason'], 'a denied control names its deny category');
        $this->assertSame('login', $recs[2]['control']['deny']);
        $this->assertSame(['unmatched', 'offsite', 'nav'], [$recs[3]['reason'], $recs[3]['control']['href'], $recs[3]['control']['pos']]);
        $this->assertSame(['max_clicks', false, 'fragment'], [$recs[4]['reason'], $recs[4]['control']['visible'], $recs[4]['control']['href']]);
    }

    public function test_nothing_personal_is_kept(): void
    {
        $recs = ControlRecords::installed()->build(self::reveal(), 'https://www.dir.test/doctor/dentist/casa/dr-jeanne-dupontel-12345?token=abc', 'auto', ['contact'],
            ['read' => true, 'fields' => ['phone'], 'final' => ['phone' => 'filled']]);
        $c = $recs[0]['control'];

        $this->assertSame('Afficher le téléphone 00 00 00 00 00', $c['label']['text'], 'digits masked, reveal words kept');
        $this->assertSame('Call Xx Xx at +000 000-000000', $c['label']['aria'], 'names masked, a reveal-vocabulary word kept');
        $this->assertSame('Xx Xx Xx, [email], 00 00 00 00 00, [url] [url]', $c['near']);
        $this->assertSame(['type', 'id'], $c['data']);
        $this->assertSame(['type' => 'call'], (array) $c['data_values'], 'an id value is never kept');
        $this->assertSame('see [url]', $recs[3]['control']['label']['title']);

        $line = json_encode($recs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $values = (string) preg_replace('/"(ts|run|v|n|i|captured)":("[^"]*"|\d+)/', '', $line);
        $this->assertDoesNotMatchRegularExpression('/[1-9]/', $values, 'no digit but 0 outside the record\'s own fields');
        foreach (['@', 'http', 'cabinet.example', 'mail.example', 'Jeanne', 'Dupontel', 'token', 'a1b2c3d4e5f60718', '8812'] as $leak) {
            $this->assertStringNotContainsString($leak, $line, $leak);
        }
    }

    public function test_outcomes_of_a_page_left_a_barrier_and_a_replay(): void
    {
        $page = ['read' => true, 'fields' => [], 'final' => ['phone' => 'not']];
        $left = ControlRecords::installed()->build(self::reveal(left: true), 'https://dir.test/a', 'learned', ['contact'], ['read' => false]);
        $this->assertSame('navigated_away', $left[0]['outcome']['class']);
        $this->assertTrue($left[0]['outcome']['navigated_away']);

        $barrier = ControlRecords::installed()->build(self::reveal(barrier: 'login'), 'https://dir.test/a', 'llm', ['contact'], $page);
        $this->assertSame(['barrier', 'login'], [$barrier[0]['outcome']['class'], $barrier[0]['outcome']['barrier']]);
        $this->assertSame('llm', $barrier[0]['source']);
        $this->assertCount(5, $barrier, 'the stop is no control');

        $replay = ControlRecords::installed()->build(self::reveal(), 'https://dir.test/a', 'auto', ['contact'], null);
        $this->assertSame(['replay', 'replay', true, null, null], [$replay[0]['driver'], $replay[0]['outcome']['class'], $replay[0]['replay'],
            $replay[0]['outcome']['fields'], $replay[0]['outcome']['final']]);

        $unread = ControlRecords::installed()->build(self::reveal(), 'https://dir.test/a', 'auto', ['contact'], ['read' => false]);
        $this->assertSame('unread', $unread[0]['outcome']['class']);
    }

    public function test_one_file_a_day_under_a_cap_and_old_days_pruned(): void
    {
        $now = strtotime('2026-11-13T23:59:00Z');
        $clock = static function () use (&$now): int {
            return $now;
        };
        $rec = ['v' => 1, 'pad' => str_repeat('x', 100)];
        $log = new ControlLog($this->dir, 180, 1000, ControlRecords::installed(), $clock);

        $this->assertSame(3, $log->append([$rec, $rec, $rec]));
        $now += 120;   // the next UTC day
        $this->assertSame(2, $log->append([$rec, $rec]));
        $this->assertSame(3, count(file($this->dir . '/2026-11-13.jsonl')));
        $this->assertSame(2, count(file($this->dir . '/2026-11-14.jsonl')));
        foreach (file($this->dir . '/2026-11-14.jsonl') as $line) {
            $this->assertSame($rec, json_decode($line, true));
        }

        // Past the day's cap, a reveal's records are dropped whole.
        $this->assertSame(0, $log->append(array_fill(0, 7, $rec)));
        $this->assertSame(2, count(file($this->dir . '/2026-11-14.jsonl')));
        $this->assertSame(5, $log->append(array_fill(0, 5, $rec)));
        $this->assertLessThanOrEqual(1000, filesize($this->dir . '/2026-11-14.jsonl'));

        // A day's first write deletes the days past the retention.
        touch($this->dir . '/2026-05-01.jsonl');
        touch($this->dir . '/2026-05-20.jsonl');
        file_put_contents($this->dir . '/notes.txt', 'kept');
        $now = strtotime('2026-11-15T08:00:00Z');
        $this->assertSame(1, $log->append([$rec]));
        $this->assertFileDoesNotExist($this->dir . '/2026-05-01.jsonl');
        $this->assertFileExists($this->dir . '/2026-05-20.jsonl', 'within 180 days');
        $this->assertFileExists($this->dir . '/notes.txt');
        $this->assertFileExists($this->dir . '/2026-11-13.jsonl');
    }

    public function test_a_log_that_cannot_be_written_never_fails_the_reveal(): void
    {
        file_put_contents($this->dir, 'a file where the folder should be');
        $log = new ControlLog($this->dir . '/controls', 180, 1000, ControlRecords::installed());
        $this->assertSame(0, $log->reveal(self::reveal(), 'https://dir.test/a', 'auto', ['contact'], ['read' => true]));
        $this->assertNotNull($log->lastError());
        unlink($this->dir);
    }

    public function test_the_switch_and_where_the_log_goes(): void
    {
        $this->assertTrue(HarvesterConfig::defaults()->trainingLogControls(), 'on by default');
        $this->assertSame(180, HarvesterConfig::defaults()->trainingRetentionDays());
        $this->assertTrue(HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->trainingLogControls(), 'on for this install');
        $this->assertNull(ControlLog::fromConfig(HarvesterConfig::fromArray(['training' => ['log_controls' => false]])));
        $log = ControlLog::fromConfig(HarvesterConfig::fromArray(['training' => ['dir' => $this->dir . '/c/', 'retention_days' => 30]]));
        $this->assertSame($this->dir . '/c', $log->dir());
        $this->assertStringEndsWith('/training/controls', HarvesterConfig::defaults()->trainingControlsDir());

        // Reveals on: the pass's reveal setup logs (unless switched off); reveals off: no setup, nothing logged.
        $ujeebu = new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'q', 'http://gw.test');
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $reader = new FakePageReader(static fn(): array => []);
        $on = HarvesterConfig::fromArray(['reveal' => ['enabled' => true], 'training' => ['dir' => $this->dir]]);
        $this->assertSame($this->dir, EngineRunExecutor::revealSetup($on, new Providers($serp, $ujeebu, $ujeebu), $reader, null, null)->controlLog?->dir());
        $off = HarvesterConfig::fromArray(['reveal' => ['enabled' => true], 'training' => ['log_controls' => false, 'dir' => $this->dir]]);
        $this->assertNull(EngineRunExecutor::revealSetup($off, new Providers($serp, $ujeebu, $ujeebu), $reader, null, null)->controlLog);
        $this->parked([], ['page_reveals']);   // reveals off: reveal.enabled off and page_reveals (on as committed) off
        $this->assertNull(EngineRunExecutor::revealSetup(HarvesterConfig::fromArray(['training' => ['dir' => $this->dir]]), new Providers($serp, $ujeebu, $ujeebu), $reader, null, null));
        $this->assertDirectoryDoesNotExist($this->dir);
    }

    public function test_the_log_is_kept_per_workspace(): void
    {
        $cfg = HarvesterConfig::fromArray(['training' => ['dir' => $this->dir . '/c']]);
        $this->assertSame($this->dir . '/c/ws_0123abcd', ControlLog::fromConfig($cfg, 'ws_0123abcd')->dir());
        $this->assertSame($this->dir . '/c/default', ControlLog::fromConfig($cfg, 'default')->dir());
        $this->assertSame($this->dir . '/c/etcpasswd', ControlLog::fromConfig($cfg, '../../etc/passwd')->dir(), 'never a path out of the log dir');
        $ujeebu = new UjeebuProvider(new ArrayHttpTransport(), new CostMeter(), 'q', 'http://gw.test');
        $serp = new class implements SerpProvider { public function search(string $query, array $opts = []): array { return []; } };
        $on = HarvesterConfig::fromArray(['reveal' => ['enabled' => true], 'training' => ['dir' => $this->dir]]);
        $setup = EngineRunExecutor::revealSetup($on, new Providers($serp, $ujeebu, $ujeebu), new FakePageReader(static fn(): array => []), null, null, workspaceId: 'ws_b');
        $this->assertSame($this->dir . '/ws_b', $setup->controlLog?->dir(), "a pass logs into its dataset's workspace");
    }
}
