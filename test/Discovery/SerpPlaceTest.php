<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discoverer;
use App\Lib\Harvester\Discovery\SerpPlace;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Paginate\Paginator;
use App\Lib\Harvester\Provider\SerpProvider;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/**
 * How a search's place reaches the SERP provider. The search's place (sources.serp_location) becomes every web search's
 * `location` (CampaignOrchestrator::serpOpts, Discoverer::searchStep), sent as it is to the provider, which searches in one
 * country or a place it finds on a map and answers any other from its default country: the operator's search
 * 52a7da2e03f4deb1 ("European Union") got US federal procurement sites. With multi_country_reading on (SerpPlace), a group of
 * countries runs in its member that writes the search's language most, else its most populous; no place ("worldwide") in
 * the language's own country.
 */
final class SerpPlaceTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** multi_country_reading is on as committed: each test starts with it off ("off: ... as it is") and turns it on. */
    protected function setUp(): void { $this->clearSwitches(); $this->parked([], ['multi_country_reading']); }

    protected function tearDown(): void { $this->restoreSwitches(); }

    private function on(): void { $this->parked(['multi_country_reading']); }

    public function test_a_group_of_countries_runs_in_its_member_that_writes_the_searchs_language(): void
    {
        $this->assertSame('IE', SerpPlace::settle(['location' => 'European Union', 'lang' => 'en'])['location'], 'English in the EU: its English-writing member');
        $this->assertSame('DE', SerpPlace::settle(['location' => 'European Union', 'lang' => 'de'])['location']);
        $this->assertSame('PL', SerpPlace::settle(['location' => 'EU countries', 'lang' => 'pl'])['location']);
        $this->assertSame('FR', SerpPlace::settle(['location' => 'EU', 'lang' => 'fr-FR'])['location']);
        $this->assertSame('SE', SerpPlace::settle(['location' => 'the Nordics', 'lang' => 'en'])['location'], 'no member writes it: the most populous');
        $this->assertSame('DE', SerpPlace::settle(['location' => 'European Union'])['location'], 'no language: the most populous member');
        $this->assertSame(['location' => 'FR', 'lang' => 'fr', 'search_type' => 'maps'], SerpPlace::settle(['location' => 'France, Belgium', 'lang' => 'fr', 'search_type' => 'maps']));
    }

    public function test_no_place_runs_in_the_languages_own_country_and_one_place_is_sent_as_it_is(): void
    {
        $this->assertSame('DE', SerpPlace::settle(['location' => 'worldwide', 'lang' => 'de'])['location']);
        $this->assertSame('US', SerpPlace::settle(['location' => 'Global', 'lang' => 'en'])['location']);
        $this->assertSame(['lang' => ''], SerpPlace::settle(['location' => 'worldwide', 'lang' => '']), 'no language: no place is sent');
        foreach (['Lisbon, Portugal', 'Austin, TX', 'DE', 'Germany', 'Shibuya, Tokyo'] as $place) {
            $this->assertSame(['location' => $place, 'lang' => 'en'], SerpPlace::settle(['location' => $place, 'lang' => 'en']), $place);
        }
        $this->assertSame(['lang' => 'en'], SerpPlace::settle(['lang' => 'en']));
    }

    public function test_off_the_place_is_sent_as_it_is(): void
    {
        $this->assertSame(['location' => 'European Union', 'lang' => 'en'], SerpPlace::settled(['location' => 'European Union', 'lang' => 'en']));
        $this->assertSame('', SerpPlace::notice(['location' => 'European Union', 'lang' => 'en']));
        $this->on();
        $this->assertSame('IE', SerpPlace::settled(['location' => 'European Union', 'lang' => 'en'])['location']);
    }

    /** A SERP that keeps the options of each search it is asked. */
    private function serp(): SerpProvider
    {
        return new class implements SerpProvider {
            /** @var list<array<string,mixed>> */
            public array $calls = [];
            public function search(string $query, array $opts = []): array
            {
                $this->calls[] = $opts;
                return [];
            }
        };
    }

    private function disc(SerpProvider $serp): Discoverer
    {
        $noNext = new class implements Paginator {
            public function next(string $currentUrl, int $currentPage, ?string $currentHtml = null): ?string { return null; }
        };
        return new Discoverer($serp, new FakePageReader(), $noNext);
    }

    public function test_a_pass_sends_the_search_place_as_the_provider_can_search_in_it(): void
    {
        // The pass's options as CampaignOrchestrator::serpOpts builds them from the search's sources (serp_location ["European
        // Union"], serp_lang en): one place, its language.
        $opts = ['lang' => 'en', 'location' => 'European Union'];
        $plain = new Cursor(Cursor::SERP_QUERY, 'public tender IT services 2027', '', []);
        $german = new Cursor(Cursor::SERP_QUERY, 'Ausschreibung IT-Dienstleistungen', '', ['lang' => 'de']);
        $placed = new Cursor(Cursor::SERP_QUERY, 'appel d\'offres services informatiques', '', ['lang' => 'fr', 'location' => 'FR']);

        $serp = $this->serp();
        $this->disc($serp)->step($plain, 1, $opts, fn(array $rows): int => count($rows));
        $this->assertSame('European Union', $serp->calls[0]['location'], 'off: sent as it is, and the provider answers from its default country');

        $this->on();
        $serp = $this->serp();
        foreach ([$plain, $german, $placed] as $c) {
            $c = new Cursor($c->kind, $c->value, '', $c->params);
            $this->disc($serp)->step($c, 1, $opts, fn(array $rows): int => count($rows));
        }
        $this->assertSame(['IE', 'DE', 'FR'], array_column($serp->calls, 'location'), 'by each search\'s language; its own place kept');
        $this->assertSame(['en', 'de', 'fr'], array_column($serp->calls, 'lang'));
    }

    public function test_a_search_over_several_places_searches_each_place_it_gives_once(): void
    {
        $this->on();
        $serp = $this->serp();
        $c = new Cursor(Cursor::SERP_QUERY, 'Ausschreibung IT-Dienstleistungen', '', ['lang' => 'de']);
        $this->disc($serp)->step($c, 1, ['lang' => 'en', 'locations' => ['European Union', 'DACH', 'Switzerland']], fn(array $rows): int => count($rows));
        $this->assertSame(['DE', 'Switzerland'], array_column($serp->calls, 'location'), 'the EU and DACH both give DE in German: searched once');
    }

    public function test_a_pass_says_where_its_searches_run_when_its_place_is_none_the_provider_searches_in(): void
    {
        $this->on();
        $line = SerpPlace::notice(['location' => 'European Union', 'lang' => 'en']);
        $this->assertStringContainsString('"European Union" is a group of 27 countries', $line);
        $this->assertStringContainsString('most populous (DE); in en: IE', $line);
        $this->assertStringContainsString('in de: DE', SerpPlace::notice(['locations' => ['Lisbon, Portugal', 'DACH'], 'lang' => 'de']));
        $this->assertStringContainsString('(de: DE)', SerpPlace::notice(['location' => 'worldwide', 'lang' => 'de']));
        $this->assertSame('', SerpPlace::notice(['location' => 'Lisbon, Portugal', 'lang' => 'pt']));
        $this->assertSame('', SerpPlace::notice(['lang' => 'en']));
    }
}
