<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Discovery\CandidateRows;
use App\Lib\Harvester\Entity\AddressCity;
use App\Lib\Harvester\Field;
use PHPUnit\Framework\TestCase;

/**
 * A maps place's city is the one its address names, in a search that asks for a city and no address. Battery run 1: the
 * tea shops' City column was empty on all 40 kept rows (search 64cb8faf2ad9821c), the legal aid organisations' held the
 * whole address (search e1733fa3016d7645). The addresses are the run's.
 */
final class AddressCityTest extends TestCase
{
    public function test_the_city_of_the_runs_maps_addresses(): void
    {
        $this->assertSame('Berlin', AddressCity::of('Alte Schönhauser Str. 50, 10119 Berlin, Deutschland'));
        $this->assertSame('Berlin', AddressCity::of('Niederbarnimstraße 3, 10247 Berlin-Bezirk Friedrichshain-Kreuzberg, Deutschland'));
        $this->assertSame('München', AddressCity::of('Goethestraße 53, 80336 München-Ludwigsvorstadt-Isarvorstadt, Deutschland'));
        $this->assertSame('Wien', AddressCity::of('Mariannengasse 11, 1090 Wien, Österreich'));
        $this->assertSame('Paris', AddressCity::of('34 Rue Guersant, 75017 Paris, France'));
    }

    public function test_the_city_of_other_countries_addresses(): void
    {
        $this->assertSame('Springfield', AddressCity::of('123 Main St, Springfield, IL 62701, United States'));
        $this->assertSame('London', AddressCity::of('10 Downing St, London SW1A 2AA, United Kingdom'));
        $this->assertSame('Amsterdam', AddressCity::of('Science Park 904, 1098 XH Amsterdam, Netherlands'));
        $this->assertSame('Toronto', AddressCity::of('290 Bremner Blvd, Toronto, ON M5V 3L9, Canada'));
        $this->assertSame('Baden-Baden', AddressCity::of('Kaiserallee 1, 76530 Baden-Baden, Deutschland'), 'a city named with a hyphen is no district');
    }

    public function test_an_address_that_names_no_city_plainly_gives_none(): void
    {
        $this->assertNull(AddressCity::of('〒150-0041 東京都渋谷区神南1-22-7 岩本ビルB1F'), 'one part: no street and city to tell apart');
        $this->assertNull(AddressCity::of('Berlin'));
        $this->assertNull(AddressCity::of(''));
    }

    /** @return list<Field> the tea shops search's columns */
    private static function schema(): array
    {
        return [new Field('Shop', role: 'identity'), new Field('Website', 'url'), new Field('City', role: 'contact'), new Field('Price of 100 g green tea (EUR)', 'price')];
    }

    public function test_a_maps_place_fills_the_city_column_with_its_addresss_city(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema(self::schema());
        $out = $rows->serpRows('maps', [['title' => 'P&T - Berlin Mitte', 'website' => 'https://www.paperandtea.de/', 'address' => 'Alte Schönhauser Str. 50, 10119 Berlin, Deutschland',
            'place_url' => 'https://maps.google.com/?cid=1758548805835742259']], 'Teegeschäft Berlin');
        $this->assertSame('Berlin', $out[0]['data']['City'] ?? null);
        $this->assertSame('Alte Schönhauser Str. 50, 10119 Berlin, Deutschland', $out[0]['provenance']['address'], 'the address stays the row\'s evidence');
    }

    public function test_a_city_column_given_the_whole_address_holds_its_city_and_one_given_a_city_keeps_it(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('Organisation', role: 'identity'), new Field('Stadt', role: 'contact')]);
        $out = $rows->serpRows('maps', [
            ['title' => 'Flüchtlingshilfe München e.V.', 'stadt' => 'Goethestraße 53, 80336 München-Ludwigsvorstadt-Isarvorstadt, Deutschland',
                'address' => 'Goethestraße 53, 80336 München-Ludwigsvorstadt-Isarvorstadt, Deutschland'],
            ['title' => 'Refugee Law Clinic', 'stadt' => 'Köln', 'address' => 'Albertus-Magnus-Platz, 50923 Köln, Deutschland'],
        ], 'Flüchtlingsberatung');
        $this->assertSame('München', $out[0]['data']['Stadt'] ?? null);
        $this->assertSame('Köln', $out[1]['data']['Stadt'] ?? null);
    }

    public function test_no_city_column_no_change(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('Name', role: 'identity'), new Field('location')]);
        $out = $rows->serpRows('maps', [['title' => 'Craft AI', 'address' => '34 Rue Guersant, 75017 Paris, France']], 'startup IA');
        $this->assertArrayNotHasKey('City', $out[0]['data']);
        $this->assertNotSame('Paris', $out[0]['data']['location'] ?? null, 'a location column is no city column');
    }
}
