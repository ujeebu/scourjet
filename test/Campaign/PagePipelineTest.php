<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PagePipeline, PassEvents, PassTally};
use App\Lib\Harvester\{CostMeter, JobConfig, RowEnricher, RowNormalizer};
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\Store\InMemoryRowSink;
use App\Lib\Harvester\Validators\ValidatorRegistry;
use PHPUnit\Framework\TestCase;

/** One page's candidates through the pipeline: what is saved and what the search's activity says of the rest. Fixtures are made up. */
final class PagePipelineTest extends TestCase
{
    /** @var list<array<string,mixed>> */
    private array $events = [];
    private object $sink;

    private function pipeline(?array $schema = null, array $sources = [], ?FakeLlm $judge = null): PagePipeline
    {
        $config = JobConfig::fromArray([
            'objective' => 'Find records',
            'sources' => $sources,
            'schema' => $schema ?? [
                ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'code', 'type' => 'string', 'required' => true, 'role' => 'identity'],
                ['name' => 'note', 'type' => 'string'],
            ],
            'dedup_key' => ['label'],
            'budget' => ['max_credits' => 1000, 'max_iterations' => 2, 'target_rows' => 0],
        ]);
        $meter = new CostMeter();
        $tally = new PassTally($config->schema());
        $scheduler = CampaignScheduler::forBudget($config->budget(), $meter, $tally, null, null, static fn(): bool => false, null);
        $events = new PassEvents($meter, $tally, $scheduler, 0, function (array $a): void { $this->events[] = $a; }, null);
        $this->sink = new class implements \App\Lib\Harvester\Store\RowSink {
            /** @var array<string, \App\Lib\Harvester\Row> */
            public array $rows = [];
            private InMemoryRowSink $inner;
            public function __construct() { $this->inner = new InMemoryRowSink(); }
            public function upsert(\App\Lib\Harvester\Row $row, ?int $runId): string
            {
                $r = $this->inner->upsert($row, $runId);
                if ($r === 'inserted') { $this->rows[(string) ($row->data['label'] ?? $row->data['code'] ?? $row->data['title'] ?? $row->data['retailer'] ?? '')] = $row; }
                return $r;
            }
            public function isExcluded(string $k): bool { return $this->inner->isExcluded($k); }
            public function exists(string $k): bool { return $this->inner->exists($k); }
            public function countForRun(int $r): int { return $this->inner->countForRun($r); }
        };
        $scrape = new class implements ScrapeProvider { public function fetch(string $url, array $opts = []): string { return ''; } };
        return new PagePipeline($config, new RowNormalizer($config, new ValidatorRegistry()), new RowJudge($judge ?? new FakeLlm(), 'm'),
            new RowEnricher($scrape, 'off'), $this->sink, SteeringProfile::empty(), [], $scheduler, $tally, $events, 1);
    }

    private static function cand(array $data): array
    {
        return ['data' => $data, 'provenance' => ['url' => 'https://records.test/list', 'source' => 'serp']];
    }

    public function test_only_the_primary_identity_is_needed_to_store_a_row(): void
    {
        // The other required columns are wanted: a row without them is stored incomplete, for the
        // detail reads and the gap fill to complete, and its gaps show in the coverage.
        $r = $this->pipeline()->process([
            self::cand(['label' => 'Alpha record', 'code' => 'A-1']),
            self::cand(['label' => 'Beta record', 'note' => 'no code shown']),
            self::cand(['code' => 'C-3', 'note' => 'no label']),
        ], ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(2, $r['new']);
        $this->assertSame(['label' => 'Beta record', 'note' => 'no code shown'], $this->sink->rows['Beta record']->data ?? null);
        $this->assertSame(['code'], $this->sink->rows['Beta record']->missingFields, 'shown as incomplete');
        $this->assertContains('1 of 3 rows left out: a required column is empty (label 1)', array_column($this->events, 'activity'));
    }

    public function test_nothing_is_said_when_every_row_is_complete(): void
    {
        $this->pipeline()->process([self::cand(['label' => 'Alpha record', 'code' => 'A-1'])], ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame([], array_values(array_filter(array_column($this->events, 'activity'), static fn(string $a): bool => str_contains($a, 'left out'))));
    }

    public function test_a_date_the_page_does_not_show_as_its_entrys_is_kept_flagged_unverified(): void
    {
        // The page's own date ("Updated 14 Nov 2026") is not an entry's date.
        $pipeline = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'starts', 'type' => 'date'],
        ]);
        $page = '<p>Updated 14 Nov 2026</p>' . str_repeat('<p>Other listings and text.</p>', 60)
            . '<h3>Alpha record</h3><p>Starts 3 May 2027</p><h3>Beta record</h3><p>Dates to be announced</p>';
        $pipeline->process([
            ['data' => ['label' => 'Alpha record', 'starts' => '2027-05-03'], 'provenance' => ['url' => 'https://records.test/list', 'source' => 'extract']],
            ['data' => ['label' => 'Beta record', 'starts' => '2026-11-14'], 'provenance' => ['url' => 'https://records.test/list', 'source' => 'extract']],
        ], ['url' => 'https://records.test/list', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertArrayNotHasKey('starts', $this->sink->rows['Alpha record']->provenance['flags'] ?? []);
        $this->assertSame('2026-11-14', $this->sink->rows['Beta record']->data['starts'] ?? null, 'kept');
        $this->assertSame([\App\Lib\Harvester\Read\Traceability::FLAG], $this->sink->rows['Beta record']->provenance['flags']['starts'] ?? null);
    }

    public function test_a_row_the_judge_finds_another_kind_than_one_row_of_the_search_is_dropped(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => true, 'plausible' => true],
            ['index' => 1, 'on_target' => false, 'plausible' => true],
        ]]);
        $r = $this->pipeline(null, ['entity_type' => 'record'], $llm)->process([
            self::cand(['label' => 'Alpha record', 'code' => 'A-1']),
            self::cand(['label' => 'A post about Alpha record', 'code' => 'P-9']),
        ], ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(1, $r['new']);
        $this->assertStringContainsString('ONE ROW IS: record', $llm->promptText(0), 'what one row is turns the judge on');
    }

    /**
     * The operator's search 52a7da2e03f4deb1: three rows passed the gate, the row check left all three out, none was stored and
     * its Activity said nothing of why. Each row the check leaves out is said, with the request's range its own values fall
     * outside when they show one.
     */
    public function test_the_rows_the_row_check_leaves_out_are_said_with_the_range_they_fall_outside(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [
            ['index' => 0, 'on_target' => false, 'plausible' => true],
            ['index' => 1, 'on_target' => true, 'plausible' => true],
            ['index' => 2, 'on_target' => false, 'plausible' => true],
        ]]);
        $schema = [['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'deadline', 'type' => 'date']];
        $cand = static fn(string $label, string $deadline, string $host): array => ['data' => ['label' => $label, 'deadline' => $deadline],
            'provenance' => ['url' => "https://$host/notices", 'source' => 'serp']];
        $r = $this->pipeline($schema, ['entity_type' => 'tender notice', 'constraints' => [['column' => 'deadline', 'comparison' => 'at_least', 'bound' => '2027-02-01']]], $llm)->process([
            $cand('Aquisição de serviços informáticos', '2026-12-18', 'vortal.example'),
            $cand('Rahmenvertrag IT-Dienstleistungen', '2027-03-01', 'vergabe.example'),
            $cand('IT consulting services', '2027-03-05', 'buy.example'),
        ], ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(1, $r['new']);
        $said = array_values(array_filter(array_column($this->events, 'activity'), static fn(string $a): bool => str_contains($a, 'row check')));
        $this->assertSame(['2 of 3 rows the gate passed were left out by the row check, not stored: "Aquisição de serviços informáticos" (vortal.example): '
            . 'not what the request asks for (another kind, or another of its conditions): its deadline "2026-12-18" is outside the range the request names '
            . '(on or after 2027-02-01); "IT consulting services" (buy.example): not what the request asks for (another kind, or another of its conditions).'], $said);
    }

    public function test_the_judge_is_told_what_makes_a_row_in_scope_when_the_request_was_read_first(): void
    {
        // understand_first: the kind one row is comes with its criteria; a search without a reading is judged as before.
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [['index' => 0, 'on_target' => true, 'plausible' => true]]]);
        $this->pipeline(null, ['entity_type' => 'record', 'understanding' => ['kind' => 'record', 'criteria' => 'kept by a public registry']], $llm)
            ->process([self::cand(['label' => 'Alpha record', 'code' => 'A-1'])], ['url' => 'https://records.test/list', 'page' => 1]);
        $this->assertStringContainsString('ONE ROW IS: record (in scope: kept by a public registry) (on_target=false', $llm->promptText(0));
    }

    public function test_a_rule_that_rejects_almost_every_value_read_is_switched_off_and_gives_the_values_back(): void
    {
        // A plan-written rule ("the name must contain 'store'") rejected the name of almost every
        // entry: the rule is wrong, not the data. Once it has rejected 80% of at least 10 values it is
        // switched off, said in plain words, and the entries of the earlier pages are read again.
        $pipeline = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity', 'rules' => ['contains' => 'store']],
            ['name' => 'note', 'type' => 'string'],
        ]);
        $names = ['Alpha', 'Beta', 'Gamma', 'Delta', 'Epsilon', 'Zeta', 'Eta', 'Theta', 'Iota', 'Kappa', 'Lambda', 'Mu'];
        $page = static fn(array $ns): array => array_map(static fn(string $n): array => self::cand(['label' => $n . ' Outlet', 'note' => 'n']), $ns);
        $first = $pipeline->process($page(array_slice($names, 0, 6)), ['url' => 'https://records.test/list', 'page' => 1]);
        $this->assertSame(0, $first['new'], 'still on: six values are too few to tell');
        $second = $pipeline->process([...$page(array_slice($names, 6)), self::cand(['label' => 'Main store'])], ['url' => 'https://records.test/list?p=2', 'page' => 2]);

        $this->assertSame(13, $second['new'], 'the rows of both pages are stored');
        $this->assertArrayHasKey('Alpha Outlet', $this->sink->rows, 'a row of the first page came back');
        $this->assertContains('A rule on label was rejecting almost every value (10 of 10), so it was turned off: contains store',
            array_column($this->events, 'activity'));
        $this->assertSame(['label' => ['rules' => ['contains' => 'store'], 'seen' => 10, 'rejected' => 10]],
            (new \ReflectionProperty(PagePipeline::class, 'normalizer'))->getValue($pipeline)->breaker()->off());
    }

    public function test_a_rule_that_rejects_a_few_values_stays_on(): void
    {
        $pipeline = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'code', 'type' => 'string', 'rules' => ['regex' => '^[A-Z]-\\d+$']],
        ]);
        $cands = [];
        foreach (range(1, 12) as $i) { $cands[] = self::cand(['label' => "Record $i", 'code' => $i <= 3 ? "bad $i" : "A-$i"]); }
        $pipeline->process($cands, ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertArrayNotHasKey('code', $this->sink->rows['Record 1']->data, 'a value the rule rejects is still no value');
        $this->assertSame('A-4', $this->sink->rows['Record 4']->data['code'] ?? null);
        $this->assertSame([], array_values(array_filter(array_column($this->events, 'activity'), static fn(string $a): bool => str_contains($a, 'turned off'))));
    }

    public function test_a_range_the_request_names_is_never_switched_off(): void
    {
        // "over 100,000": a filter of the user's own, it never rejects a value, so it is never counted.
        $config = JobConfig::fromArray(['objective' => 'Channels with over 100,000 subscribers', 'schema' => [
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscribers', 'type' => 'number', 'rules' => ['min' => 100000]],
        ]]);
        $n = new RowNormalizer($config, new ValidatorRegistry());
        foreach (range(1, 12) as $i) { $n->ruleRejections(['label' => "C$i", 'subscribers' => '5K']); }
        $this->assertSame([], $n->breaker()->off());
    }

    public function test_an_entrys_own_link_is_the_one_its_page_labels_with_its_name(): void
    {
        // A paper's link on its publisher's subject page is on the same host as the page: its own
        // page all the same. A card that names the entry among other words (a video naming its
        // channel) is not the entry's own page.
        $pipeline = $this->pipeline([
            ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'url', 'type' => 'url'],
        ], ['entity_type' => 'paper']);
        $page = "## Latest research\n01. ### Quantifying the self-discharge of cells\n02. ### Investing for beginners\n"
            . \App\Lib\Harvester\Read\PageLinkList::HEADING
            . "- [Quantifying the self-discharge of cells](https://pub.example/article/10.1/abc)\n"
            . "- [1:15:11Investing For Beginners in 75 MinutesMark Tilbury768K • 1mo ago](https://video.example/watch?v=1)";
        $meta = ['url' => 'https://pub.example/subjects/cells', 'source' => 'extract', 'page' => 1, 'page_text' => $page];
        $prov = static fn(string $d): array => ['url' => 'https://pub.example/subjects/cells', 'source' => 'extract', 'detail_url' => $d];
        $pipeline->process([
            ['data' => ['title' => 'Quantifying the self-discharge of cells'], 'provenance' => $prov('https://pub.example/article/10.1/abc')],
            ['data' => ['title' => 'Mark Tilbury'], 'provenance' => $prov('https://video.example/watch?v=1')],
        ], $meta);

        $rows = $this->sink->rows;
        $this->assertSame('https://pub.example/article/10.1/abc', $rows['Quantifying the self-discharge of cells']->data['url'] ?? null);
        $this->assertArrayNotHasKey('url', $rows['Quantifying the self-discharge of cells']->provenance['flags'] ?? []);
        $this->assertArrayNotHasKey('url', $rows['Mark Tilbury']->data, 'a card naming it is not its own page');
    }

    public function test_the_one_entry_a_page_gives_has_that_page_as_its_own_link(): void
    {
        $pipeline = $this->pipeline([
            ['name' => 'retailer', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'product_link', 'type' => 'url'],
        ], ['entity_type' => 'price offer']);
        $pipeline->process([['data' => ['retailer' => 'Alpha Shop'], 'provenance' => ['url' => 'https://alpha.example/p/1', 'source' => 'extract']]],
            ['url' => 'https://alpha.example/p/1', 'source' => 'extract', 'page' => 1, 'page_text' => 'Alpha Shop. Phone X, 256 GB: $999']);

        $row = array_values($this->sink->rows)[0];
        $this->assertSame('https://alpha.example/p/1', $row->data['product_link'] ?? null);
        $this->assertArrayNotHasKey('product_link', $row->provenance['flags'] ?? [], 'its own page, not a value to find in its text');
    }

    /** A followed page's one entry, as Discoverer::followStep delivers it. */
    private function followed(string $origin, string $url, array $data, string $pageText, array $ownHosts = []): \App\Lib\Harvester\Row
    {
        $pipeline = $this->pipeline([
            ['name' => 'channel_name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscriber_count', 'type' => 'number'],
            ['name' => 'channel_link', 'type' => 'url'],
        ], ['entity_type' => 'channel']);
        $pipeline->process([['data' => $data, 'provenance' => ['url' => $url, 'source' => 'extract']]],
            ['url' => $url, 'source' => 'followed', 'page' => 1, 'page_text' => $pageText, 'follow_origin' => $origin, 'lead' => (string) $data['channel_name']]
                + ($ownHosts !== [] ? ['own_hosts' => $ownHosts] : []));
        return array_values($this->sink->rows)[0];
    }

    public function test_a_profile_page_whose_address_spells_the_name_is_not_own_where_the_listing_shows_own_pages_elsewhere(): void
    {
        // The listing gave other channels their own page on videos.example next to a card here.
        foreach (['card', 'search'] as $origin) {
            $row = $this->followed($origin, 'https://channel-stats.example/channel/marktilbury', ['channel_name' => 'Mark Tilbury', 'subscriber_count' => '4.2M'],
                "Mark Tilbury\n\n4.2M subscribers\n", ['videos.example']);
            $this->assertArrayNotHasKey('channel_link', $row->data, "$origin: a third party's profile page of the channel");
            $this->assertSame('4200000', (string) ($row->data['subscriber_count'] ?? ''), 'its values are still the channel\'s');
        }
    }

    public function test_a_card_on_the_host_the_listing_shows_own_pages_on_keeps_the_name_proof(): void
    {
        $row = $this->followed('card', 'https://www.videos.example/c/SlowBraiseClub', ['channel_name' => 'Slow Braise Club'], "Slow Braise Club\n\n520K subscribers\n", ['videos.example']);
        $this->assertSame('https://www.videos.example/c/SlowBraiseClub', $row->data['channel_link'] ?? null);
    }

    public function test_an_identifier_in_the_address_stays_a_proof_wherever_the_listing_shows_own_pages(): void
    {
        $pipeline = $this->pipeline([
            ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'doi', 'type' => 'string'],
            ['name' => 'paper_link', 'type' => 'url'],
        ], ['entity_type' => 'paper']);
        $url = 'https://paper-index.example/paper/10.5555/abc.2027.0177';
        $pipeline->process([['data' => ['title' => 'Grazing and deep soil carbon', 'doi' => '10.5555/abc.2027.0177'], 'provenance' => ['url' => $url, 'source' => 'extract']]],
            ['url' => $url, 'source' => 'followed', 'page' => 1, 'page_text' => "Grazing and deep soil carbon\n\nDOI 10.5555/abc.2027.0177\n",
                'follow_origin' => 'card', 'lead' => 'Grazing and deep soil carbon', 'own_hosts' => ['publisher.example']]);
        $this->assertSame($url, array_values($this->sink->rows)[0]->data['paper_link'] ?? null);
    }

    public function test_a_lead_carries_where_its_listing_shows_own_pages_apart_from_their_cards(): void
    {
        $book = new \App\Lib\Harvester\Campaign\LeadBook();
        $page = '<li>Beta Cash, 2.1M subscribers</li><li>Gamma Coin</li><li>Delta Fund</li>';
        $prov = ['url' => 'https://stats.example/list', 'source' => 'extract'];
        $r = $this->leadPipeline($book)->process([
            ['data' => ['label' => 'Beta Cash', 'subscriber_count' => '2.1M', 'channel_link' => 'https://www.videos.example/@beta'], 'provenance' => $prov + ['detail_url' => 'https://stats.example/channel/betacash']],
            ['data' => ['label' => 'Gamma Coin'], 'provenance' => $prov + ['detail_url' => 'https://stats.example/channel/gammacoin']],
            ['data' => ['label' => 'Delta Fund'], 'provenance' => $prov],
        ], ['url' => 'https://stats.example/list', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);
        $this->assertSame([
            ['name' => 'Gamma Coin', 'link' => 'https://stats.example/channel/gammacoin', 'origin' => 'card', 'own_hosts' => ['videos.example']],
            ['name' => 'Delta Fund', 'link' => '', 'origin' => 'card', 'own_hosts' => ['videos.example']],
        ], $r['leads']);

        // A listing whose entries show no own page apart from their card says nothing: the leads carry nothing.
        $r = $this->leadPipeline(new \App\Lib\Harvester\Campaign\LeadBook())->process([
            ['data' => ['label' => 'Gamma Coin'], 'provenance' => $prov + ['detail_url' => 'https://stats.example/channel/gammacoin']],
        ], ['url' => 'https://stats.example/list', 'source' => 'extract', 'page' => 1, 'page_text' => '<li>Gamma Coin</li>']);
        $this->assertSame([['name' => 'Gamma Coin', 'link' => 'https://stats.example/channel/gammacoin', 'origin' => 'card']], $r['leads']);
    }

    public function test_a_lead_followed_by_its_card_link_never_takes_a_page_of_another_kind_as_its_own(): void
    {
        $row = $this->followed('card', 'https://videos.example/watch?v=TG5B0x', ['channel_name' => 'Bob Invests', 'subscriber_count' => '310K'],
            "Braised greens\n\nBob Invests\n\n310K subscribers\n");
        $this->assertArrayNotHasKey('channel_link', $row->data, 'a video page is not the channel\'s own page');
        $this->assertSame('310000', (string) ($row->data['subscriber_count'] ?? ''), 'the page names the channel: its values are taken');
    }

    public function test_a_page_a_list_of_another_kind_handed_on_is_not_the_entrys_own_page(): void
    {
        $row = $this->followed('', 'https://videos.example/watch?v=d4e5f6', ['channel_name' => 'Bob Invests'], "Bob Invests\n");
        $this->assertArrayNotHasKey('channel_link', $row->data);
    }

    public function test_a_card_link_whose_address_names_the_entry_is_its_own_page(): void
    {
        $row = $this->followed('card', 'https://videos.example/c/SlowBraiseClub', ['channel_name' => 'Slow Braise Club'], "Slow Braise Club\n\n520K subscribers\n");
        $this->assertSame('https://videos.example/c/SlowBraiseClub', $row->data['channel_link'] ?? null);
    }

    public function test_a_lead_followed_by_its_own_page_column_takes_that_page_as_its_own(): void
    {
        $row = $this->followed('own', 'https://videos.example/channel/UC123abc', ['channel_name' => 'Bob Invests'], "Bob Invests\n");
        $this->assertSame('https://videos.example/channel/UC123abc', $row->data['channel_link'] ?? null);
    }

    public function test_a_card_links_page_that_names_the_entry_nowhere_gives_it_no_value(): void
    {
        $row = $this->followed('search', 'https://videos.example/c/BobInvests', ['channel_name' => 'Bob Invests', 'subscriber_count' => '2.1M'],
            "Alpha Money\n\n2.1M subscribers\n");
        $this->assertArrayNotHasKey('subscriber_count', $row->data, 'the page is about another channel');
    }

    public function test_a_count_the_page_shows_without_the_word_for_what_it_counts_is_kept_flagged_unverified(): void
    {
        $pipeline = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscriber_count', 'type' => 'number'],
        ]);
        $page = '<li>Investing For Beginners Mark Tilbury 768K • 1mo ago</li><li>Alpha Money. 2.1M subscribers</li>';
        $prov = ['url' => 'https://videos.example/watch?v=1', 'source' => 'extract'];
        $pipeline->process([
            ['data' => ['label' => 'Mark Tilbury', 'subscriber_count' => '768K'], 'provenance' => $prov],
            ['data' => ['label' => 'Alpha Money', 'subscriber_count' => '2.1M'], 'provenance' => $prov],
        ], ['url' => 'https://videos.example/watch?v=1', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertSame([\App\Lib\Harvester\Read\Traceability::FLAG], $this->sink->rows['Mark Tilbury']->provenance['flags']['subscriber_count'] ?? null);
        $this->assertArrayNotHasKey('subscriber_count', $this->sink->rows['Alpha Money']->provenance['flags'] ?? []);
    }

    /** A search of channels with a link to each one's own page: an entry only named is a lead. */
    private function leadPipeline(\App\Lib\Harvester\Campaign\LeadBook $book): PagePipeline
    {
        $p = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'subscriber_count', 'type' => 'number'],
            ['name' => 'channel_link', 'type' => 'url'],
        ], ['entity_type' => 'channel'], (new FakeLlm())->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]));
        $p->useLeads($book);
        return $p;
    }

    public function test_an_entry_a_page_only_names_is_a_lead_followed_never_a_row(): void
    {
        $book = new \App\Lib\Harvester\Campaign\LeadBook();
        $page = '<li>Alpha Money</li><li>Beta Cash, 2.1M subscribers</li><li>Gamma Coin</li>';
        $r = $this->leadPipeline($book)->process([
            ['data' => ['label' => 'Alpha Money'], 'provenance' => ['url' => 'https://roundup.example/best', 'source' => 'extract']],
            ['data' => ['label' => 'Beta Cash', 'subscriber_count' => '2.1M'], 'provenance' => ['url' => 'https://roundup.example/best', 'source' => 'extract']],
            ['data' => ['label' => 'Gamma Coin'], 'provenance' => ['url' => 'https://roundup.example/best', 'source' => 'extract', 'detail_url' => 'https://videos.example/@gamma']],
        ], ['url' => 'https://roundup.example/best', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertSame(1, $r['new'], 'only the entry with a value of its own is a row');
        $this->assertSame(['Beta Cash'], array_keys($this->sink->rows));
        $this->assertSame([['name' => 'Alpha Money', 'link' => '', 'origin' => 'card'], ['name' => 'Gamma Coin', 'link' => 'https://videos.example/@gamma', 'origin' => 'card']], $r['leads']);
        $this->assertSame(['open' => 2, 'new' => 2, 'promoted' => 0], $book->counts());
    }

    public function test_a_lead_becomes_a_row_once_its_own_page_is_read_or_a_second_source_names_it(): void
    {
        $book = new \App\Lib\Harvester\Campaign\LeadBook();
        $p = $this->leadPipeline($book);
        $p->process([
            ['data' => ['label' => 'Alpha Money'], 'provenance' => ['url' => 'https://roundup.example/best', 'source' => 'extract']],
            ['data' => ['label' => 'Gamma Coin'], 'provenance' => ['url' => 'https://roundup.example/best', 'source' => 'extract', 'detail_url' => 'https://videos.example/@gamma']],
        ], ['url' => 'https://roundup.example/best', 'source' => 'extract', 'page' => 1, 'page_text' => '<li>Alpha Money</li><li>Gamma Coin</li>']);
        $this->assertSame([], $this->sink->rows);

        // Another site names Alpha Money too: corroborated, a row.
        $p->process([['data' => ['label' => 'Alpha Money'], 'provenance' => ['url' => 'https://other.example/list', 'source' => 'extract']]],
            ['url' => 'https://other.example/list', 'source' => 'extract', 'page' => 1, 'page_text' => '<li>Alpha Money</li>']);
        $this->assertArrayHasKey('Alpha Money', $this->sink->rows);

        // Gamma Coin's own page is read (followed): a row, its mention kept as a sighting.
        $r = $p->process([['data' => ['label' => 'Gamma Coin', 'subscriber_count' => '310K'], 'provenance' => ['url' => 'https://videos.example/@gamma', 'source' => 'followed']]],
            ['url' => 'https://videos.example/@gamma', 'source' => 'followed', 'page' => 1, 'page_text' => 'Gamma Coin 310K subscribers']);
        $this->assertSame(1, $r['new']);
        $this->assertSame(['open' => 0, 'new' => 2, 'promoted' => 2], $book->counts());
    }

    public function test_without_a_link_to_an_entrys_own_page_every_entry_stays_a_row(): void
    {
        // A directory search (a website column, no own-page column): entries keep being rows as before.
        $p = $this->pipeline([['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'website', 'type' => 'url']],
            ['entity_type' => 'dentist'], (new FakeLlm())->pushExtract(['verdicts' => []]));
        $p->useLeads(new \App\Lib\Harvester\Campaign\LeadBook());
        $r = $p->process([self::cand(['label' => 'Dr Alpha'])], ['url' => 'https://records.test/list', 'page' => 1]);
        $this->assertSame(1, $r['new']);
    }

    public function test_the_judge_sees_the_item_the_request_names(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => [['index' => 0, 'on_target' => false, 'plausible' => true]]]);
        $r = $this->pipeline([['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'condition', 'type' => 'string']],
            ['entity_type' => 'offer', 'item' => ['name' => 'Phone X Pro', 'qualifiers' => ['condition' => 'new']]], $llm)
            ->process([self::cand(['label' => 'Alpha Shop', 'condition' => 'Renewed'])], ['url' => 'https://records.test/list', 'page' => 1]);

        $this->assertSame(0, $r['new']);
        $this->assertStringContainsString('ONE ROW IS: offer of exactly this item: Phone X Pro (condition new)', $llm->promptText(0));
    }

    public function test_an_entry_whose_requested_range_is_unknown_is_a_lead_its_own_page_settles(): void
    {
        // "papers published in 2025 and 2026": a listed paper with no year is not a row yet; its own page is read.
        $config = ['entity_type' => 'paper'];
        $p = $this->pipeline([
            ['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'code', 'type' => 'string'],
            ['name' => 'year', 'type' => 'number', 'rules' => ['hint' => ['2025', '2026']]],
            ['name' => 'url', 'type' => 'url'],
        ], $config, (new FakeLlm())->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]));
        $book = new \App\Lib\Harvester\Campaign\LeadBook();
        $p->useLeads($book);
        (new \ReflectionProperty(PagePipeline::class, 'ranges'))->setValue($p, ['year' => ['in' => ['2025', '2026']]]);
        $page = '<li>Alpha paper, A-1, 2025</li><li>Beta paper, B-2</li>';
        $r = $p->process([
            ['data' => ['label' => 'Alpha paper', 'code' => 'A-1', 'year' => '2025'], 'provenance' => ['url' => 'https://pub.example/list', 'source' => 'extract']],
            ['data' => ['label' => 'Beta paper', 'code' => 'B-2'], 'provenance' => ['url' => 'https://pub.example/list', 'source' => 'extract', 'detail_url' => 'https://pub.example/b']],
        ], ['url' => 'https://pub.example/list', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertSame(['Alpha paper'], array_keys($this->sink->rows));
        $this->assertSame([['name' => 'Beta paper', 'link' => 'https://pub.example/b', 'origin' => 'card']], $r['leads']);
        // A second mention without its year does not settle it.
        $p->process([['data' => ['label' => 'Beta paper', 'code' => 'B-2'], 'provenance' => ['url' => 'https://other.example/l', 'source' => 'extract']]],
            ['url' => 'https://other.example/l', 'source' => 'extract', 'page' => 1, 'page_text' => '<li>Beta paper, B-2</li>']);
        $this->assertArrayNotHasKey('Beta paper', $this->sink->rows);
    }

    public function test_an_entry_whose_name_only_copies_another_column_has_no_name_and_is_a_lead_its_own_page_completes(): void
    {
        // A reference list in citation form (authors, journal, year, DOI, no title): the reader gave the journal as the title.
        $p = $this->pipeline([
            ['name' => 'title', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'journal', 'type' => 'string'],
            ['name' => 'year', 'type' => 'number'],
            ['name' => 'url', 'type' => 'url'],
        ], ['entity_type' => 'paper'], (new FakeLlm())->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]));
        $book = new \App\Lib\Harvester\Campaign\LeadBook();
        $p->useLeads($book);
        $page = '<li>H. Song, K. Münch, Nature 2025, 637, 846. https://doi.org/10.1038/s41586-024-08298-9</li>'
            . '<li>A. Lee, A ductile interphase for batteries, Joule 2025, 9, 12.</li>';
        $prov = ['url' => 'https://pub.example/article/refs', 'source' => 'extract'];
        $r = $p->process([
            ['data' => ['title' => 'Nature', 'journal' => 'Nature', 'year' => '2025', 'url' => 'https://doi.org/10.1038/s41586-024-08298-9'], 'provenance' => $prov],
            ['data' => ['title' => 'A ductile interphase for batteries', 'journal' => 'Joule', 'year' => '2025'], 'provenance' => $prov],
        ], ['url' => 'https://pub.example/article/refs', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertSame(['A ductile interphase for batteries'], array_keys($this->sink->rows), 'no row named after its journal');
        $this->assertSame([['name' => 'https://doi.org/10.1038/s41586-024-08298-9', 'link' => 'https://doi.org/10.1038/s41586-024-08298-9', 'origin' => 'own']], $r['leads']);

        // Its own page read (followed by its link): a row with its own title, the mention its sighting.
        $r = $p->process([['data' => ['title' => 'Sulfide solid electrolytes', 'journal' => 'Nature', 'year' => '2025', 'url' => 'https://doi.org/10.1038/s41586-024-08298-9'],
            'provenance' => ['url' => 'https://doi.org/10.1038/s41586-024-08298-9', 'source' => 'followed']]],
            ['url' => 'https://doi.org/10.1038/s41586-024-08298-9', 'source' => 'followed', 'page' => 1, 'page_text' => 'Sulfide solid electrolytes. Nature 2025']);
        $this->assertSame(1, $r['new']);
        $this->assertSame(['open' => 0, 'new' => 1, 'promoted' => 1], $book->counts());
    }

    public function test_a_name_the_page_shows_apart_from_the_equal_value_of_another_column_is_kept(): void
    {
        $p = $this->pipeline([['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'city', 'type' => 'string']]);
        $p->process([['data' => ['label' => 'Casablanca', 'city' => 'Casablanca'], 'provenance' => ['url' => 'https://records.test/list', 'source' => 'extract']]],
            ['url' => 'https://records.test/list', 'source' => 'extract', 'page' => 1, 'page_text' => '<h2>Casablanca</h2><p>Address: 1 Rue X, Casablanca</p>']);
        $this->assertArrayHasKey('Casablanca', $this->sink->rows);
    }

    public function test_a_list_the_listing_shows_cut_short_is_stored_flagged_incomplete(): void
    {
        $p = $this->pipeline([['name' => 'label', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'note', 'type' => 'string']]);
        $prov = ['url' => 'https://records.test/list', 'source' => 'extract'];
        $page = '<li>Alpha: Ann Lee, Bo Chan, Cy Diaz</li><li>Beta: Dee Ek, Fay Gu, Hal Ito</li><li>Gamma: Ida Jo, Kim Lo, Mo Ng</li>';
        $p->process([
            ['data' => ['label' => 'Alpha', 'note' => 'Ann Lee, Bo Chan, Cy Diaz'], 'provenance' => $prov],
            ['data' => ['label' => 'Beta', 'note' => 'Dee Ek, Fay Gu, Hal Ito'], 'provenance' => $prov],
            ['data' => ['label' => 'Gamma', 'note' => 'Ida Jo, Kim Lo, Mo Ng'], 'provenance' => $prov],
        ], ['url' => 'https://records.test/list', 'source' => 'extract', 'page' => 1, 'page_text' => $page]);

        $this->assertSame(['incomplete'], $this->sink->rows['Alpha']->provenance['flags']['note'] ?? null);
        $this->assertSame('Ann Lee, Bo Chan, Cy Diaz', $this->sink->rows['Alpha']->data['note'], 'kept: the entry\'s, only cut short');
    }
}
