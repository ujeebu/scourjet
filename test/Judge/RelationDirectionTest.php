<?php
namespace Test\Judge;

use App\Lib\Harvester\{ConfigSynthesizer, JobConfig, Planner};
use App\Lib\Harvester\Judge\KindCheck;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\PassSelfCheck;
use App\Lib\Harvester\Understanding\Assignment;
use PHPUnit\Framework\TestCase;

/**
 * Relations have a direction (the parked change relation_direction): "competitors of X" asks for X's kind, "customers,
 * users, leads of X" for what is on the other side, never X's kind. Off, every prompt is as before; on, a same-kind
 * relation's is too, and only an other-kind relation's changes. The leads search 49adfae16af5bead's shapes: its entity type
 * "lead", its rows a scraping tool (a seller) and a sales platform built on scraping (a buyer).
 */
final class RelationDirectionTest extends TestCase
{
    protected function tearDown(): void { putenv('SJ_PARKED_ON'); }

    private const ROWS = [
        's' => ['company_name' => 'Gridscrape', 'use_case' => 'Web scraping API for developers, rotating proxies'],
        'b' => ['company_name' => 'Pipelead', 'use_case' => 'Sales automation platform built on web scraping'],
    ];

    private static function check(array $answer, string $kind, ?array $relation = null): array
    {
        $llm = (new FakeLlm())->pushExtract($answer);
        $out = (new KindCheck($llm))->check(self::ROWS, $kind, '', 'Potential customers for web data APIs', [], [], $relation);
        return [$out, $llm->calls[0] ?? null];
    }

    public function test_off_the_kind_net_asks_as_before_and_lead_is_a_kind(): void
    {
        [$out, $call] = self::check(['verdicts' => [['index' => 0, 'row_kind' => 'web scraping software', 'same_kind' => 'yes', 'quote' => 'Gridscrape', 'confidence' => 0.95]]], 'lead');
        $this->assertFalse(Assignment::isRelation('lead'));
        $this->assertStringContainsString('When ONE ROW IS is a relation to something named (a competitor, a supplier of it)', $call['messages'][0]['content']);
        $this->assertStringNotContainsString('subject_kind', $call['messages'][0]['content']);
        $this->assertStringNotContainsString('REQUEST:', $call['messages'][1]['content']);
        $this->assertArrayNotHasKey('subject_kind', $call['schema']['properties']['verdicts']['items']['properties']);
        $this->assertSame('same', $out['s']['class']);
    }

    public function test_on_a_lead_is_judged_by_the_other_side_and_the_subjects_own_kind_is_cut(): void
    {
        putenv('SJ_PARKED_ON=relation_direction');
        [$out, $call] = self::check(['verdicts' => [
            ['index' => 0, 'row_kind' => 'web scraping software', 'same_kind' => 'yes', 'quote' => 'Gridscrape', 'confidence' => 0.95, 'subject_kind' => 'yes', 'subject_quote' => 'Web scraping API for developers'],
            ['index' => 1, 'row_kind' => 'sales automation software', 'same_kind' => 'yes', 'quote' => 'Pipelead', 'confidence' => 0.9, 'subject_kind' => 'no', 'subject_quote' => 'built on web scraping'],
        ]], 'lead');
        $this->assertTrue(Assignment::isRelation('lead'));
        $this->assertSame(Assignment::OTHER_KIND, Assignment::direction('lead'));
        $this->assertStringContainsString('never the subject\'s own kind', $call['messages'][0]['content']);
        $this->assertStringContainsString("REQUEST: Potential customers for web data APIs\n", $call['messages'][1]['content']);
        $this->assertArrayHasKey('subject_kind', $call['schema']['properties']['verdicts']['items']['properties']);
        $this->assertSame('subject', $out['s']['class'], 'the seller is the subject\'s own kind');
        $this->assertSame('same', $out['b']['class'], 'the buyer stays');
        $this->assertSame("the request's subject itself: web scraping software, not one of its leads", KindCheck::subjectReason('web scraping software', 'leads'));
    }

