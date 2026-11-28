<?php
namespace Test\Entity;

use App\Lib\Harvester\Entity\{Countries, CountryGroups};
use PHPUnit\Framework\TestCase;

/** A place that is a group of countries, and the languages of countries (app/Config/country_languages.json). */
final class CountryGroupsTest extends TestCase
{
    /** A small world: three countries of a union, two of a group of the data's own, and their languages. */
    private static function world(): CountryGroups
    {
        $countries = new Countries([
            'countries' => ['AA' => ['names' => ['alpha']], 'BB' => ['names' => ['beta']], 'CC' => ['names' => ['gamma']],
                'DD' => ['names' => ['delta']], 'EE' => ['names' => ['epsilon']]],
            'regions' => ['UU' => ['names' => ['the union'], 'countries' => ['AA', 'BB', 'CC']]],
        ]);
        return new CountryGroups([
            'groups' => ['north' => ['names' => ['northlands', 'pays du nord'], 'countries' => ['DD', 'EE']]],
            'group_words' => ['before' => ['the', 'across'], 'after' => ['countries', 'member states']],
            'no_place' => ['worldwide', 'global'],
            'countries' => [
                'AA' => ['population' => 80, 'languages' => ['xa' => 0.9]],
                'BB' => ['population' => 10, 'languages' => ['xb' => 0.6, 'xa' => 0.3, 'en' => 0.2]],
                'CC' => ['population' => 5, 'languages' => ['en' => 0.95, 'xc' => 0.1]],
                'DD' => ['population' => 9, 'languages' => ['xd' => 1.0]],
                'EE' => ['population' => 1, 'languages' => ['xe' => 1.0, 'tiny' => 0.05]],
            ],
        ], $countries);
    }

    public function test_a_place_of_two_countries_or_more_is_a_group_its_members_the_most_populous_first(): void
    {
        $g = self::world();
        $this->assertSame(['AA', 'BB', 'CC'], $g->members('the union'));
        $this->assertSame(['AA', 'BB', 'CC'], $g->members(['UU']), 'a region by its code');
        $this->assertSame(['AA', 'BB', 'CC'], $g->members('UU countries'), 'the words around a group\'s name dropped');
        $this->assertSame(['AA', 'BB', 'CC'], $g->members('UU member states'));
        $this->assertSame(['DD', 'EE'], $g->members('across the Northlands'), 'a group of the data\'s own, in any of its names');
        $this->assertSame(['DD', 'EE'], $g->members('Pays du Nord'));
        $this->assertSame(['AA', 'DD'], $g->members(['Delta', 'Alpha']), 'a list of countries');
        $this->assertSame(['AA', 'DD'], $g->members('Delta, Alpha'));
        $this->assertNull($g->members('Alpha'), 'one country is no group');
        $this->assertNull($g->members('Somewhere, Alpha'), 'a city of one country is no group');
        $this->assertNull($g->members('Atlantis'), 'nothing known');
        $this->assertNull($g->members(['the union', 'Atlantis']), 'a part naming nothing known makes the place unknown');
        $this->assertNull($g->members('worldwide'));
        $this->assertTrue($g->noPlace('Worldwide'));
        $this->assertTrue($g->noPlace(['global']));
        $this->assertFalse($g->noPlace(['global', 'Alpha']));
        $this->assertFalse($g->noPlace(''));
    }

    public function test_a_groups_languages_are_its_countries_main_ones_by_the_people_who_write_them(): void
    {
        $g = self::world();
        // xa: 80 x 0.9 + 10 x 0.3 = 75; en: 10 x 0.2 + 5 x 0.95 = 6.75; xb: 6; xc: 0.5 (under 1% of 95 people: left out).
        $this->assertSame(['xa', 'en', 'xb'], $g->languages(['AA', 'BB', 'CC']));
        $this->assertSame(['xa', 'en'], $g->languages(['AA', 'BB', 'CC'], 2), 'capped, the most written first');
        $this->assertSame(['xd', 'xe'], $g->languages(['DD', 'EE']), 'a language a twentieth of one small member writes is left out');
        $this->assertSame(['xb', 'xa', 'en'], $g->languagesOf('BB'));
    }

