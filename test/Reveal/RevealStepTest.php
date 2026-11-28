<?php
namespace Test\Reveal;

use App\Lib\Harvester\Campaign\{CampaignScheduler, DetailReads, PassEvents, PassTally, RevealReads};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\DetailPhase;
use App\Lib\Harvester\Entity\{GapFiller, SchemaFields};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Reveal\{PremiumRelay, RevealDriver, RevealOptions, RevealPageReader, RevealRecipe, RevealResult, RevealSetup, RevealVocabulary};
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/** A step's detail reveals and its single-record reveals share the step's detail limit. */
final class RevealStepTest extends TestCase
{
    private const SCHEMA = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact']];

    public function test_single_record_reveals_get_what_is_left_of_the_step(): void
    {
        $rows = [];
        for ($i = 1; $i <= 2; $i++) {
            $rows[] = new DatasetRow("d$i", 'ds', 1, ['name' => "Entity $i"], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list',
                'detail_url' => "https://dir.test/doctor/kind/entity-$i"], [], 50, 'pending', null, "d$i");
        }
        for ($i = 1; $i <= 3; $i++) {
            $rows[] = new DatasetRow("s$i", 'ds', 1, ['name' => "Practice $i"], ['source' => 'single-page', 'host' => 'dir.test',
                'url' => "https://dir.test/practice/p$i"], [], 50, 'pending', null, "s$i");
        }
        $store = new ArrayFillStore(self::SCHEMA, $rows, 's1');
        $k = new HostKnowledge(null);
        $k->noteDetailFields('dir.test', ['phone']);
        $k->noteDetailYield('dir.test', ['phone' => [6, 0]]);
        $n = 0;
        $driver = new class($n) implements RevealDriver {
            public function __construct(public int $n) {}
            public function name(): string { return 'fake'; }
            public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
            {
                $this->n++;
                return new RevealResult('<html><body><p>+33 1 00 00 00 0' . $this->n . '</p></body></html>',
                    [['label' => 'View Phone', 'path' => 'a.viewphone', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => true]], [], 5, 1.0, false, null, true, 'fake');
            }
        };
        $inner = new FakePageReader(static function (string $url, int $i) use (&$inner): array {
            $html = (string) ($inner->calls[$i - 1]['hints']['page_html'] ?? '');
            return FakePageReader::page([['phone' => preg_match('#<p>([^<]+)</p>#', $html, $m) ? $m[1] : null]], 'html-llm', 'detail');
        });
        $setup = new RevealSetup(new RevealPageReader($inner, $driver), RevealVocabulary::installed(), null, null, PremiumRelay::installed(), 3);
        $phase = new DetailPhase(self::SCHEMA, new Frontier('s1'), $k, 5, 0.8);
        $control = '<html><body><a class="viewphone">View Phone</a></body></html>';
        $reveal = new RevealReads($setup, $phase, $store, $k, 5, static fn(string $u): array => [$control]);
        $meter = new CostMeter();
        $tally = new PassTally(SchemaFields::fields(self::SCHEMA));
        $scheduler = CampaignScheduler::forBudget(['max_credits' => 1000, 'max_iterations' => 5, 'target_rows' => 0], $meter, $tally, null, null, null, null);
        $events = new PassEvents($meter, $tally, $scheduler, 0, null, null);
        $details = new DetailReads($phase, ['max_per_step' => 3, 'max_per_host_pass' => 100], new GapFiller(new FakePageReader([])), $store, $meter,
            $scheduler, $events, $reveal);

        $this->assertSame(2, $details->read('dir.test', null)['pages'], 'the host\'s two detail pages');
        $this->assertSame(1, $details->readSingles('dir.test')['pages'], 'one page left of the step\'s three');
        $this->assertSame(3, $driver->n);
    }
}
