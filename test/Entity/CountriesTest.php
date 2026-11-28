<?php
namespace Test\Entity;

use App\Lib\Harvester\Entity\Countries;
use PHPUnit\Framework\TestCase;

/** The country vocabulary read from app/Config/countries.json: names in several languages, domains, regions. */
final class CountriesTest extends TestCase
{
    public function test_a_location_names_countries_by_code_name_or_region_in_any_main_language(): void
    {
        $c = Countries::standard();
        $this->assertSame(['FR'], $c->codesOf('fr'));
        $this->assertSame(['DE'], $c->codesOf('Allemagne'));
        $this->assertSame(['ES', 'PT'], $c->codesOf(['España', 'Portugal']));
        $this->assertSame(['US', 'CA'], $c->codesOf('United States, Canada'));
        $europe = $c->codesOf('Europe');
        $this->assertContains('FR', $europe);
        $this->assertContains('PL', $europe);
        $this->assertNotContains('US', $europe);
        $this->assertSame([], $c->codesOf('Atlantis'));
    }

    public function test_text_is_read_for_whole_country_names_longest_first(): void
    {
        $c = Countries::standard();
        $codes = static fn(string $t): array => array_column($c->inText($t), 'code');
        $this->assertSame(['FR'], $codes('12 rue Victor Hugo, 69002 Lyon, France'));
        $this->assertSame(['PG'], $codes('Port Moresby, Papua New Guinea'));
        $this->assertSame(['DE'], $codes('Berlin, Deutschland'));
        $this->assertSame(['EG'], $codes('القاهرة، مصر'));
        $this->assertSame([], $codes('Santa Fe, New Mexico'), 'a name after "new" is another place');
        $this->assertSame([], $codes('Francesca Rossi'), 'only whole tokens');
        $georgia = $c->inText('Atlanta, Georgia');
        $this->assertTrue($georgia[0]['ambiguous']);
    }

    public function test_a_country_code_domain_names_its_country_and_a_generic_one_none(): void
    {
        $c = Countries::standard();
        $this->assertSame('FR', $c->ofHost('www.cabinet.fr'));
        $this->assertSame('GB', $c->ofHost('shop.example.co.uk'));
        $this->assertNull($c->ofHost('example.com'));
        $this->assertNull($c->ofHost('startup.io'), 'a country code used as a generic domain');
    }

    public function test_a_location_resolves_only_when_every_part_is_a_known_code_country_or_region(): void
    {
        $c = Countries::standard();
        $this->assertSame(['GB'], $c->resolve('UK'), 'an alias of a code');
        $this->assertSame(['GR'], $c->resolve('EL'));
        $eu = $c->resolve('EU');
        $this->assertContains('FR', $eu);
        $this->assertContains('CY', $eu);
        $this->assertNotContains('GB', $eu);
        $this->assertNull($c->resolve('Austin, TX'), 'a city and a state: not a country');
        $this->assertNull($c->resolve('Los Angeles, CA'), 'CA is a code, but Los Angeles names nothing known: unresolved as a whole');
        $this->assertNull($c->resolve('Gulf'));
        $this->assertNull($c->resolve('ZZ'), 'an unassigned code');
        $this->assertSame(['MA'], $c->resolve(['Morocco']));
        $this->assertSame([], $c->resolve(''), 'no location');
        $this->assertSame([], $c->resolve(null));
    }

    public function test_europe_also_holds_the_transcontinental_countries_by_data(): void
    {
        $europe = Countries::standard()->resolve('Europe');
        foreach (['TR', 'CY', 'GE', 'FR', 'GB'] as $code) { $this->assertContains($code, $europe); }
        $this->assertNotContains('US', $europe);
    }

