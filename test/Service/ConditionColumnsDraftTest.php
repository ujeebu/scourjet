<?php
namespace Test\Service;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\GapFillCandidates;
use App\Lib\Harvester\Entity\GapFiller;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Http\{ArrayHttpTransport, HttpResponse};
use App\Lib\Harvester\{CostMeter, Field, JobConfig, Parked, Row, RowNormalizer};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Read\{RecipeFieldMapper, UjeebuPageReader};
use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Validators\{RequestConditions, ValidatorRegistry};
use App\Test\Support\{ArrayFillStore, FakePageReader};
use PHPUnit\Framework\TestCase;

/**
 * The parked change condition_columns where it changes what a search asks and reads: the drafter
 * is asked to mark the conditions every row must have, the reader is told them, an entry that
 * leaves one unanswered counts toward no row target, and the gap fill reads the row's own site for
 * them. Off (as committed), every prompt and read is as it was. Made-up requests only.
 */
final class ConditionColumnsDraftTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
    }

    private static function on(): void
    {
        putenv(Parked::ENV . '=' . RequestConditions::SWITCH);
    }

    /** The drafter's answer for "Tea shops with a loyalty card and a tasting room, with their address". */
    private const DRAFT = [
        'objective' => 'Tea shops with a loyalty card and a tasting room, with their address',
        'schema' => [
            ['name' => 'shop', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'has_loyalty_card', 'type' => 'boolean', 'role' => 'value', 'condition' => 'offers a loyalty card', 'expected' => 'yes'],
            ['name' => 'has_tasting_room', 'type' => 'boolean', 'role' => 'value', 'condition' => 'has a tasting room', 'expected' => 'yes'],
            ['name' => 'address', 'type' => 'string', 'role' => 'contact', 'condition' => 'is in the old town', 'expected' => 'yes'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ],
        'sources' => ['entity_type' => 'tea shop', 'terms' => [['language' => 'en', 'subject' => ['tea'], 'entity' => ['tea shop', 'tea shops']]]],
    ];

    public function test_off_the_drafter_is_asked_as_it_always_was_and_no_mark_is_kept(): void
    {
        $llm = (new FakeLlm())->pushExtract(self::DRAFT);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Tea shops with a loyalty card and a tasting room, with their address', null);

        $this->assertStringNotContainsString('CONDITION COLUMNS', $llm->lastSystemMessage());
        $this->assertArrayNotHasKey('condition', $llm->calls[0]['schema']['properties']['schema']['items']['properties']);
        foreach ($out['schema'] as $f) {
            $this->assertArrayNotHasKey('condition', $f, $f['name']);
            $this->assertSame($f['role'] === 'identity', $f['required'], $f['name'] . ': only the identity is required, as before');
        }
        $this->assertArrayNotHasKey('conditions_refused', $out['sources']);
    }

    public function test_on_the_drafter_marks_each_condition_as_a_required_yes_no_column_and_a_mark_on_another_column_is_refused_and_said(): void
    {
        self::on();
        $llm = (new FakeLlm())->pushExtract(self::DRAFT);
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize('Tea shops with a loyalty card and a tasting room, with their address', null);

        $system = $llm->lastSystemMessage();
        $this->assertStringContainsString(ConfigSynthesizer::CONDITION_RULES, $system);
        $this->assertSame(['type' => 'string', 'enum' => ['yes', 'no']], $llm->calls[0]['schema']['properties']['schema']['items']['properties']['expected']);
        foreach (['dentist', 'lead', 'business directory'] as $banned) { $this->assertStringNotContainsString($banned, strtolower(ConfigSynthesizer::CONDITION_RULES)); }

        $by = array_column($out['schema'], null, 'name');
        $this->assertSame(['required' => true, 'condition' => 'offers a loyalty card', 'expected' => 'yes'],
            array_intersect_key($by['has_loyalty_card'], array_flip(['required', 'condition', 'expected'])));
        $this->assertTrue($by['has_tasting_room']['required']);
        $this->assertArrayNotHasKey('condition', $by['address'], 'a mark on a text column is no condition');
        $this->assertFalse($by['address']['required']);
        $this->assertSame([['column' => 'address', 'condition' => 'is in the old town', 'why' => RequestConditions::NOT_YES_NO]], $out['sources']['conditions_refused']);
        $this->assertSame(['has_loyalty_card', 'has_tasting_room'], array_keys(RequestConditions::of($out['schema'])));
    }

    /** @return list<Field> the schema of a search with one condition, as the pass reads it */
    private static function fields(): array
    {
        return JobConfig::fromArray(['objective' => 'Tea shops with a tasting room', 'schema' => [
            ['name' => 'shop', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'has_tasting_room', 'type' => 'boolean', 'required' => true, 'condition' => 'has a tasting room', 'expected' => 'yes'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ]])->schema();
    }

    public function test_the_reader_is_told_each_condition_to_answer_it_as_stated_only_while_the_change_is_on(): void
    {
        $read = function (): string {
            $http = (new ArrayHttpTransport())->on('/markdown', new HttpResponse(200, '{"markdown":"# Tea shops\n- Leaf and Cup: tasting room upstairs"}', ['Ujb-credits' => '5']));
            $llm = (new FakeLlm())->pushExtract(['rows' => [['shop' => 'Leaf and Cup', 'has_tasting_room' => 'yes']]]);
            $reader = new UjeebuPageReader(new UjeebuProvider($http, new CostMeter(), 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0), null,
                new LlmExtractor($llm, 'm'), new RecipeFieldMapper(null, 'm', null));
            $reader->read('https://teas.test/list', self::fields(), 'listing');
            return $llm->lastSystemMessage();
        };
        $off = $read();
        $this->assertStringNotContainsString('CONDITION COLUMNS', $off, 'off: the prompt as it was');

        self::on();
        $on = $read();
        $this->assertStringStartsWith($off, $on, 'on: the same prompt, the conditions told after it');
        $this->assertStringContainsString("CONDITION COLUMNS (yes/no; the request requires them of every row):\n- has_tasting_room: has a tasting room\n", $on);
        $this->assertStringContainsString('Something near the condition is no "yes"', $on);

        // A record read (a detail page, a gap fill) is told the same, for the record.
        $llm = (new FakeLlm())->pushExtract(['shop' => 'Leaf and Cup']);
        (new LlmExtractor($llm, 'm'))->record('text', ['shop', 'has_tasting_room'], 'https://leafandcup.example/', '', RequestConditions::of(self::fields()));
        $this->assertStringContainsString('the record itself meets the condition exactly as stated', $llm->lastSystemMessage());
        $llm = (new FakeLlm())->pushExtract(['shop' => 'Leaf and Cup']);
        (new LlmExtractor($llm, 'm'))->record('text', ['shop'], 'https://leafandcup.example/', '', RequestConditions::of(self::fields()));
        $this->assertStringNotContainsString('CONDITION COLUMNS', $llm->lastSystemMessage(), 'a read not asked for the column is not told it');
    }

    public function test_an_entry_leaving_a_condition_unanswered_or_answered_against_counts_toward_no_row_target(): void
    {
        $config = JobConfig::fromArray(['objective' => 'Tea shops with a tasting room', 'schema' => [
            ['name' => 'shop', 'type' => 'string', 'required' => true, 'role' => 'identity'],
            ['name' => 'has_tasting_room', 'type' => 'boolean', 'required' => true, 'condition' => 'has a tasting room', 'expected' => 'yes'],
            ['name' => 'tea_types', 'type' => 'string'],
        ]]);
        $norm = new RowNormalizer($config, new ValidatorRegistry());
        $row = static fn(array $data, array $flags = []): Row => new Row($data, ['url' => 'https://teas.test/list', 'flags' => $flags], 1.0);
        $unanswered = $row(['shop' => 'Leaf and Cup', 'tea_types' => 'green, oolong']);
        $no = $row(['shop' => 'Leaf and Cup', 'tea_types' => 'green', 'has_tasting_room' => 'no']);
        $yes = $row(['shop' => 'Leaf and Cup', 'tea_types' => 'green', 'has_tasting_room' => 'yes']);
        $unshown = $row(['shop' => 'Leaf and Cup', 'tea_types' => 'green', 'has_tasting_room' => 'yes'], ['has_tasting_room' => ['unverified']]);

        foreach ([$unanswered, $no, $yes, $unshown] as $r) { $this->assertTrue($norm->countsTowardLimit($r), 'off: as before'); }
        self::on();
        $norm = new RowNormalizer($config, new ValidatorRegistry());
        $this->assertFalse($norm->countsTowardLimit($unanswered));
        $this->assertFalse($norm->countsTowardLimit($no));
        $this->assertFalse($norm->countsTowardLimit($unshown));
        $this->assertTrue($norm->countsTowardLimit($yes));
    }

    public function test_the_gap_fill_reads_the_rows_own_site_for_its_conditions_never_its_contact_page_for_them(): void
    {
        $schema = [
            ['name' => 'shop', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'has_tasting_room', 'type' => 'boolean', 'required' => true, 'condition' => 'has a tasting room', 'expected' => 'yes'],
            ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
        ];
        $fill = function () use ($schema): array {
            $row = new DatasetRow('r1', 'ds', 1, ['shop' => 'Leaf and Cup', 'website' => 'leafandcup.example'],
                ['source' => 'extract', 'host' => 'teas.test', 'url' => 'https://teas.test/list'], [], 50, 'pending', null, 'r1',
                sources: [['host' => 'teas.test', 'url' => 'https://teas.test/list', 'at' => '2026-11-17T10:00:00Z']]);
            $store = new ArrayFillStore($schema, [$row]);
            $reader = new FakePageReader(static fn(string $url): array => FakePageReader::page([['shop' => 'Leaf and Cup']], 'markdown-llm', 'detail')
                + ['text' => "# Leaf and Cup\n[Contact](/contact)"]);
            (new GapFiller($reader))->round($store);
            return [array_column($reader->calls, 'url'), $reader->calls[0]['schema'] ?? []];
        };
        [$urls] = $fill();
        $this->assertSame([], $urls, 'off: a yes/no column is never read on the own site');
        self::on();
        [$urls, $readAs] = $fill();
        $this->assertSame(['https://leafandcup.example'], $urls, 'on: its home page, not its contact page');
        $this->assertSame(['has_tasting_room'], array_keys(RequestConditions::of($readAs)), 'the read is told the condition');
        $plan = GapFillCandidates::plan(new DatasetRow('r1', 'ds', 1, ['shop' => 'Leaf and Cup', 'website' => 'leafandcup.example'], [], [], 50, 'pending', null, 'r1'),
            $schema, ['has_tasting_room'], \App\Lib\Harvester\Entity\Normalizer::forLocation(null));
        $this->assertSame('https://leafandcup.example', $plan['site']);
    }
}
