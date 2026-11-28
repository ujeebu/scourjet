<?php
namespace App\Test\Service;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\PlanReading;
use PHPUnit\Framework\TestCase;

/**
 * The plan card's Reading lines say where pages are read from only when a planned source needs a country (operator
 * 2026-11-23: show it where it helps, without clutter): a listing's or a site's own country-code domain, a search's own
 * country for its pages; never the page provider's default exit country (Ujeebu's US), and nothing otherwise.
 */
final class PlanReadingCountryTest extends TestCase
{
    private const SCHEMA = [['name' => 'name', 'type' => 'string']];

    private static function reading(): PlanReading
    {
        return new PlanReading(ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml'), HarvesterConfig::defaults(), []);
    }

    private static function listing(string $page): array
    {
        return ['endpoint' => '/markdown', 'tool' => 'markdown', 'name' => 'Page', 'via' => '', 'page' => $page];
    }

    private static function site(string $host): array
    {
        return ['endpoint' => '/scrape', 'tool' => 'scrape:site_search', 'name' => $host, 'via' => 'its own search', 'page' => ''];
    }

    private const SEARCH = ['endpoint' => '/serp', 'tool' => 'serp:search', 'name' => 'Google Search', 'via' => '', 'page' => ''];

    /** @return list<string> the Reading lines that say where pages are read from */
    private static function countryLines(array $sources, array $search = [], string $objective = ''): array
    {
        return array_values(preg_grep('/^Pages from /', self::reading()->lines([], $sources, self::SCHEMA, $search, $objective)));
    }

    public function test_a_source_on_a_country_s_domain_is_said_after_how_pages_are_fetched(): void
    {
        $lines = self::reading()->lines([], [self::SEARCH, self::listing('annuaire.example.ma/dentistes')], self::SCHEMA);
        $this->assertSame('Searches and pages fetched with Ujeebu, JavaScript when needed', $lines[0]);
        $this->assertSame('Pages from Morocco sites read from Morocco when the provider allows it', $lines[1]);
        $this->assertSame(['Pages from United Kingdom sites read from United Kingdom when the provider allows it'], self::countryLines([self::site('shop.example.co.uk')]));
    }

    public function test_a_search_s_own_country_is_said_for_its_pages(): void
    {
        $this->assertSame(['Pages from Morocco sites read from Morocco when the provider allows it'], self::countryLines([self::SEARCH], ['serp_location' => 'Morocco']));
        $this->assertSame(['Pages from France sites read from France when the provider allows it'], self::countryLines([self::SEARCH], [], 'Bakeries operating in France'));
        $this->assertSame(['Pages from Morocco sites read from Morocco when the provider allows it'], self::countryLines([self::listing('clinic.example.com/list')], ['serp_location' => 'Morocco']),
            'a listing on a generic host is read from the search\'s country too');
    }

    public function test_several_countries_are_named_together(): void
    {
        $this->assertSame(['Pages from United Kingdom and Germany sites read from their own country when the provider allows it'],
            self::countryLines([self::listing('shop.example.co.uk/a'), self::site('shop.example.de'), self::listing('shop.example.co.uk/b')]));
        $many = array_map(static fn(string $tld): array => self::listing("shop.example.$tld/list"), ['fr', 'de', 'es', 'it']);
        $this->assertSame(['Pages from sites of 4 countries read from their own country when the provider allows it'], self::countryLines($many));
    }

    public function test_nothing_is_said_when_no_source_needs_a_country(): void
    {
        $this->assertSame([], self::countryLines([self::SEARCH, self::listing('clinic.example.com/list'), self::site('startup.io')]));
        $this->assertSame([], self::countryLines([self::SEARCH], ['serp_location' => 'United States']), 'the default exit country');
        $this->assertSame([], self::countryLines([self::SEARCH, self::listing('shop.example.us/list')]), 'the default exit country\'s domain');
        $this->assertSame([], self::countryLines([self::SEARCH], ['serp_location' => ['United States', 'United Kingdom']]), 'several countries: none for a search\'s pages');
        foreach (self::reading()->lines([], [self::listing('shop.example.co.uk/a')], self::SCHEMA) as $l) {
            $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', $l);
        }
    }
}
