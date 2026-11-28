<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Discovery\LanguageTurns;
use App\Lib\Harvester\Discovery\SerpQueriesStrategy;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Plan;
use PHPUnit\Framework\TestCase;

/**
 * The parked change queries_by_language: a search in several languages runs a query of each of
 * them from its first round. One mechanism for any languages and any kind of row: the words that
 * place a query come from the search's own terms, never from a list in the code.
 */
class LanguageTurnsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    /** A search in English (the request's), French and Arabic, with the synthesizer's terms per language. */
    private static function config(array $sources = []): JobConfig
    {
        return JobConfig::fromArray([
            'objective' => 'Find clinics', 'schema' => [['name' => 'name', 'type' => 'string']], 'dedup_key' => ['name'],
            'sources' => $sources + [
                'request_language' => 'en', 'languages' => ['en', 'fr', 'ar'], 'serp_lang' => 'en',
                'terms' => [
                    ['language' => 'en', 'subject' => ['clinics in Riverton'], 'entity' => ['clinic', 'clinics']],
                    ['language' => 'fr', 'subject' => ['cliniques à Riverton'], 'entity' => ['clinique', 'cliniques', 'cabinet']],
                    ['language' => 'ar', 'subject' => ['عيادات في ريفرتون'], 'entity' => ['عيادة', 'عيادات']],
                ],
            ],
        ]);
    }

    /** @param list<string> $texts @return list<DiscoveryInput> */
    private static function queries(array $texts): array
    {
        return array_map(static fn(string $t): DiscoveryInput => new DiscoveryInput('query', $t), $texts);
    }

    /** @param list<DiscoveryInput> $in @return list<string> */
    private static function values(array $in): array
    {
        return array_map(static fn(DiscoveryInput $q): string => $q->value, $in);
    }

    public function test_each_language_takes_a_turn_from_the_first_round_in_the_planners_order_within_it(): void
    {
        $planned = self::queries([
            'clinics Riverton', 'clinic Riverton phone', 'best clinics Riverton',
            'cliniques Riverton', 'cabinet Riverton adresse', 'Riverton annuaire santé',
            'عيادات ريفرتون',
        ]);

        $this->assertSame([
            'clinics Riverton', 'cliniques Riverton', 'عيادات ريفرتون',
            'clinic Riverton phone', 'cabinet Riverton adresse',
            'best clinics Riverton', 'Riverton annuaire santé',
        ], self::values(LanguageTurns::order(self::config(), $planned)),
            'a query nothing places ("Riverton annuaire santé") is in the language of the one before it');
    }

    public function test_how_a_query_is_placed(): void
    {
        $c = self::config();
        $this->assertSame('fr', LanguageTurns::languageOf($c, new DiscoveryInput('query', 'cliniques Riverton')), 'its own words of the terms');
        $this->assertSame('ar', LanguageTurns::languageOf($c, new DiscoveryInput('query', 'عيادات')), 'its script');
        $this->assertSame('fr', LanguageTurns::languageOf($c, new DiscoveryInput('query', 'x', ['lang' => 'fr-CA'])), 'its own params first');
        $this->assertNull(LanguageTurns::languageOf($c, new DiscoveryInput('query', 'Riverton')), 'a word both languages share places nothing');
        $this->assertNull(LanguageTurns::languageOf($c, new DiscoveryInput('url', 'https://dir.test/list')));
    }

    public function test_a_search_in_one_language_keeps_the_planners_order(): void
    {
        $c = self::config(['languages' => ['en']]);
        $planned = self::queries(['clinics Riverton', 'cliniques Riverton', 'clinic Riverton phone']);
        $this->assertSame(self::values($planned), self::values(LanguageTurns::order($c, $planned)));
    }

    public function test_through_the_strategy_only_with_the_switch_on_and_a_placed_query_searches_in_its_language(): void
    {
        $plan = Plan::fromArray(['seed_queries' => ['clinics Riverton', 'clinic Riverton phone', 'cliniques Riverton']]);
        $off = iterator_to_array((new SerpQueriesStrategy())->inputs(self::config(), $plan, null), false);
        $this->assertSame(['clinics Riverton', 'clinic Riverton phone', 'cliniques Riverton'], self::values($off), 'off: as planned');
        $this->assertArrayNotHasKey('lang', $off[2]->params, 'off: Latin letters the marks do not place search in the search language');

        putenv('SJ_PARKED_ON=queries_by_language');
        $on = iterator_to_array((new SerpQueriesStrategy())->inputs(self::config(), $plan, null), false);
        $this->assertSame(['clinics Riverton', 'cliniques Riverton', 'clinic Riverton phone'], self::values($on));
        $this->assertSame('fr', $on[1]->params['lang'] ?? null, 'the French query searches in French');
        $this->assertArrayNotHasKey('lang', $on[0]->params, 'a query in the search language keeps none');
    }
}
