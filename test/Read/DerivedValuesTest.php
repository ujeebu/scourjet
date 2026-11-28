<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\DerivedValues;
use PHPUnit\Framework\TestCase;

/** Values computed or borrowed, never stored as fact. Fixtures are made up. */
final class DerivedValuesTest extends TestCase
{
    public function test_a_region_the_request_names_is_no_country_of_the_entity(): void
    {
        $types = ['name' => 'string', 'country' => 'string'];
        $this->assertSame(['country' => 'restates_scope'], DerivedValues::of(['name' => 'Expo', 'country' => 'Europe'], $types, '', 'Tech conferences in Europe in 2027'));
        $this->assertSame([], DerivedValues::of(['name' => 'Expo', 'country' => 'Germany'], $types, '', 'Tech conferences in Europe in 2027'));
    }

    public function test_a_year_copied_from_the_one_date_a_page_shows_is_no_year(): void
    {
        $types = ['title' => 'string', 'year' => 'number', 'published' => 'date'];
        $v = ['title' => 'A paper', 'year' => '2026', 'published' => '2026-10-13'];
        $this->assertSame(['year' => 'year_of_a_date'], DerivedValues::of($v, $types, '<p>A paper. Published: 13 October 2026</p>', ''));
        $this->assertSame([], DerivedValues::of($v, $types, '<p>A paper. Published: 13 October 2026. Journal 19, 37 (2026)</p>', ''), 'the page gives the year on its own');
    }

    public function test_a_place_of_the_request_in_a_column_of_no_place_is_a_label_not_the_entitys_value(): void
    {
        $types = ['buyer' => 'string', 'country' => 'string', 'company' => 'string'];
        $this->assertSame(['buyer' => 'restates_scope'],
            \App\Lib\Harvester\Read\DerivedValues::of(['buyer' => 'Canada', 'country' => 'Canada', 'company' => 'Acme'], $types, '', 'Open public IT tenders in Canada'));
        $jobs = ['job_title' => 'string', 'company' => 'string'];
        $this->assertSame([], \App\Lib\Harvester\Read\DerivedValues::of(['job_title' => 'Senior Software Engineer (US/Canada)', 'company' => 'GT'], $jobs, '',
            'Remote software engineering jobs open to candidates in the US or Canada'), 'a title naming a place, or a company\'s initials, is the entity\'s own');
    }

    public function test_an_address_that_writes_only_places_is_incomplete(): void
    {
        $types = ['address' => 'string', 'cuisine' => 'string'];
        foreach (['Lyon', 'Lyon, France', 'Bergen, Norway'] as $v) {
            $this->assertSame(['address' => 'place_only_address'], \App\Lib\Harvester\Read\DerivedValues::of(['address' => $v], $types, '', 'Chartered accountants in Lyon'), $v);
        }
        $this->assertSame([], \App\Lib\Harvester\Read\DerivedValues::of(['address' => '87 Rue de Seze, 69006 Lyon'], $types, '', 'Chartered accountants in Lyon'));
        $this->assertSame([], \App\Lib\Harvester\Read\DerivedValues::of(['address' => 'Derb Sidi Bouloukat, Medina', 'cuisine' => 'Moroccan'], $types, '', 'Restaurants in Marrakech'));
    }
}
