<?php

declare(strict_types=1);

namespace App\Test\Engine\Fill;

use App\Lib\Engine\Fill\ColumnFill;
use App\Lib\Engine\Run\{ActionModel, PlanPriors};
use App\Lib\Harvester\Campaign\{CampaignScheduler, PassEvents, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/** The column fill step: which columns, ranked with the other actions, within its share, stopped once it stops paying. */
final class ColumnFillTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'Organisation', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'Website', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'Languages', 'type' => 'string', 'role' => 'value'],
        ['name' => 'Profile', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'remote_policy', 'type' => 'string', 'role' => 'value'],
    ];
    private const SOURCES = ['item' => ['name' => 'advice centre', 'qualifiers' => ['remote_policy' => 'remote']]];

    private ?string $parked = null;
    private CostMeter $meter;
    /** @var list<string> */
    private array $notices = [];
    private CampaignScheduler $scheduler;
    private PassEvents $events;

    protected function setUp(): void
    {
        $p = getenv('SJ_PARKED_ON');
        $this->parked = $p === false ? null : $p;
        putenv('SJ_PARKED_ON=' . ColumnFill::SWITCH);
        $this->meter = new CostMeter();
        $tally = new PassTally(self::SCHEMA);
        $this->scheduler = CampaignScheduler::forBudget(['max_credits' => 1000, 'max_iterations' => 6, 'target_rows' => 0], $this->meter, $tally, null, null, null, null);
        $this->events = new PassEvents($this->meter, $tally, $this->scheduler, 0, function (array $a): void {
            if (($a['type'] ?? '') === 'notice') { $this->notices[] = (string) ($a['activity'] ?? $a['message'] ?? ''); }
        }, null);
    }

    protected function tearDown(): void
    {
        putenv($this->parked === null ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
    }

    private static function row(string $id, string $site): DatasetRow
    {
        return new DatasetRow($id, 'ds', 1, ['Organisation' => 'Beratung ' . strtoupper($id), 'Website' => $site],
            ['source' => 'maps', 'host' => 'maps.google.com', 'url' => 'https://maps.google.com/?cid=' . $id, 'readable' => false], [], 50, 'pending', null, $id);
    }

    /**
     * Each site's home page links its advice page; the advice page gives the languages when $gives says so; every read costs 5.
     *
     * @param array<string, bool> $gives host => its advice page shows the languages
     */
    private function reader(array $gives): FakePageReader
    {
        return new FakePageReader(function (string $url) use ($gives): array {
            $this->meter->record('ujeebu', 'markdown', 5, 0.0);
            $host = (string) parse_url($url, PHP_URL_HOST);
            $name = 'Beratung ' . strtoupper(explode('.', $host)[0]);
            if (rtrim((string) parse_url($url, PHP_URL_PATH), '/') === '') {
                return ['text' => "# $name\n[Beratung](https://$host/beratung)"] + FakePageReader::page([['Organisation' => $name]], 'markdown-llm', 'detail');
            }
            $langs = ($gives[$host] ?? false) ? ['Languages' => 'Deutsch, Arabisch, Farsi'] : [];
            return ['text' => "$name: Beratung auf " . ($langs['Languages'] ?? 'Anfrage')] + FakePageReader::page([['Organisation' => $name] + $langs], 'markdown-llm', 'detail');
        });
    }

    private function fill(ArrayFillStore $store, FakePageReader $reader): ColumnFill
    {
        $f = ColumnFill::forPass(new GapFiller($reader), $store, self::SOURCES, 1000.0, $this->meter, $this->scheduler, $this->events);
        $this->assertNotNull($f);
        $f->begin([]);
        return $f;
    }

    public function test_off_there_is_no_column_fill(): void
    {
        putenv('SJ_PARKED_ON');
        $this->assertNull(ColumnFill::forPass(new GapFiller(new FakePageReader()), new ArrayFillStore(self::SCHEMA, []), [], 1000.0, $this->meter, $this->scheduler, $this->events));
    }

    public function test_the_required_columns_are_those_shown_less_the_name_the_items_qualifiers_and_links_that_are_no_website(): void
    {
        $f = $this->fill(new ArrayFillStore(self::SCHEMA, []), new FakePageReader());
        $this->assertSame(['Website', 'Languages'], $f->columns(), 'a website is read on an entry\'s own page known; a profile link is that page');
        $g = ColumnFill::forPass(new GapFiller(new FakePageReader()), new ArrayFillStore(self::SCHEMA, []), self::SOURCES, 1000.0, $this->meter, $this->scheduler, $this->events);
        $g->begin(['Languages']);
        $this->assertSame(['Website'], $g->columns(), 'a column the person hid is not filled');
    }

    public function test_once_discovery_is_over_the_rows_are_filled_from_their_own_sites_and_it_is_said(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('a', 'https://a.test/'), self::row('b', 'https://b.test/')]);
        $f = $this->fill($store, $this->reader(['a.test' => true, 'b.test' => true]));
        $f->closing();

        $this->assertSame('Deutsch, Arabisch, Farsi', $store->rows['a']->fields['Languages']);
        $this->assertSame('Deutsch, Arabisch, Farsi', $store->rows['b']->fields['Languages']);
        $t = $f->trace();
        $this->assertSame(4, $t['columns']['Languages']['pages']);
        $this->assertSame(2, $t['columns']['Languages']['filled']);
        $this->assertEquals(20.0, $t['credits']);
        $this->assertSame(['site' => ['reads' => 2, 'filled' => 0, 'unread' => 0], 'page:services' => ['reads' => 2, 'filled' => 2, 'unread' => 0]], $t['columns']['Languages']['sources']);
        $this->assertContains('Filled empty columns from the entries\' own pages: Languages on 2 rows (4 pages), 20 credits', $this->notices);
    }

    public function test_a_column_whose_pages_stop_filling_it_is_left(): void
    {
        $rows = [];
        foreach (range('a', 'h') as $id) { $rows[] = self::row($id, "https://$id.test/"); }
        $store = new ArrayFillStore(self::SCHEMA, $rows);
        $reader = $this->reader([]);
        $f = $this->fill($store, $reader);
        $f->closing();

        $this->assertSame(6, $f->trace()['columns']['Languages']['pages'], 'six pages in a row gave nothing');
        $this->assertSame('zero_streak', $f->trace()['columns']['Languages']['stopped']);
        $this->assertContains('Stopped filling Languages from the entries\' own pages: its last 6 pages read for it filled nothing', $this->notices);
        $this->assertCount(6, $reader->calls, 'no row after is read for it');
    }

    public function test_while_discovery_runs_a_column_is_explored_then_read_only_while_it_pays_against_the_best_other_action(): void
    {
        $rows = [];
        foreach (range('a', 'h') as $id) { $rows[] = self::row($id, "https://$id.test/"); }
        $store = new ArrayFillStore(self::SCHEMA, $rows);
        $reader = $this->reader([]);
        $f = $this->fill($store, $reader);
        $frontier = new Frontier();
        $frontier->add(Cursor::forInput(new DiscoveryInput('query', 'advice centres')));   // a web search waits: its prior rate is the bar
        $model = new ActionModel(new PlanPriors());
        $f->round($model, $frontier, static fn(Cursor $c): bool => true, 10);

        $this->assertSame(4, $f->trace()['columns']['Languages']['pages'], 'explored on its first pages, then it waits behind the search');
        $this->assertNull($f->trace()['columns']['Languages']['stopped'], 'waiting is not stopped: once discovery is over it is read on');
        $this->assertLessThan(0.07, $f->rate('Languages'));
    }

    public function test_with_page_reveals_a_page_that_hides_the_column_behind_a_control_is_revealed_once_and_read_for_it(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('a', 'https://a.test/')]);
        // The advice page shows "read more" and no languages; revealed, it shows them.
        $plain = new FakePageReader(function (string $url): array {
            $this->meter->record('ujeebu', 'markdown', 5, 0.0);
            if (str_ends_with($url, '/beratung')) {
                return ['text' => 'Beratung A', 'html' => '<html><body><h1>Beratung A</h1><button>Read more</button></body></html>']
                    + FakePageReader::page([['Organisation' => 'Beratung A']], 'markdown-llm', 'detail');
            }
            return ['text' => "# Beratung A\n[Beratung](https://a.test/beratung)"] + FakePageReader::page([['Organisation' => 'Beratung A']], 'markdown-llm', 'detail');
        });
        $revealed = [];
        $driver = new class($revealed, $this->meter) implements \App\Lib\Harvester\Reveal\RevealDriver {
            public function __construct(public array &$urls, private \App\Lib\Harvester\CostMeter $meter) {}
            public function name(): string { return 'fake'; }
            public function reveal(string $url, ?\App\Lib\Harvester\Reveal\RevealRecipe $recipe, \App\Lib\Harvester\Reveal\RevealOptions $options): \App\Lib\Harvester\Reveal\RevealResult
            {
                $this->urls[] = [$url, $options->kinds];
                $this->meter->record('ujeebu', 'scrape', 5, 0.0);
                return new \App\Lib\Harvester\Reveal\RevealResult('<html><body><h1>Beratung A</h1><p>Beratung auf Deutsch, Arabisch, Farsi</p></body></html>',
                    [['label' => 'Read more', 'decision' => 'clicked', 'changed' => true]], [], 5, 1.0, false, null, true, 'fake');
            }
        };
        $inner = new FakePageReader(static fn(string $url): array => ['html' => '<p>Beratung auf Deutsch, Arabisch, Farsi</p>', 'text' => 'Beratung A: Beratung auf Deutsch, Arabisch, Farsi']
            + FakePageReader::page([['Organisation' => 'Beratung A', 'Languages' => 'Deutsch, Arabisch, Farsi']], 'html-llm', 'detail'));
        $vocab = \App\Lib\Harvester\Reveal\RevealVocabulary::installed();
        $setup = new \App\Lib\Harvester\Reveal\RevealSetup(new \App\Lib\Harvester\Reveal\RevealPageReader($inner, $driver, $this->meter, static fn(): float => 5.0), $vocab);
        $f = ColumnFill::forPass(new GapFiller($plain), $store, self::SOURCES, 1000.0, $this->meter, $this->scheduler, $this->events, $setup);
        $f->begin([]);
        $f->closing();

        $this->assertSame([['https://a.test/beratung', ['expand']]], $driver->urls, 'revealed once, for the controls of its column\'s kind');
        $this->assertSame('Deutsch, Arabisch, Farsi', $store->rows['a']->fields['Languages']);
        $this->assertSame(['pages' => 1, 'filled' => 1, 'credits' => 5.0], $f->trace()['reveals']);
        $this->assertSame(['reads' => 1, 'filled' => 1, 'unread' => 0], $f->trace()['columns']['Languages']['sources']['reveal']);
    }

    public function test_it_spends_no_more_than_its_share_of_the_pass_while_discovery_runs(): void
    {
        $rows = [];
        foreach (range('a', 'z') as $id) { $rows[] = self::row($id, "https://$id.test/"); }
        $store = new ArrayFillStore(self::SCHEMA, $rows);
        $gives = array_fill_keys(array_map(static fn(string $id): string => "$id.test", range('a', 'z')), true);
        $f = ColumnFill::forPass(new GapFiller($this->reader($gives)), $store, self::SOURCES, 100.0, $this->meter, $this->scheduler, $this->events);
        $f->begin([]);
        $f->round(new ActionModel(new PlanPriors()), new Frontier(), static fn(Cursor $c): bool => true, 1000);

        $this->assertEquals(20.0, $f->trace()['credits'], 'a fifth of the pass\'s 100 credits');
        $this->assertSame(2, $f->trace()['columns']['Languages']['filled']);
    }
}