    public function test_a_groups_country_for_a_language_is_the_member_where_most_write_it(): void
    {
        $g = self::world();
        $this->assertSame('CC', $g->countryFor(['AA', 'BB', 'CC'], 'en'), 'CC: 4.75 people, BB: 2');
        $this->assertSame('CC', $g->countryFor(['AA', 'BB', 'CC'], 'en-GB'));
        $this->assertSame('AA', $g->countryFor(['AA', 'BB', 'CC'], 'xa'));
        $this->assertNull($g->countryFor(['AA', 'BB'], 'xd'), 'no member writes it');
        $this->assertSame('DD', $g->homeOf('xd'), 'among all countries');
    }

    public function test_a_searchs_sources_languages_when_its_place_is_a_group_the_requests_own_first(): void
    {
        $g = self::world();
        $this->assertSame(['en', 'xa', 'xb'], $g->sourceLanguages(['serp_location' => ['the union'], 'request_language' => 'en', 'languages' => ['en']]));
        $this->assertSame(['xd', 'xa'], $g->sourceLanguages(['location' => 'Alpha, Delta', 'languages' => ['xd']], 2));
        $this->assertNull($g->sourceLanguages(['serp_location' => 'Alpha', 'languages' => ['xa']]), 'one country: the draft\'s own languages stand');
        $this->assertNull($g->sourceLanguages(['languages' => ['en']]), 'no place');
    }

    public function test_the_shipped_data_reads_the_european_union_and_its_languages(): void
    {
        $g = CountryGroups::standard();
        foreach (['European Union', 'EU countries', 'the EU', 'EU member states', ['European Union']] as $place) {
            $m = $g->members($place);
            $this->assertNotNull($m, json_encode($place));
            $this->assertCount(27, $m);
            $this->assertSame('DE', $m[0], 'the most populous first');
        }
        $eu = $g->members('European Union');
        $this->assertSame(['de', 'fr', 'it', 'es', 'pl', 'nl', 'ro', 'sv'], $g->languages($eu));
        $this->assertSame(['en', 'de', 'fr', 'it', 'es', 'pl', 'nl', 'ro'],
            $g->sourceLanguages(['serp_location' => ['European Union'], 'serp_lang' => 'en', 'request_language' => 'en', 'languages' => ['en']]),
            'the case of search 52a7da2e03f4deb1: English only before');
        $this->assertSame('IE', $g->countryFor($eu, 'en'));
        $this->assertSame('DE', $g->countryFor($eu, 'de'));
        $this->assertSame('FR', $g->countryFor($eu, 'fr'));
        $this->assertSame(['no'], $g->languagesOf('NO'), 'a written form of a language is that language');
        $this->assertNotNull($g->members('the Nordics'));
        $this->assertNotNull($g->members('DACH'));
        $this->assertNotNull($g->members('Latin America'));
        $this->assertNull($g->members('Lisbon, Portugal'));
        $this->assertNull($g->members('United States'));
        $this->assertTrue($g->noPlace('Worldwide'));
        $this->assertSame('US', $g->homeOf('en'));
        $this->assertSame('DE', $g->homeOf('de'));
    }

    public function test_every_country_of_the_vocabulary_has_its_languages_and_every_groups_member_is_a_country(): void
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/country_languages.json'), true);
        $vocabulary = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/countries.json'), true);
        $this->assertSame(array_keys($vocabulary['countries']), array_keys($data['countries']));
        foreach ($data['countries'] as $code => $c) {
            $this->assertNotSame([], $c['languages'], "$code has a language");
        }
        foreach ($data['groups'] as $name => $group) {
            $this->assertNotSame([], $group['names'], $name);
            foreach ($group['countries'] as $m) { $this->assertArrayHasKey($m, $vocabulary['countries'], "$name: $m"); }
        }
    }
}
