<?php
namespace Test\Training;

use App\Lib\Harvester\Campaign\RevealReads;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Reveal\{PremiumRelay, RevealDiscovery, RevealDriver, RevealOptions, RevealPageReader, RevealRecipe, RevealResult, RevealSetup, RevealVocabulary};
use App\Lib\Harvester\Training\{ControlLog, ControlRecords};
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/**
 * The training log in the detail phase's reveals: each reveal fetched logs its controls, joined
 * with what the page's read gave (the wanted field types, never values) and the row's result,
 * under the way it was run (auto, learned, llm); a page a click left is logged navigated_away;
 * a reveal setup without a log writes nothing.
 */
final class ControlOutcomeTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
    ];
    private const HOST = 'dir.test';
    private const WITH_CONTROL = '<html><body><h1>Example</h1><a class="btn viewphone" data-type="call">View Phone</a></body></html>';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj-outcome-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return list<DatasetRow> */
    private static function rows(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = new DatasetRow("r$i", 'ds', 1, ['name' => "Entity $i"], ['source' => 'extract', 'host' => self::HOST, 'url' => 'https://dir.test/list',
                'detail_url' => "https://dir.test/doctor/kind/entity-$i"], [], 50, 'pending', null, "r$i");
        }
        return $out;
    }

    private static function knowledge(): HostKnowledge
    {
        $k = new HostKnowledge(null);
        $k->noteDetailFields(self::HOST, ['phone']);
        $k->noteDetailYield(self::HOST, ['phone' => [6, 0]]);
        return $k;
    }

    /**
     * A driver whose nth reveal shows $phones[n] ('left': the click left the page), each logging
     * the clicked control with its features and one control it left.
     *
     * @param list<?string> $phones
     */
    private static function driver(array $phones): RevealDriver
    {
        return new class($phones) implements RevealDriver {
            private int $n = 0;
            public function __construct(private array $phones) {}
            public function name(): string { return 'custom_js'; }
            public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
            {
                $phone = $this->phones[$this->n++] ?? null;
                $f = ['tag' => 'a', 'role' => '', 'type' => '', 'text' => 'View Phone', 'data' => ['type'], 'dv' => ['type' => 'call'], 'href' => 'none', 'pos' => 'main',
                    'vis' => true, 'form' => false, 'shadow' => 'none', 'near' => 'Entity ' . $this->n . ' View Phone'];
                $log = [['label' => 'View Phone', 'path' => 'a.btn.viewphone', 'kind' => 'contact', 'phrase' => 'view phone', 'decision' => 'clicked',
                    'changed' => $phone !== null && $phone !== 'left', 'f' => $f]];
                $others = [['reason' => 'unmatched', 'path' => 'nav > a', 'f' => ['tag' => 'a', 'text' => 'Home', 'href' => 'same-site', 'pos' => 'nav']]];
                return new RevealResult('<html lang="en"><body><p>' . ($phone ?? 'nothing') . '</p></body></html>', $log, [], 10, 1.0, false, null, true, 'custom_js',
                    $phone === 'left', str_repeat((string) $this->n, 16), $others);
            }
        };
    }

    private function reads(ArrayFillStore $store, HostKnowledge $k, RevealDriver $driver, ?ControlLog $log, ?FakeLlm $llm = null): RevealReads
    {
        $inner = new FakePageReader(static function (string $url, int $n) use (&$inner): array {
            $html = (string) ($inner->calls[$n - 1]['hints']['page_html'] ?? '');
            $phone = preg_match('#<p>([^<]*\d[^<]*)</p>#', $html, $m) ? $m[1] : null;
            return FakePageReader::page([['name' => 'Entity', 'phone' => $phone]], 'html-llm', 'detail');
        });
        $setup = new RevealSetup(new RevealPageReader($inner, $driver, null, static fn(): float => 5.0), RevealVocabulary::installed(),
            $llm === null ? null : new RevealDiscovery($llm, RevealVocabulary::installed()), null, PremiumRelay::installed(), 3, $log);
        return new RevealReads($setup, new DetailPhase(self::SCHEMA, new Frontier('s1'), $k, 5, 0.8), $store, $k, 5, static fn(string $url): array => [self::WITH_CONTROL]);
    }

    /** @return list<array<string,mixed>> */
    private function records(): array
    {
        $out = [];
        foreach (glob($this->dir . '/*.jsonl') ?: [] as $f) {
            foreach (file($f, FILE_IGNORE_NEW_LINES) as $line) {
                $out[] = json_decode($line, true);
            }
        }
        return $out;
    }

    public function test_each_reveal_is_logged_with_what_its_read_gave_and_the_rows_result(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(3), 's1');
        $log = new ControlLog($this->dir, 180, 1 << 20, ControlRecords::installed());
        $this->reads($store, self::knowledge(), self::driver(['+33 1 00 00 00 01', null, '+33 1 00 00 00 03']), $log)->read(self::HOST, null, 25);

        $recs = $this->records();
        $this->assertCount(6, $recs, 'three reveals, two controls each');
        $clicked = array_values(array_filter($recs, static fn(array $r): bool => $r['decision'] === 'clicked'));
        $this->assertSame(['auto', 'learned', 'learned'], array_column($clicked, 'source'), 'the probe auto-detects, then the controls it clicked are a learned recipe');
        $this->assertSame(['field_revealed', 'nothing', 'field_revealed'], array_map(static fn(array $r): string => $r['outcome']['class'], $clicked));
        $this->assertSame(['phone'], $clicked[0]['outcome']['fields'], 'the field type, never the value');
        $this->assertSame(['phone' => 'filled'], $clicked[0]['outcome']['final']);
        $this->assertSame([], $clicked[1]['outcome']['fields']);
        $this->assertSame(['phone' => 'not'], $clicked[1]['outcome']['final']);
        $this->assertSame(substr(hash('sha256', '1111111111111111'), 0, 16), $clicked[0]['run']);
        $this->assertSame(['dir.test', '/doctor/kind/{slug}', 'en', 'custom_js'], [$clicked[0]['host'], $clicked[0]['layout'], $clicked[0]['lang'], $clicked[0]['driver']]);
        $this->assertSame('Xx 0 View Phone', $clicked[0]['control']['near']);

        $left = array_values(array_filter($recs, static fn(array $r): bool => $r['decision'] === 'skipped'));
        $this->assertSame(['unmatched', 'skipped', 'nav'], [$left[0]['reason'], $left[0]['outcome']['class'], $left[0]['control']['pos']]);
        $this->assertSame(['phone'], $left[0]['outcome']['fields'], 'a skipped control carries its page\'s result');

        $line = (string) file_get_contents(glob($this->dir . '/*.jsonl')[0]);
        $this->assertStringNotContainsString('+33', $line);
        $this->assertStringNotContainsString('00 00 01', $line);
    }

    public function test_a_page_a_click_left_and_the_llm_way_are_logged_as_such(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(2), 's1');
        $log = new ControlLog($this->dir, 180, 1 << 20, ControlRecords::installed());
        $llm = (new FakeLlm())->pushExtract(['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'view phone']]]);
        $this->reads($store, self::knowledge(), self::driver(['left', null]), $log, $llm)->read(self::HOST, null, 25);

        $clicked = array_values(array_filter($this->records(), static fn(array $r): bool => $r['decision'] === 'clicked'));
        $this->assertSame(['auto', 'llm'], array_column($clicked, 'source'));
        $this->assertSame('navigated_away', $clicked[0]['outcome']['class']);
        $this->assertTrue($clicked[0]['outcome']['navigated_away']);
        $this->assertSame('nothing', $clicked[1]['outcome']['class']);
    }

    public function test_without_a_log_nothing_is_written(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(1), 's1');
        $this->reads($store, self::knowledge(), self::driver(['+33 1 00 00 00 01']), null)->read(self::HOST, null, 25);
        $this->assertSame('+33 1 00 00 00 01', $store->rows['r1']->fields['phone']);
        $this->assertDirectoryDoesNotExist($this->dir);
    }
}
