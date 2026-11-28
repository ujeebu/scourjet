<?php
namespace Test\Reveal;

use App\Lib\Harvester\Campaign\RevealReads;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, DetailPhase};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Entity\MergePolicy;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Reveal\{PremiumRelay, RevealDiscovery, RevealDriver, RevealOptions, RevealPageReader, RevealRecipe, RevealResult, RevealSetup, RevealVocabulary};
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/**
 * Reveals in the detail phase: tried only on a host whose detail pages don't give a field and
 * whose saved pages show a reveal control, never after a recent failure; a learned recipe is
 * tried first and reused; a failure is kept; a relay number is stored flagged and loses to a
 * direct one.
 */
final class RevealReadsTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
    ];
    private const HOST = 'dir.test';
    private const WITH_CONTROL = '<html><body><h1>Example</h1><a class="btn viewphone" data-type="call">View Phone</a></body></html>';
    private const WITHOUT = '<html><body><h1>Example</h1><p>No phone here</p></body></html>';

    /** @var list<array{url: string, recipe: ?RevealRecipe}> */
    private array $reveals = [];

    /** @return list<DatasetRow> rows listed on the host, each linking its own page there */
    private static function rows(int $n = 4): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = new DatasetRow("r$i", 'ds', 1, ['name' => "Entity $i"], ['source' => 'extract', 'host' => self::HOST, 'url' => 'https://dir.test/list',
                'detail_url' => "https://dir.test/doctor/kind/entity-$i"], [], 50, 'pending', null, "r$i");
        }
        return $out;
    }

    /** Host knowledge in which the host's detail pages were read for phones and seldom gave one. */
    private static function knowledge(): HostKnowledge
    {
        $k = new HostKnowledge(null);
        $k->noteDetailFields(self::HOST, ['phone']);
        $k->noteDetailYield(self::HOST, ['phone' => [6, 0]]);
        return $k;
    }

    /**
     * A driver whose reveal answers per call: $phones[n] is the number the nth reveal shows (null: none),
     * with surcharge wording when $surcharge.
     *
     * @param list<?string> $phones
     */
    private function driver(array $phones, bool $surcharge = false): RevealDriver
    {
        $self = $this;
        return new class($phones, $surcharge, $self) implements RevealDriver {
            private int $n = 0;
            public function __construct(private array $phones, private bool $surcharge, private RevealReadsTest $test) {}
            public function name(): string { return 'fake'; }
            public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
            {
                $this->test->noteReveal($url, $recipe);
                $phone = $this->phones[$this->n++] ?? null;
                $log = [['label' => 'View Phone', 'path' => 'a.btn.viewphone', 'phrase' => 'view phone', 'decision' => 'clicked', 'changed' => $phone !== null]
                    + ($this->surcharge ? ['surcharge' => true, 'surcharge_text' => ($phone ?? '') . ' Service 0,80 €/min'] : [])];
                return new RevealResult('<html><body><p>' . ($phone ?? 'nothing') . '</p></body></html>', $log, [], 10, 1.0, $this->surcharge, null, true, 'fake');
            }
        };
    }

    public function noteReveal(string $url, ?RevealRecipe $recipe): void
    {
        $this->reveals[] = ['url' => $url, 'recipe' => $recipe];
    }

    private ?CostMeter $meter = null;

    private function reads(ArrayFillStore $store, HostKnowledge $k, RevealDriver $driver, string $saved = self::WITH_CONTROL, ?FakeLlm $llm = null): RevealReads
    {
        $inner = new FakePageReader(static function (string $url, int $n) use (&$inner): array {
            $html = (string) ($inner->calls[$n - 1]['hints']['page_html'] ?? '');
            $phone = preg_match('#<p>([^<]*\d[^<]*)</p>#', $html, $m) ? $m[1] : null;
            return FakePageReader::page([['name' => 'Entity', 'phone' => $phone]], 'html-llm', 'detail');
        });
        $setup = new RevealSetup(new RevealPageReader($inner, $driver, $this->meter, static fn(): float => 5.0), RevealVocabulary::installed(),
            $llm === null ? null : new RevealDiscovery($llm, RevealVocabulary::installed()), null, PremiumRelay::installed(), 3);
        $phase = new DetailPhase(self::SCHEMA, new Frontier('s1'), $k, 5, 0.8);
        return new RevealReads($setup, $phase, $store, $k, 5, static fn(string $url): array => [$saved]);
    }

    public function test_a_host_whose_detail_pages_lack_a_field_and_show_a_control_is_revealed(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $k = self::knowledge();
        $reads = $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01', '+33 1 00 00 00 02', '+33 1 00 00 00 03', '+33 1 00 00 00 04']));

        $this->assertSame(['phone'], $reads->fieldsFor(self::HOST));
        $out = $reads->read(self::HOST, null, 25);

        $this->assertSame(4, $out['pages'], 'one probe page, then the rest of the host\'s rows');
        $this->assertSame(4, $out['filled']);
        $this->assertTrue($this->reveals[0]['recipe']->isAuto(), 'no published or learned recipe: auto-detection first');
        $this->assertSame([['selector' => 'a.btn.viewphone', 'text_pattern' => 'view phone']], $this->reveals[1]['recipe']->click, 'then the controls it clicked, as a learned recipe');
        $this->assertSame('+33 1 00 00 00 01', $store->rows['r1']->fields['phone']);
        $this->assertSame('reveal', $store->rows['r1']->fieldSources['phone'][0]['via']);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($store->rows['r1'], 'phone', AttemptRecord::REVEAL));
        $learned = $k->reveal(self::HOST, '/doctor/kind/{slug}', Frontier::DROP_TTL);
        $this->assertSame([['selector' => 'a.btn.viewphone', 'text_pattern' => 'view phone']], $learned['recipe']['click']);
        $this->assertSame('learned', $learned['recipe']['source']);
        $this->assertSame(['phone'], $learned['keys']);
        $this->assertSame(0, $reads->read(self::HOST, null, 25)['pages'], 'a row is revealed once');
    }

    public function test_no_reveal_without_a_dropped_field_a_control_or_after_a_recent_failure(): void
    {
        // The host's detail pages give phones: nothing to reveal.
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $this->assertSame([], $this->reads($store, new HostKnowledge(null), $this->driver(['+33 1 00 00 00 01']))->fieldsFor(self::HOST));

        // Its saved pages show no reveal control: nothing is fetched.
        $reads = $this->reads($store, self::knowledge(), $this->driver(['+33 1 00 00 00 01']), self::WITHOUT);
        $this->assertSame(0, $reads->read(self::HOST, null, 25)['pages']);
        $this->assertSame([], $this->reveals);
        $this->assertSame([], $reads->fieldsFor(self::HOST), 'decided for this search');

        // A reveal failed there lately: not tried.
        $k = self::knowledge();
        $k->noteRevealFailed(self::HOST, '/doctor/kind/{slug}');
        $this->assertSame([], $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01']))->fieldsFor(self::HOST));
        $this->assertSame([], $this->reveals);
    }

    public function test_a_learned_recipe_is_tried_first_and_reused(): void
    {
        $k = self::knowledge();
        $recipe = ['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']], 'max_clicks' => 2, 'source' => 'learned'];
        $k->noteRevealWorked(self::HOST, '/doctor/kind/{slug}', $recipe, ['phone'], 3, 3);
        $store = new ArrayFillStore(self::SCHEMA, self::rows(2), 's1');
        $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01', '+33 1 00 00 00 02']))->read(self::HOST, null, 25);

        $this->assertCount(2, $this->reveals);
        foreach ($this->reveals as $r) {
            $this->assertSame($recipe['click'], $r['recipe']->click);
        }
        $this->assertSame(5, $k->reveal(self::HOST, '/doctor/kind/{slug}', Frontier::DROP_TTL)['reads'], 'its pages are counted');
    }

    public function test_when_every_way_fails_on_the_probe_pages_the_failure_is_kept(): void
    {
        $k = self::knowledge();
        $llm = (new FakeLlm())->pushExtract(['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']]]);
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $reads = $this->reads($store, $k, $this->driver([null, null, null, null]), self::WITH_CONTROL, $llm);
        $out = $reads->read(self::HOST, null, 25);

        $this->assertSame(2, $out['pages'], 'auto-detection, then the reading LLM\'s recipe: one page each');
        $this->assertTrue($this->reveals[0]['recipe']->isAuto());
        $this->assertSame([['selector' => 'a.viewphone', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']], $this->reveals[1]['recipe']->click);
        $this->assertCount(1, $llm->calls, 'the LLM is asked once');
        $this->assertTrue($k->revealFailed(self::HOST, Frontier::DROP_TTL));
        $this->assertTrue($k->revealDiscovered(self::HOST, '/doctor/kind/{slug}', Frontier::DROP_TTL));
        $this->assertSame([], $reads->fieldsFor(self::HOST));

        // The next search does not try again, nor ask the LLM.
        $this->reveals = [];
        $again = $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01']), self::WITH_CONTROL, $llm);
        $this->assertSame(0, $again->read(self::HOST, null, 25)['pages']);
        $this->assertSame([], $this->reveals);
    }

    public function test_a_kept_recipe_that_stops_giving_is_unlearned(): void
    {
        $k = self::knowledge();
        $store = new ArrayFillStore(self::SCHEMA, self::rows(12), 's1');
        // The probe page reveals a phone; the next eleven do not: 1 of 12 is under a tenth.
        $reads = $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01']));
        $out = $reads->read(self::HOST, null, 25);

        $this->assertSame(12, $out['pages']);
        $this->assertNull($k->reveal(self::HOST, '/doctor/kind/{slug}', Frontier::DROP_TTL));
        $this->assertTrue($k->revealFailed(self::HOST, Frontier::DROP_TTL));
        $this->assertSame([], $reads->fieldsFor(self::HOST), 'no longer revealed this search');
    }

    public function test_a_relay_number_is_stored_flagged_and_loses_to_a_direct_one(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(1), 's1');
        $this->reads($store, self::knowledge(), $this->driver(['01 00 00 00 01'], surcharge: true))->read(self::HOST, null, 25);

        $row = $store->rows['r1'];
        $this->assertSame('01 00 00 00 01', $row->fields['phone']);
        $this->assertSame([PremiumRelay::FLAG], $row->fieldSources['phone'][0]['flags']);

        $direct = (new MergePolicy(self::SCHEMA, $store->normalizer()))->merge($row, ['phone' => '01 00 00 00 99'], ['host' => 'other.test', 'url' => 'https://other.test/p']);
        $this->assertSame('01 00 00 00 99', $direct->fields['phone']);
    }

    /** A driver whose every reveal throws $message. */
    private function failing(string $message): RevealDriver
    {
        $self = $this;
        return new class($message, $self) implements RevealDriver {
            public function __construct(private string $message, private RevealReadsTest $test) {}
            public function name(): string { return 'fake'; }
            public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
            {
                $this->test->noteReveal($url, $recipe);
                throw new \RuntimeException($this->message);
            }
        };
    }

    public function test_reveals_that_throw_are_probe_pages_and_end_in_a_failure(): void
    {
        $k = self::knowledge();
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $reads = $this->reads($store, $k, $this->failing('Ujeebu /scrape returned HTTP 500: busy'));
        $out = $reads->read(self::HOST, null, 25);

        $this->assertCount(3, $this->reveals, 'probe_pages reveals, no more');
        $this->assertSame(3, $out['pages'], 'counted against the detail limits: they may have been billed');
        $this->assertTrue($k->revealFailed(self::HOST, Frontier::DROP_TTL));
        $this->assertSame([], $reads->fieldsFor(self::HOST));
    }

    public function test_a_probe_never_goes_past_the_limit_it_is_given_even_when_reveals_throw(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $out = $this->reads($store, self::knowledge(), $this->failing('HTTP 500'))->read(self::HOST, null, 2);

        $this->assertCount(2, $this->reveals);
        $this->assertSame(2, $out['pages']);
    }

    public function test_a_reveal_cut_by_the_client_timeout_is_metered_at_the_measured_price(): void
    {
        $this->meter = new CostMeter();
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $this->reads($store, self::knowledge(), $this->failing('HTTP POST failed for https://api.test/scrape: Operation timed out after 100001 milliseconds'))
            ->read(self::HOST, null, 25);

        $this->assertEqualsWithDelta(15.0, $this->meter->total(), 0.001, 'three reveals that may have been billed, at 5 credits each');
    }

    /** @return list<DatasetRow> rows each read from a single page of its own on site.test */
    private static function singles(int $n): array
    {
        $out = [];
        for ($i = 1; $i <= $n; $i++) {
            $out[] = new DatasetRow("s$i", 'ds', 1, ['name' => "Practice $i"], ['source' => 'single-page', 'host' => 'site.test',
                'url' => "https://site.test/practice/p$i"], [], 50, 'pending', null, "s$i");
        }
        return $out;
    }

    public function test_a_single_record_page_that_left_a_field_empty_and_shows_a_control_is_revealed(): void
    {
        $k = new HostKnowledge(null);
        $store = new ArrayFillStore(self::SCHEMA, self::singles(2), 's1');
        $reads = $this->reads($store, $k, $this->driver(['+33 1 00 00 00 01', '+33 1 00 00 00 02']));
        $out = $reads->readSingles('site.test', 25);

        $this->assertSame(2, $out['pages'], 'the probe page, then the host\'s other record with the way that worked');
        $this->assertSame('+33 1 00 00 00 01', $store->rows['s1']->fields['phone']);
        $this->assertSame('+33 1 00 00 00 02', $store->rows['s2']->fields['phone']);
        $this->assertSame('https://site.test/practice/p1', $this->reveals[0]['url']);
        $this->assertNotNull($k->reveal('site.test', '/practice/{id}', Frontier::DROP_TTL));
        $this->assertSame(0, $reads->readSingles('site.test', 25)['pages'], 'a record is revealed once');
    }

    public function test_no_single_record_reveal_without_a_control_or_after_a_failure(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, self::singles(1), 's1');
        $this->assertSame(0, $this->reads($store, new HostKnowledge(null), $this->driver(['1']), self::WITHOUT)->readSingles('site.test', 25)['pages']);

        $k = new HostKnowledge(null);
        $k->noteRevealFailed('site.test', '/practice/{id}');
        $this->assertSame(0, $this->reads($store, $k, $this->driver(['1']))->readSingles('site.test', 25)['pages']);
        $this->assertSame([], $this->reveals);
    }

    public function test_a_single_record_host_is_probed_once_a_search_and_asks_the_llm_only_after_two_records_show_the_gap(): void
    {
        // One record: the probe (auto) fails; the LLM is not asked; the failure is kept.
        $k = new HostKnowledge(null);
        $llm = (new FakeLlm())->pushExtract(['click' => [['text_pattern' => 'view phone']]]);
        $reads = $this->reads(new ArrayFillStore(self::SCHEMA, self::singles(1), 's1'), $k, $this->driver([null, null]), self::WITH_CONTROL, $llm);
        $this->assertSame(1, $reads->readSingles('site.test', 25)['pages']);
        $this->assertCount(0, $llm->calls);
        $this->assertTrue($k->revealFailed('site.test', Frontier::DROP_TTL));

        // Two records with the same gap: auto, then the LLM's recipe, on the second record.
        $this->reveals = [];
        $k2 = new HostKnowledge(null);
        $store = new ArrayFillStore(self::SCHEMA, self::singles(3), 's1');
        $reads = $this->reads($store, $k2, $this->driver([null, '+33 1 00 00 00 02', '+33 1 00 00 00 03']), self::WITH_CONTROL, $llm);
        $reads->readSingles('site.test', 25);
        $this->assertTrue($this->reveals[0]['recipe']->isAuto());
        $this->assertSame([['text_pattern' => 'view phone']], $this->reveals[1]['recipe']->click);
        $this->assertCount(1, $llm->calls);
        $this->assertSame('+33 1 00 00 00 03', $store->rows['s3']->fields['phone'], 'then the host\'s other records with it');
        $this->assertSame(0, $reads->readSingles('site.test', 25)['pages'], 'probed once this search');
    }

    public function test_a_single_record_reveal_uses_the_learned_recipe_first_and_keeps_to_its_limit(): void
    {
        $k = new HostKnowledge(null);
        $recipe = ['kinds' => ['contact'], 'click' => [['text_pattern' => 'view phone']], 'max_clicks' => 1, 'source' => 'learned'];
        $k->noteRevealWorked('site.test', '/practice/{id}', $recipe, ['phone'], 3, 3);
        $store = new ArrayFillStore(self::SCHEMA, self::singles(3), 's1');
        $out = $this->reads($store, $k, $this->driver(['1 00 00 00 01', '1 00 00 00 02', '1 00 00 00 03']))->readSingles('site.test', 2);

        $this->assertSame(2, $out['pages']);
        $this->assertSame($recipe['click'], $this->reveals[0]['recipe']->click);
    }

    public function test_a_way_whose_reveal_left_the_page_failed(): void
    {
        $this->assertTrue((new RevealResult('', [], [], 0, 0.0, false, null, false, 'x', left: true))->left);
        $k = self::knowledge();
        $store = new ArrayFillStore(self::SCHEMA, self::rows(), 's1');
        $driver = new class implements RevealDriver {
            public int $n = 0;
            public function name(): string { return 'fake'; }
            public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
            {
                $this->n++;
                return new RevealResult('<html><body><p>+33 1 00 00 00 99</p></body></html>', [], [], 5, 1.0, false, null, false, 'fake', left: true);
            }
        };
        $out = $this->reads($store, $k, $driver)->read(self::HOST, null, 25);

        $this->assertArrayNotHasKey('phone', $store->rows['r1']->fields, 'the page it landed on is not the row\'s');
        $this->assertSame(0, $out['filled']);
        $this->assertTrue($k->revealFailed(self::HOST, Frontier::DROP_TTL));
    }
}
