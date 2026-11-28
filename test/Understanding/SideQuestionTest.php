<?php
namespace Test\Understanding;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};
use PHPUnit\Framework\TestCase;

/**
 * The engine is sure what it looks for before it starts (relation_direction with understand_first): a request tied to a
 * subject that does not say which side of it the rows are on (those who buy it or those who sell it) asks the person,
 * through the question the search waits with; a clear request asks nothing. The labelled set:
 * test/fixtures/understanding/side-questions.json (the reader's answers stand in; the live check records the real ones).
 */
final class SideQuestionTest extends TestCase
{
    protected function setUp(): void { putenv('SJ_PARKED_ON=relation_direction'); }
    protected function tearDown(): void { putenv('SJ_PARKED_ON'); }

    /** @return array<string, array{0: array<string,mixed>}> */
    public static function cases(): array
    {
        $f = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/understanding/side-questions.json'), true);
        $out = [];
        foreach ($f['cases'] as $i => $c) { $out[sprintf('%02d %s', $i + 1, mb_substr($c['request'], 0, 50))] = [$c]; }
        return $out;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cases')]
    public function test_a_request_asks_about_the_side_only_when_it_does_not_say_it(array $c): void
    {
        $this->assertSame($c['side'], Assignment::statedSide($c['request']), 'the side its own words state');
        $llm = (new FakeLlm())->pushExtract($c['reading']);
        $a = (new Understander(new AssignmentReader($llm, 'm')))->understand($c['request'], null, ['credit_room' => 3000]);
        $this->assertNotNull($a);
        $this->assertSame($c['label'] === 'ask', $a->asks(), $c['request']);
        if ($c['label'] === 'ask') {
            $this->assertCount(2, $a->question['options']);
            if (isset($c['reading']['side_question'])) {
                $this->assertSame($c['reading']['side_question']['text'], $a->question['text'], 'the reading\'s own question, in the request\'s language');
            } else {
                // The fallback, in the request's language and naming its rows as it does (relation_words.json side_question).
                $this->assertSame($c['question']['text'], $a->question['text']);
                $this->assertSame($c['question']['options'], $a->question['options']);
            }
        } elseif ($c['side'] !== null) {
            $this->assertSame($c['side'], $a->direction);
        }
    }

    public function test_at_most_a_third_of_the_cases_come_from_scraping_proxies_or_serp(): void
    {
        $f = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/understanding/side-questions.json'), true);
        $fields = array_count_values(array_column($f['cases'], 'field'));
        $this->assertLessThanOrEqual(intdiv(count($f['cases']), 3), $fields['scraping'] ?? 0);
        foreach (['CRM', 'bakeries', 'hospitals', 'SaaS', 'logistics'] as $field) {
            $this->assertGreaterThanOrEqual(2, $fields[$field] ?? 0, $field);
        }
    }

    public function test_the_reviews_five_examples(): void
    {
        // Side words count only attached to the rows: never the person's "need", "besoin" or "buy", nor an adjective.
        $this->assertSame(Assignment::SAME_KIND, Assignment::statedSide('I need a list of web scraping API providers'));
        $this->assertNull(Assignment::statedSide("J'ai besoin d'une liste de fournisseurs de farine bio"), 'fournisseurs depends on its subject: asked');
        $this->assertNull(Assignment::statedSide('Where to buy the iPhone 17 Pro in Morocco'));
        $this->assertSame(Assignment::SAME_KIND, Assignment::statedSide('Web scraping API providers used by Fortune 500 companies'));
        $this->assertNull(Assignment::statedSide('Used car dealers in Lyon'));
        $this->assertFalse(Assignment::isRelation('used car dealer'));
        // Both sides said: asked.
        $this->assertNull(Assignment::statedSide('Companies that buy and sell used IT equipment'));
        // A seller noun at the head wins over a buyer verb attached to it.
        $this->assertSame(Assignment::SAME_KIND, Assignment::statedSide('Providers that use AWS for their scraping API'));
    }

    public function test_common_kinds_stay_kinds_and_relations_need_their_subject(): void
    {
        foreach (['Distributors in Germany', 'distributor', 'Investors in fintech', 'investors', 'users', 'Händler in Berlin', 'resellers'] as $k) {
            $this->assertFalse(Assignment::isRelation($k), $k);
        }
        foreach (['Distributors of medical devices', 'investors of Stripe', 'users of HubSpot', 'utilisateurs de logiciels de comptabilité',
            'Händler von Bosch', 'lead', 'leads', 'prospects', 'competitors', 'customers', 'concurrents de Doctolib', 'テスラの顧客'] as $r) {
            $this->assertTrue(Assignment::isRelation($r), $r);
        }
        // Off, as before: the words list alone, on the head before an English link.
        putenv('SJ_PARKED_ON');
        $this->assertFalse(Assignment::isRelation('lead'));
        $this->assertFalse(Assignment::isRelation('Distributors of medical devices'));
        $this->assertTrue(Assignment::isRelation('supplier'));
        putenv('SJ_PARKED_ON=relation_direction');
    }

    public function test_side_words_have_one_side_each(): void
    {
        $j = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/relation_words.json'), true);
        $sideDependent = $j['side_dependent'];
        foreach (['other_kind', 'same_kind', 'seller_nouns', 'seller_verbs', 'buyer_verbs'] as $list) {
            $this->assertSame([], array_values(array_intersect($j[$list], $sideDependent)), $list);
        }
        $this->assertSame([], array_values(array_intersect($j['other_kind'], $j['seller_nouns'])));
        $this->assertSame([], array_values(array_intersect($j['buyer_verbs'], $j['seller_verbs'])));
        $this->assertStringNotContainsString('supply it', AssignmentReader::system());
        $this->assertStringNotContainsString('or supply', \App\Lib\Harvester\ConfigSynthesizer::RELATION_RULES);
    }

    public function test_the_leads_search_reads_as_buyers_or_asks(): void
    {
        $f = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/understanding/side-questions.json'), true);
        $leads = array_values(array_filter($f['cases'], static fn(array $c): bool => str_starts_with($c['request'], 'Leads (emails preferably')))[0];
        // Even a reading that took the rows for the subject's own kind, sure of it, is overruled by what the request says.
        $wrong = ['direction' => Assignment::SAME_KIND, 'kind' => 'web scraping API provider'] + $leads['reading'];
        foreach ([$leads['reading'], $wrong] as $reading) {
            $a = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract($reading), 'm')))->understand($leads['request'], null, ['credit_room' => 3000]);
            $this->assertTrue($a->direction === Assignment::OTHER_KIND || $a->asks());
            $this->assertSame(Assignment::OTHER_KIND, $a->direction);
        }
    }

    public function test_a_side_question_on_a_request_that_says_its_side_is_dropped(): void
    {
        $reading = ['kind' => 'company', 'subject' => 'web scraping APIs', 'confidence' => 'low', 'reason' => 'r', 'named' => [], 'lookups' => [], 'criteria' => '',
            'question' => ['text' => 'Buyers or sellers?', 'options' => ['Buyers', 'Sellers']], 'question_about' => 'side'];
        $a = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract($reading), 'm')))->understand('Companies that use web scraping APIs', null, ['credit_room' => 3000]);
        $this->assertFalse($a->asks());
        $this->assertSame(Assignment::OTHER_KIND, $a->direction);
    }

    public function test_off_nothing_is_asked_and_the_prompt_is_as_before(): void
    {
        putenv('SJ_PARKED_ON');
        $this->assertNull(Assignment::statedSide('Companies that use web scraping APIs'));
        $this->assertStringNotContainsString('SIDE (direction)', AssignmentReader::system());
        $this->assertArrayNotHasKey('direction', AssignmentReader::schema()['properties']);
        $reading = ['kind' => 'company', 'subject' => 'SERP APIs', 'confidence' => 'medium', 'reason' => 'r', 'named' => [], 'lookups' => [], 'criteria' => ''];
        $a = (new Understander(new AssignmentReader((new FakeLlm())->pushExtract($reading), 'm')))->understand('Contacts at companies around SERP APIs', null, ['credit_room' => 3000]);
        $this->assertFalse($a->asks());
        putenv('SJ_PARKED_ON=relation_direction');
        $this->assertStringContainsString('SIDE (direction)', AssignmentReader::system());
    }
}
