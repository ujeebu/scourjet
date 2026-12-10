<?php
namespace Test\Service;

use App\Lib\Harvester\ConfigSynthesizer;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Validators\FixedColumns;
use PHPUnit\Framework\TestCase;

/**
 * The parked change fixed_columns: the drafter is told never to add a column the request fixes for
 * every row and marks each column it drafts; a column marked fixed is dropped and said in the plan,
 * unless something needs it. Off (as committed), the prompt and the draft are as they were. Found
 * live: "Dentistes au Maroc" drafted a `pays` column, empty in all of its rows. Made-up requests.
 */
final class FixedColumnsDraftTest extends TestCase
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
        putenv(Parked::ENV . '=' . FixedColumns::SWITCH);
    }

    private const REQUEST = 'Tea shops in Portugal';

    /** The drafter's answer for "Tea shops in Portugal": a country column, marked fixed, beside a city one that varies. */
    private const DRAFT = [
        'objective' => 'Tea shops in Portugal, every city',
        'schema' => [
            ['name' => 'shop', 'type' => 'string', 'role' => 'identity', 'fixed' => false],
            ['name' => 'city', 'type' => 'string', 'role' => 'contact', 'priority' => 'high', 'fixed' => false],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'priority' => 'high', 'fixed' => false],
            ['name' => 'country', 'type' => 'string', 'role' => 'value', 'priority' => 'high', 'fixed' => true],
        ],
        'sources' => ['entity_type' => 'tea shop', 'terms' => [['language' => 'pt', 'subject' => ['chá'], 'entity' => ['casa de chá', 'casas de chá']]]],
    ];

    /** @param list<string> $columns */
    private static function draft(FakeLlm $llm, array $columns = []): array
    {
        return (new ConfigDatasetSynthesizer(new ConfigSynthesizer($llm, 'm')))->synthesize(self::REQUEST, null, $columns);
    }

    public function test_off_the_drafter_is_asked_as_it_always_was_and_a_mark_drops_nothing(): void
    {
        $llm = (new FakeLlm())->pushExtract(self::DRAFT);
        $out = self::draft($llm);

        $this->assertStringNotContainsString('FIXED COLUMNS', $llm->lastSystemMessage());
        $this->assertArrayNotHasKey('fixed', $llm->calls[0]['schema']['properties']['schema']['items']['properties']);
        $this->assertSame(['shop', 'city', 'phone', 'country'], array_column($out['schema'], 'name'));
        $this->assertArrayNotHasKey('fixed_columns', $out['sources']);
    }

    public function test_on_a_column_the_request_fixes_is_dropped_and_said_in_the_plan(): void
    {
        self::on();
        $llm = (new FakeLlm())->pushExtract(self::DRAFT);
        $out = self::draft($llm);

        $this->assertStringContainsString(ConfigSynthesizer::FIXED_RULES, $llm->lastSystemMessage());
        $this->assertSame(['type' => 'boolean'], $llm->calls[0]['schema']['properties']['schema']['items']['properties']['fixed']);
        $this->assertSame(['shop', 'city', 'phone'], array_column($out['schema'], 'name'), 'the city varies and stays; the country is the request\'s own');
        $this->assertSame([['column' => 'country', 'why' => FixedColumns::WHY]], $out['sources']['fixed_columns']);
        foreach ($out['schema'] as $f) { $this->assertArrayNotHasKey('fixed', $f, 'the mark is read, never kept on a column'); }
    }

    public function test_on_a_column_the_user_named_the_identity_a_range_and_the_dedup_key_stay_whatever_their_mark(): void
    {
        self::on();
        // The user named the country: it stays, even marked.
        $out = self::draft((new FakeLlm())->pushExtract(self::DRAFT), ['shop', 'country']);
        $this->assertContains('country', array_column($out['schema'], 'name'));
        $this->assertArrayNotHasKey('fixed_columns', $out['sources']);

        // Every column marked: the identity stays; a range's column and the dedup key's stay; the rest go.
        $draft = self::DRAFT;
        foreach ($draft['schema'] as $i => $f) { $draft['schema'][$i]['fixed'] = true; }
        $draft['schema'][] = ['name' => 'opened_year', 'type' => 'number', 'role' => 'value', 'fixed' => true];
        $draft['constraints'] = [['column' => 'opened_year', 'comparison' => 'at_least', 'bound' => '2020']];
        $draft['dedup_key'] = ['shop+phone'];
        $out = self::draft((new FakeLlm())->pushExtract($draft));
        $this->assertSame(['shop', 'phone', 'opened_year'], array_column($out['schema'], 'name'));
        $this->assertSame(['city', 'country'], array_column($out['sources']['fixed_columns'], 'column'));
    }

    /** Found live: "Cars for around 8000 nis" drafted a range on its price column (in Hebrew) and an item qualifier "price" too. */
    private const RANGED = [
        'objective' => 'Used cars for around 8000, under 200000 km',
        'schema' => [
            ['name' => 'רכב', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'מחיר', 'type' => 'price', 'role' => 'value', 'priority' => 'high'],
            ['name' => 'קילומטראז', 'type' => 'number', 'role' => 'value', 'priority' => 'high'],
            ['name' => 'fuel', 'type' => 'string', 'role' => 'value'],
        ],
        'constraints' => [
            ['column' => 'מחיר', 'comparison' => 'at_most', 'bound' => '10000'], ['column' => 'מחיר', 'comparison' => 'at_least', 'bound' => '6000'],
            ['column' => 'קילומטראז', 'comparison' => 'at_most', 'bound' => '200000'],
        ],
        'item' => ['name' => 'used car', 'qualifiers' => [['name' => 'price', 'value' => 'around 8000'], ['name' => 'fuel', 'value' => 'hybrid']]],
        'sources' => ['entity_type' => 'car', 'terms' => [['language' => 'he', 'subject' => ['רכב'], 'entity' => ['רכב', 'רכבים']]]],
    ];

    public function test_on_a_qualifier_a_range_already_holds_adds_no_second_column_and_cuts_nothing(): void
    {
        // Off: as it was, a second price column ("price") beside מחיר, and the qualifier kept.
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer((new FakeLlm())->pushExtract(self::RANGED), 'm')))->synthesize('Cars for around 8000', null);
        $this->assertContains('price', array_column($out['schema'], 'name'));
        $this->assertArrayHasKey('price', $out['sources']['item']['qualifiers']);

        self::on();
        $out = (new ConfigDatasetSynthesizer(new ConfigSynthesizer((new FakeLlm())->pushExtract(self::RANGED), 'm')))->synthesize('Cars for around 8000', null);
        $this->assertSame(['רכב', 'מחיר', 'קילומטראז', 'fuel'], array_column($out['schema'], 'name'), 'the range on מחיר holds the price');
        $this->assertSame(['fuel' => 'hybrid'], $out['sources']['item']['qualifiers'], 'a qualifier no range holds stays');
        $this->assertSame(['price'], $out['sources']['qualifiers_ranged']);
        $this->assertCount(3, $out['sources']['constraints']);
    }
}
