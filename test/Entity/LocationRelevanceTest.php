<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\LocationRelevance;
use PHPUnit\Framework\TestCase;

/**
 * Whether a row's own evidence places it in the search's location, in another country, or
 * says too little. Fixtures are made up; hosts are example hosts.
 */
final class LocationRelevanceTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone'],
        ['name' => 'website', 'type' => 'url'],
        ['name' => 'address', 'type' => 'address'],
    ];

    private static function row(string $id, array $fields, string $url, array $more = []): DatasetRow
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url] + $more;
        $fs = [];
        foreach ($fields as $k => $v) { $fs[$k] = [['value' => $v, 'host' => $host, 'url' => $url]]; }
        return new DatasetRow($id, 'ds', 1, $fields, $seen, [], 50, 'pending', null, 'k:' . $id, $fs, [$seen]);
    }

    private static function relevance(array $rows, mixed $location = 'Morocco', string $objective = 'Find workshops', ?callable $page = null, array $schema = self::SCHEMA): ?LocationRelevance
    {
        return LocationRelevance::forSearch($location, $objective, $schema, $rows, $page);
    }

    public function test_no_location_means_no_relevance_check(): void
    {
        $this->assertNull(self::relevance([], null, 'Find workshops with a phone'));
        $this->assertNull(self::relevance([], '', 'Find workshops in a city'));
    }

    public function test_the_location_comes_from_the_search_or_else_the_prompt(): void
    {
        $this->assertSame(['MA'], self::relevance([], 'MA')->targets());
        $r = self::relevance([], null, 'Collect bakeries operating in Portugal with their phone');
        $this->assertSame(['PT'], $r->targets());
        $this->assertSame('Portugal', $r->label());
    }

    public function test_a_phone_in_the_search_country_keeps_the_row_whatever_else_it_shows(): void
    {
        $row = self::row('a', ['name' => 'Atelier Nord', 'phone' => '0522 12 34 56', 'website' => 'https://atelier-nord.fr', 'address' => '3 rue X, Lyon, France'],
            'https://dir.example.fr/annuaire/france/lyon');
        $c = self::relevance([$row])->classify($row);
        $this->assertSame('in', $c['class']);
        $this->assertStringContainsString('phone', implode(' ', $c['evidence']));
    }

    public function test_an_international_phone_of_another_country_is_out(): void
    {
        $row = self::row('a', ['name' => 'Atelier Sud', 'phone' => '+33 4 78 94 58 29'], 'https://dir.example.com/list');
        $c = self::relevance([$row])->classify($row);
        $this->assertSame('out', $c['class']);
        $this->assertSame('FR', $c['country']);
    }

    public function test_a_phone_many_rows_share_is_the_sites_number_and_no_evidence(): void
    {
        $rows = [];
        foreach (['a', 'b', 'c'] as $id) {
            $rows[] = self::row($id, ['name' => "Clinic $id", 'phone' => '+1 888 296 6664'], "https://travel.example.com/centers/morocco/$id");
        }
        $c = self::relevance($rows)->classify($rows[0]);
        $this->assertSame('in', $c['class'], 'the listing names the country; the shared phone counts for nothing');
    }

    public function test_a_foreign_website_alone_is_not_enough(): void
    {
        $row = self::row('a', ['name' => 'Atelier Est', 'website' => 'https://atelier-est.fr'], 'https://dir.example.com/ma/list/3');
        $this->assertSame('unknown', self::relevance([$row])->classify($row)['class']);
    }

    public function test_entity_evidence_outweighs_a_listing_that_names_the_country(): void
    {
        $row = self::row('a', ['name' => 'Atelier Ouest', 'website' => 'https://atelier-ouest.fr', 'phone' => '04 78 94 58 29'],
            'https://group.example.care/fr/annuaire/maroc---casablanca');
        $c = self::relevance([$row])->classify($row);
        $this->assertSame('out', $c['class']);
        $this->assertSame('FR', $c['country']);
    }

    public function test_an_address_ending_in_another_country_is_out_but_a_street_named_after_one_is_not(): void
    {
        $abroad = self::row('a', ['name' => 'Atelier A', 'address' => '12 Rue Victor Hugo, 69002 Lyon, France'], 'https://dir.example.com/x');
        $street = self::row('b', ['name' => 'Atelier B', 'address' => "14 Rue d'Egypte, Casablanca"], 'https://dir.example.com/y');
        $r = self::relevance([$abroad, $street]);
        $this->assertSame('out', $r->classify($abroad)['class']);
        $this->assertSame('unknown', $r->classify($street)['class']);
    }

    public function test_an_ambiguous_name_never_places_a_row_elsewhere(): void
    {
        $row = self::row('a', ['name' => 'Shop', 'address' => '1 Peachtree St, Atlanta, Georgia'], 'https://dir.example.com/x');
        $this->assertNotSame('out', self::relevance([$row], 'United States')->classify($row)['class']);
    }

    public function test_a_listing_on_a_foreign_domain_that_names_another_country_is_out(): void
    {
        $row = self::row('a', ['name' => 'Atelier C'], 'https://annuaire.example.fr/france/ateliers');
        $c = self::relevance([$row])->classify($row);
        $this->assertSame('out', $c['class']);
    }

    public function test_the_detail_pages_structured_address_is_the_rows_own_evidence(): void
    {
        $html = '<html><head><title>Atelier D</title><script type="application/ld+json">'
            . '{"@type":"LocalBusiness","name":"Atelier D","address":{"@type":"PostalAddress","addressLocality":"Lisboa","addressCountry":"PT"}}'
            . '</script></head><body>x</body></html>';
        $row = self::row('a', ['name' => 'Atelier D'], 'https://dir.example.com/list', ['detail_url' => 'https://dir.example.com/atelier-d']);
        $pages = static fn(string $url): ?string => $url === 'https://dir.example.com/atelier-d' ? $html : null;
        $c = self::relevance([$row], 'Morocco', 'x', $pages)->classify($row);
        $this->assertSame('out', $c['class']);
        $this->assertSame('PT', $c['country']);
    }

    public function test_the_listing_pages_breadcrumbs_place_its_rows(): void
    {
        $html = '<html><head><title>List</title></head><body><nav aria-label="breadcrumb"><ol><li>Home</li><li>Morocco</li><li>Rabat</li></ol></nav></body></html>';
        $row = self::row('a', ['name' => 'Atelier E', 'website' => 'https://atelier-e.fr'], 'https://dir.example.com/list');
        $c = self::relevance([$row], 'Morocco', 'x', static fn(string $url): ?string => $html)->classify($row);
        $this->assertSame('in', $c['class']);
    }

    public function test_the_search_countrys_code_on_a_number_not_valid_there_keeps_nothing_in(): void
    {
        $row = self::row('a', ['name' => 'Atelier F', 'phone' => '+212545694555', 'website' => 'https://atelier-f.fr'],
            'https://dir.example.fr/annuaire/france/lyon');
        $this->assertSame('out', self::relevance([$row])->classify($row)['class'], 'a number the extractor prefixed is no evidence of the country');
    }

    /**
     * A phone refused as no number of the search's country (Validators\PhoneValidator: no value of the row) is still
     * what the page showed: as evidence of where the row is it counts as it did as a value, a national number not valid
     * in the search's country placing it elsewhere. Read from the row's provenance (a listing's read) and its notes (a fill's).
     */
    public function test_a_refused_phone_still_places_the_row(): void
    {
        $base = self::row('a', ['name' => 'Dr Anne Morel'], 'https://annuaire.example.fr/dentistes');
        $this->assertSame('unknown', self::relevance([$base])->classify($base)['class'], 'one listing sign alone: unknown');
        $listing = $base->with(['source' => $base->source + ['not_a_phone' => ['phone' => ['value' => '04 72 44 88 06', 'why' => 'not a valid phone number']]]]);
        $this->assertSame('out', self::relevance([$listing])->classify($listing)['class'], "the listing's refused number is a sign too");
        $fill = $base->with(['notes' => ['not_a_phone' => [['field' => 'phone', 'value' => '04 72 44 88 06', 'why' => 'not a valid phone number', 'url' => 'https://annuaire.example.fr/dr-anne-morel']]]]);
        $this->assertSame('out', self::relevance([$fill])->classify($fill)['class'], "a fill's refused number is a sign too");
    }

    /** @return string the class, or 'none' when the search gets no check */
    private static function cls(mixed $location, string $objective, DatasetRow $row, ?array $rows = null, ?callable $page = null, array $schema = self::SCHEMA): string
    {
        $r = LocationRelevance::forSearch($location, $objective, $schema, $rows ?? [$row], $page);
        return $r === null ? 'none' : $r->classify($row)['class'];
    }

    public function test_a_location_that_does_not_fully_resolve_gets_no_check(): void
    {
        $us = self::row('a', ['name' => 'P', 'phone' => '+1 512 555 0100', 'address' => '1 Congress Ave, Austin, TX 78701, USA'], 'https://dir.example.com/x');
        $this->assertSame('none', self::cls('Austin, TX', 'Find plumbers', $us));
        $this->assertSame('none', self::cls('Los Angeles, CA', 'Find plumbers', $us));
        $this->assertSame('none', self::cls('Gulf', 'Find shops', $us));
        $uk = self::row('b', ['name' => 'Shop', 'phone' => '+44 20 7946 0958', 'website' => 'https://shop.co.uk'], 'https://dir.example.com/x');
        $this->assertSame('in', self::cls('UK', 'Find shops', $uk));
        $this->assertSame('in', self::cls('Europe', 'Find shops', $uk));
        $fr = self::row('c', ['name' => 'Shop', 'phone' => '+33 1 42 68 53 00'], 'https://dir.example.com/x');
        $this->assertSame('in', self::cls('EU', 'Find shops', $fr));
        $tr = self::row('d', ['name' => 'Shop', 'phone' => '+90 212 123 45 67'], 'https://dir.example.com/x');
        $this->assertSame('in', self::cls('Europe', 'Find shops', $tr));
    }

    public function test_prompt_countries_join_the_search_location_and_need_location_wording_alone(): void
    {
        $us = self::row('a', ['name' => 'Shop', 'phone' => '+1 212 555 0100'], 'https://dir.example.com/x');
        $uk = self::row('b', ['name' => 'Shop', 'phone' => '+44 20 7946 0958'], 'https://dir.example.com/x');
        $this->assertSame('in', self::cls(null, 'Find retailers in the USA and UK', $us));
        $this->assertSame('none', self::cls(null, 'Find US and UK retailers of tea', $us));
        $this->assertSame('in', self::cls('US', 'Find retailers in the US and UK', $uk), 'the prompt widens the search location');
        $this->assertSame('in', self::cls('US', 'Find US and UK retailers', $uk), 'a place the prompt names is never cut once a check is active');
        $this->assertSame('in', self::cls('Morocco', 'Moroccan and British retailers', $uk), 'a demonym names its country');
        $fr = self::row('f', ['name' => 'Shop', 'phone' => '+33 1 42 68 53 00'], 'https://dir.example.com/x');
        $this->assertSame('out', self::cls('Morocco', 'Dentists operating in Morocco, excluding France', $fr));
        $this->assertSame('out', self::cls('Morocco', 'Dentists in Morocco trained in France', $fr));
        $r = LocationRelevance::forSearch('US', 'Find retailers in the US and UK', self::SCHEMA, [$uk]);
        $this->assertSame('United States or United Kingdom', $r->label(), 'the label lists every target');
        $paper = self::row('p', ['title' => 'Energy transitions', 'url' => 'https://eprints.example.ac.uk/1'], 'https://www.example.co.uk/england/papers');
        $this->assertSame('none', self::cls(null, 'Collect papers comparing energy policy of Germany and France', $paper, null, null,
            [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'url', 'type' => 'url']]));
    }

    public function test_one_kind_of_evidence_never_outweighs_a_listing_naming_the_country(): void
    {
        $branch = self::row('a', ['name' => 'Clinique Groupe', 'phone' => '+33 1 42 68 53 00'], 'https://www.annuaire.ma/dentistes');
        $this->assertNotSame('out', self::cls('Morocco', 'x', $branch));
    }

    public function test_numbers_that_place_nothing_are_no_evidence(): void
    {
        $a = self::row('a', ['name' => 'Clinic A', 'phone' => '+1 888 296 6664'], 'https://travel.example.com/morocco/x');
        $b = self::row('b', ['name' => 'Clinic B', 'phone' => '+1 888 296 6664'], 'https://travel.example.com/morocco/y');
        $this->assertSame('in', self::cls('Morocco', 'x', $a, [$a, $b]), 'a toll-free number, even on two rows only');
        $two = self::row('c', ['name' => 'Cab', 'phone' => '05 22 23 49 05 / 06 61 23 45 67', 'website' => 'https://cabinet.fr'], 'https://dir.example.com/x');
        $this->assertSame('in', self::cls('Morocco', 'x', $two), 'every number of a multi-number field is read');
        $dash = self::row('d', ['name' => 'Cab', 'phone' => '0522234905 - 0661234567'], 'https://www.annuaire.example.fr/dentistes');
        $this->assertSame('in', self::cls('Morocco', 'x', $dash));
        $invalid = self::row('e', ['name' => 'Cab', 'phone' => '+212545694555', 'website' => 'https://cab.fr'], 'https://dir.example.com/x');
        $this->assertNotSame('in', self::cls('Morocco', 'x', $invalid), "the country's code on a number not valid there is no evidence it is there");
    }

    public function test_a_place_counts_only_when_the_whole_value_or_the_addresss_end_is_a_country(): void
    {
        $schema = [...self::SCHEMA, ['name' => 'city', 'type' => 'string', 'role' => 'locality'], ['name' => 'country', 'type' => 'string']];
        $cases = [
            ['United States', ['city' => 'Panama City']],
            ['United States', ['city' => 'Lebanon']],
            ['United States', ['address' => '1 Main St, Mexico']],
            ['Morocco', ['address' => 'Casablanca, Avenue de France']],
            ['Morocco', ['address' => "Angle Bd Zerktouni, Rue d'Espagne"]],
            ['Europe', ['country' => 'Online (hosted from USA)']],
        ];
        foreach ($cases as [$loc, $f]) {
            $row = self::row('a', ['name' => 'Shop'] + $f, 'https://dir.example.com/x');
            $this->assertNotSame('out', self::cls($loc, 'x', $row, null, null, $schema), json_encode($f));
        }
        $abroad = self::row('b', ['name' => 'Conf', 'country' => 'Japan'], 'https://dir.example.com/x');
        $this->assertSame('out', self::cls('Europe', 'x', $abroad, null, null, $schema));
    }

    public function test_only_the_pages_own_entity_gives_its_structured_address(): void
    {
        $html = '<html><head><title>Dr X - Casablanca</title><script type="application/ld+json">{"@context":"https://schema.org","@type":"WebPage",'
            . '"publisher":{"@type":"Organization","name":"Guide","address":{"@type":"PostalAddress","addressLocality":"Dublin","addressCountry":"IE"}}}</script></head><body></body></html>';
        $row = self::row('a', ['name' => 'Dr X'], 'https://www.guide.example.ma/x', ['detail_url' => 'https://www.guide.example.com/dr-x']);
        $this->assertSame('in', self::cls('Morocco', 'x', $row, null, static fn(string $u): ?string => $u === 'https://www.guide.example.com/dr-x' ? $html : null));
    }

    public function test_the_publishers_or_the_sites_own_structured_address_is_never_the_rows(): void
    {
        $graph = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":['
            . '{"@type":"WebSite","@id":"https://guide.example.com/#site","publisher":{"@id":"https://guide.example.com/#org"}},'
            . '{"@type":"Organization","@id":"https://guide.example.com/#org","name":"Guide","url":"https://guide.example.com/","address":{"@type":"PostalAddress","addressCountry":"IE"}},'
            . '{"@type":"WebPage","@id":"https://guide.example.com/dr-x","isPartOf":{"@id":"https://guide.example.com/#site"}}]}</script>';
        $siteOrg = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"Guide","url":"https://guide.example.com/",'
            . '"address":{"@type":"PostalAddress","addressLocality":"Port Louis","addressCountry":"MU"},"contactPoint":{"@type":"ContactPoint","telephone":"+230 213 4982"}}</script>';
        $own = '<script type="application/ld+json">[{"@type":"Organization","name":"Guide","url":"https://guide.example.com/","address":{"addressCountry":"IE"}},'
            . '{"@type":"Dentist","name":"Dr X","address":{"@type":"PostalAddress","addressCountry":"PT"}}]</script>';
        $row = self::row('a', ['name' => 'Dr X'], 'https://www.guide.example.ma/x', ['detail_url' => 'https://guide.example.com/dr-x']);
        foreach ([$graph, $siteOrg] as $html) {
            $page = static fn(string $u): ?string => $u === 'https://guide.example.com/dr-x' ? "<html><head>$html</head><body>Dr X</body></html>" : null;
            $this->assertSame('in', self::cls('Morocco', 'x', $row, null, $page));
        }
        $page = static fn(string $u): ?string => $u === 'https://guide.example.com/dr-x' ? "<html><head>$own</head><body>Dr X</body></html>" : null;
        $evidence = implode('; ', LocationRelevance::forSearch('Morocco', 'x', self::SCHEMA, [$row], $page)->classify($row)['evidence']);
        $this->assertStringContainsString("its page's address is in PT", $evidence, "the page's own entity");
        $this->assertStringNotContainsString('IE', $evidence, "not the site's organization");
    }

    public function test_a_place_in_a_negated_scope_widens_nothing_and_is_not_in_the_label(): void
    {
        $fr = self::row('f', ['name' => 'Shop', 'phone' => '+33 1 42 68 53 00'], 'https://dir.example.com/x');
        $es = self::row('e', ['name' => 'Shop', 'phone' => '+34 912 34 56 78'], 'https://dir.example.com/x');
        $us = self::row('u', ['name' => 'Shop', 'phone' => '+1 212 555 0100'], 'https://dir.example.com/x');
        $cases = [
            ['Morocco', 'Dentists in Morocco, excluding those in France', $fr],
            ['Morocco', 'Dentists in Morocco, except those based in Spain', $es],
            ['Canada', 'Jobs in Canada for people not living in the USA', $us],
            ['UK', 'Shops in the UK, excluding Ireland and France', $fr],
        ];
        foreach ($cases as [$loc, $prompt, $row]) {
            $r = LocationRelevance::forSearch($loc, $prompt, self::SCHEMA, [$row]);
            $this->assertSame('out', $r->classify($row)['class'], $prompt);
            $this->assertStringNotContainsString(' or ', $r->label(), $prompt);
        }
    }

    /**
     * Where the rows must be is the request reading's row_places when it states them (sources.understanding): the French
     * exhibitors of a show in Las Vegas are checked against France, not the United States the searches run from; a reading that
     * sets no place for the rows ("anywhere") checks none from the search location; a reading without the field, or with places
     * that are not countries, leaves the search location as before.
     */
    public function test_the_rows_place_is_the_readings_row_places_not_where_the_searches_run(): void
    {
        $serp = 'Las Vegas, Nevada, United States';
        $sources = ['serp_location' => $serp, 'understanding' => ['kind' => 'exhibitor', 'row_places' => ['France']]];
        $this->assertSame(['France'], LocationRelevance::rowsPlace($sources));
        $this->assertSame([], LocationRelevance::rowsPlace(['understanding' => ['kind' => 'x', 'row_places' => 'anywhere']] + $sources));
        $this->assertSame($serp, LocationRelevance::rowsPlace(['serp_location' => $serp, 'understanding' => ['kind' => 'exhibitor']]));
        $this->assertSame($serp, LocationRelevance::rowsPlace(['serp_location' => $serp, 'understanding' => ['kind' => 'x', 'row_places' => ['Las Vegas']]]));
        $this->assertNull(LocationRelevance::rowsPlace([]));

        $schema = [['name' => 'Entreprise', 'type' => 'string', 'role' => 'identity'], ['name' => 'Pays', 'type' => 'string']];
        $us = self::row('a', ['Entreprise' => 'Acme Robotics', 'Pays' => 'United States'], 'https://exhibitors.example.com/list');
        $fr = self::row('b', ['Entreprise' => 'Atelier Nord', 'Pays' => 'France'], 'https://exhibitors.example.com/list');
        $objective = 'Exposants français au CES 2027 à Las Vegas, avec site web';
        $r = LocationRelevance::forSearch(LocationRelevance::rowsPlace($sources), $objective, $schema, [$us, $fr]);
        $this->assertSame(['FR'], $r->targets());
        $this->assertSame('France', $r->label());
        $this->assertSame('out', $r->classify($us)['class']);
        $this->assertSame('in', $r->classify($fr)['class']);
        $before = LocationRelevance::forSearch($serp, $objective, $schema, [$us, $fr]);
        $this->assertContains('US', $before->targets(), 'the search location as the rows\' place took the US exhibitors in');
    }
}