    public function test_a_prompt_names_a_location_only_with_location_wording(): void
    {
        $c = Countries::standard();
        $this->assertSame(['MA'], $c->locationsIn('Collect dentists operating in Morocco, with their phone'));
        $this->assertSame(['US', 'GB'], $c->locationsIn('Find retailers in the USA and UK'));
        $this->assertSame(['US', 'CA'], $c->locationsIn('Remote jobs based in the US or Canada'));
        $this->assertSame(['FR'], $c->locationsIn('Trouver des boulangeries en France'));
        $this->assertSame([], $c->locationsIn('Collect papers comparing energy policy of Germany and France'));
        $this->assertSame([], $c->locationsIn('Find US and UK retailers of tea'), 'no location wording: not taken');
        $this->assertSame([], $c->locationsIn('Show us the best tea shops'), 'lower-case us is a word');
        $this->assertContains('DE', $c->locationsIn('Tech conferences in Europe in 2027'));
    }

    public function test_location_wording_after_a_negation_or_a_qualifier_names_no_location(): void
    {
        $c = Countries::standard();
        $this->assertSame(['MA'], $c->locationsIn('Dentists operating in Morocco, excluding France'));
        $this->assertSame(['MA'], $c->locationsIn('Dentists in Morocco trained in France'));
        $this->assertSame([], $c->locationsIn('Restaurants not in France or Spain'));
        $this->assertSame(['PT'], $c->locationsIn('Bakeries in Portugal except in Spain'));
        $this->assertSame(['FR'], $c->locationsIn('Boulangeries en France sauf en Belgique'));
    }

    public function test_an_ambiguous_name_alone_is_no_location(): void
    {
        $c = Countries::standard();
        $this->assertNull($c->resolve('Georgia'));
        $this->assertNull($c->resolve('Jordan'));
        $this->assertNull($c->resolve('Jersey'));
        $this->assertSame(['GE'], $c->resolve('GE'), 'its code is not ambiguous');
        $this->assertContains('GE', $c->resolve('Georgia, Europe') ?? [], 'a region part tells which');
    }

    public function test_a_city_region_country_location_resolves_to_its_country(): void
    {
        $c = Countries::standard();
        $this->assertSame(['MA'], $c->resolve('Casablanca, Casablanca-Settat, Morocco'));
        $this->assertSame(['MA'], $c->resolve('Casablanca, Morocco'));
        $this->assertNull($c->resolve('Los Angeles, CA'), 'a two-letter last part is no country name');
        $this->assertNull($c->resolve('Tbilisi, Georgia'), 'an ambiguous country part');
        $this->assertNull($c->resolve('Austin, TX'));
    }

    public function test_the_places_a_prompt_names_and_those_it_puts_out_of_scope(): void
    {
        $c = Countries::standard();
        $p = $c->placesIn('Moroccan and French dentists, excluding those in Spain');
        $this->assertSame([], $p['located'], 'no location wording: no location set');
        $this->assertSame(['MA', 'FR'], $p['named'], 'demonyms name their countries');
        $this->assertSame(['ES'], $p['negated']);
        $this->assertSame(['ES'], $c->placesIn('Dentists in Morocco, except those based in Spain')['negated']);
        $this->assertSame(['US'], $c->placesIn('Jobs in Canada for people not living in the USA')['negated']);
        $this->assertSame(['IE', 'FR'], $c->placesIn('Shops in the UK, excluding Ireland and France')['negated']);
        $this->assertSame(['FR'], $c->placesIn('Dentists in Morocco who did not study in France')['negated']);
        $kept = $c->placesIn('Dentists in Morocco, excluding children; clinics in France too');
        $this->assertContains('FR', $kept['located'], 'a clause break ends the negated scope');
        $this->assertSame(['MA', 'FR'], $c->placesIn('Dentistes marocains et médecins français')['named'], 'demonyms in several languages');
        $this->assertSame(['BR'], $c->placesIn('Dentistas no Brasil')['located'], 'a word that is a negation in one language and "in the" in another');
        $this->assertSame(['PT'], $c->placesIn('Médicos en España, no en Portugal')['negated']);
    }
}