    public function test_on_a_kind_asked_by_a_relation_of_another_kind_gets_the_relation_and_a_competitor_asks_as_before(): void
    {
        putenv('SJ_PARKED_ON=relation_direction');
        $sources = ['entity_type' => 'company', 'relation' => ['word' => 'users', 'direction' => Assignment::OTHER_KIND, 'subject' => 'web data APIs']];
        $resolved = KindCheck::resolved($sources);
        $this->assertSame(['word' => 'users', 'subject' => 'web data APIs'], $resolved['relation']);
        [, $call] = self::check(['verdicts' => []], 'company', $resolved['relation']);
        $this->assertStringContainsString("RELATION: users of web data APIs\n", $call['messages'][1]['content']);
        $this->assertStringContainsString('subject_kind, for each row', $call['messages'][0]['content']);
        // A same-kind relation (the competitors-feedback search) asks exactly as with the switch off.
        $this->assertSame([], KindCheck::relationOf(['entity_type' => 'competitor', 'relation' => ['word' => 'competitors', 'direction' => Assignment::SAME_KIND]], null));
        [, $on] = self::check(['verdicts' => []], 'competitor');
        putenv('SJ_PARKED_ON');
        [, $off] = self::check(['verdicts' => []], 'competitor');
        $this->assertSame($off['messages'], $on['messages']);
        $this->assertSame($off['schema'], $on['schema']);
    }

    public function test_the_drafter_keeps_its_prompt_off_and_states_the_relation_on(): void
    {
        $llm = (new FakeLlm())->pushExtract(['objective' => 'o', 'schema' => []])->pushExtract(['objective' => 'o', 'schema' => []]);
        (new ConfigSynthesizer($llm, 'm'))->synthesize('Leads of users that need web data APIs');
        $off = $llm->calls[0];
        $this->assertStringContainsString('(e.g. "web scraping API", "best <category> tools 2026")', $off['messages'][0]['content'], 'the recorded drafts replay by this prompt');
        $this->assertStringNotContainsString('RELATION:', $off['messages'][0]['content']);
        $this->assertArrayNotHasKey('relation', $off['schema']['properties']['sources']['properties']);
        putenv('SJ_PARKED_ON=relation_direction');
        (new ConfigSynthesizer($llm, 'm'))->synthesize('Leads of users that need web data APIs');
        $on = $llm->calls[1];
        $this->assertStringContainsString('(e.g. "<category> platform", "best <category> tools 2026")', $on['messages'][0]['content']);
        $this->assertStringNotContainsString('web scraping', $on['messages'][0]['content']);
        $this->assertStringContainsString('RELATION: when the request asks for rows by their relation', $on['messages'][0]['content']);
        $this->assertArrayHasKey('relation', $on['schema']['properties']['sources']['properties']);
    }

    public function test_the_planner_is_told_the_direction_only_on(): void
    {
        $cfg = JobConfig::fromArray(['objective' => 'Companies that use web data APIs', 'schema' => [['name' => 'company_name', 'type' => 'string', 'required' => true]],
            'sources' => ['mode' => 'search', 'relation' => ['word' => 'users', 'direction' => 'other_kind', 'subject' => 'web data APIs']]]);
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => ['a']])->pushExtract(['seed_queries' => ['a']]);
        (new Planner($llm, 'm'))->plan($cfg);
        $this->assertStringNotContainsString('RELATION —', $llm->calls[0]['messages'][0]['content']);
        putenv('SJ_PARKED_ON=relation_direction');
        (new Planner($llm, 'm'))->plan($cfg);
        $this->assertStringContainsString('RELATION — when SOURCES has a relation whose direction is "other_kind"', $llm->calls[1]['messages'][0]['content']);
    }

    public function test_the_self_check_gets_the_search_and_the_steering_only_when_given(): void
    {
        $summary = ['weak_fields' => ['email'], 'hosts' => [], 'plan_queries' => ['companies using web data'], 'dry_queries' => [], 'queries' => [],
            'fill' => [], 'rows' => 10, 'off_target_share' => 0, 'location' => null];
        $llm = (new FakeLlm())->pushExtract(['adjustments' => []])->pushExtract(['adjustments' => []]);
        (new PassSelfCheck($llm, 'm'))->propose('obj', $summary);
        (new PassSelfCheck($llm, 'm'))->propose('obj', $summary, ['one_row_is' => 'company', 'relation' => ['word' => 'users', 'subject' => 'web data APIs'],
            'steering' => ['notes' => ['Buyers, never sellers.']]]);
        [$plain, $given] = $llm->calls;
        $this->assertStringNotContainsString('"search"', $plain['messages'][1]['content']);
        $this->assertStringNotContainsString('one_row_is', $plain['messages'][0]['content']);
        $this->assertStringContainsString('"notes": [', $given['messages'][1]['content']);
        $this->assertStringContainsString('Buyers, never sellers.', $given['messages'][1]['content']);
        $this->assertStringContainsString('never add a search for the subject\'s own kind', $given['messages'][0]['content']);
        $this->assertStringStartsWith($plain['messages'][0]['content'], $given['messages'][0]['content']);
    }
}
