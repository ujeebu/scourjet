<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\PageCountry;
use PHPUnit\Framework\TestCase;

/**
 * The country a page is read from (operator 2026-11-23: use the providers' geo targeting when a page needs a country): its
 * host's country-code domain, else the search's one country, none when that is the provider's default exit; the ccTLDs
 * used as generic and the default exit are data (cctld-countries.json, providers.yml), never code.
 */
final class PageCountryTest extends TestCase
{
    private static function at(mixed $place, string $objective = '', ?string $exit = 'US'): PageCountry
    {
        return PageCountry::forSearch($place === null ? [] : ['serp_location' => $place], $objective, $exit);
    }

    public function test_a_country_code_domain_names_its_country(): void
    {
        $pc = self::at(null);
        $this->assertSame('GB', $pc->of('https://www.shop.example.co.uk/basket'));
        $this->assertSame('GB', $pc->of('https://example.uk/'));
        $this->assertSame('DE', $pc->of('https://shop.example.de/p/1'));
        $this->assertSame('MA', $pc->of('https://annuaire.example.ma/dentistes'));
        $this->assertSame('FR', $pc->of('example.fr/listing'), 'an address written without its scheme');
        $this->assertNull($pc->of('https://example.com/'), 'a generic host in a search with no place: none');
        $this->assertNull($pc->of('not a url'));
    }

    public function test_a_ccTLD_used_generically_names_no_country(): void
    {
        $pc = self::at(null);
        foreach (['io', 'co', 'ai', 'tv', 'me', 'fm', 'ly', 'gg'] as $tld) {
            $this->assertNull($pc->hostCountry("startup.$tld"), ".$tld is used worldwide");
            $this->assertNull($pc->of("https://startup.$tld/"));
        }
        $this->assertNull($pc->hostCountry('agency.eu'), 'a region, not one country');
        $this->assertNull($pc->hostCountry('tool.app'), 'a generic domain');
        $this->assertNull($pc->hostCountry('example.com'));
        $this->assertNull($pc->hostCountry('localhost'));
    }

    public function test_a_generic_host_is_read_from_the_search_s_one_country(): void
    {
        $morocco = self::at('Morocco');
        $this->assertSame('MA', $morocco->searchCountry());
        $this->assertSame('MA', $morocco->of('https://clinic.example.com/contact'));
        $this->assertSame('MA', $morocco->of('https://startup.io/'), 'a generic ccTLD is a generic host');
        $this->assertSame('GB', $morocco->of('https://shop.example.co.uk/'), 'the host\'s own country first');
        $this->assertSame('FR', self::at('Lyon, France')->of('https://example.org/'));
        $this->assertSame('MA', self::at('MA')->of('https://example.org/'), 'an ISO code');
        $this->assertSame('MA', PageCountry::forSearch(['location' => 'Morocco'])->of('https://example.org/'), 'the caller\'s place when no search place');
        $this->assertSame('PT', self::at(null, 'Bakeries operating in Portugal')->of('https://example.org/'),
            'a search with no place: the country its request names with location wording');
        $this->assertNull(self::at(null, 'Papers comparing Germany and France')->of('https://example.org/'), 'a topic is no place');
    }

    public function test_a_search_over_several_countries_or_no_known_one_gives_generic_hosts_none(): void
    {
        foreach ([['United States', 'United Kingdom'], 'US,UK', 'Europe', 'Austin, TX', 'global', ['GB', 'DE']] as $place) {
            $pc = self::at($place);
            $this->assertNull($pc->searchCountry(), json_encode($place));
            $this->assertNull($pc->of('https://example.com/'), json_encode($place));
        }
        $this->assertSame('GB', self::at(['United States', 'United Kingdom'])->of('https://shop.example.co.uk/'), 'a ccTLD still names its country');
    }

    public function test_the_provider_s_default_exit_country_is_sent_as_none(): void
    {
        $us = self::at('United States');
        $this->assertSame('US', $us->searchCountry());
        $this->assertNull($us->of('https://example.com/'), 'read from there anyway');
        $this->assertNull(self::at('Morocco')->of('https://example.us/'), 'a host of the default exit country');
        $this->assertSame('DE', $us->of('https://example.de/'));
        $this->assertSame('US', self::at('United States', '', null)->of('https://example.com/'), 'no default exit known: the country is sent');
        $this->assertSame('US', $us->defaultExit());
    }

    public function test_apply_adds_the_country_and_keeps_one_already_set(): void
    {
        $pc = self::at('Morocco');
        $this->assertSame(['js' => 1, 'proxy_country' => 'MA'], $pc->apply('https://example.com/', ['js' => 1]));
        $this->assertSame(['js' => 1, 'proxy_country' => 'GB'], $pc->apply('https://shop.example.co.uk/', ['js' => 1]));
        $this->assertSame(['proxy_country' => 'FR'], $pc->apply('https://example.com/', ['proxy_country' => 'FR']));
        $this->assertSame(['js' => 1], self::at('United States')->apply('https://example.com/', ['js' => 1]), 'none: the options as they were');
        $this->assertArrayNotHasKey('proxy_type', $pc->apply('https://example.com/', []), 'never a proxy type because of it');
    }

    public function test_a_saved_copy_s_mode_says_its_country(): void
    {
        $this->assertSame(';proxy_country=GB', PageCountry::modeSuffix('gb'));
        $this->assertSame('', PageCountry::modeSuffix(null));
        $this->assertSame('GB', PageCountry::ofMode('markdown-full;js;proxy_country=GB'));
        $this->assertSame('MA', PageCountry::ofMode('enrich;proxy_country=MA'));
        $this->assertNull(PageCountry::ofMode('markdown;js;proxy_type=advanced'));
        $this->assertNull(PageCountry::ofMode('enrich'));
    }

    public function test_the_data_comes_from_the_file_and_the_file_gives_each_generic_domain_its_reason(): void
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/cctld-countries.json'), true);
        $this->assertIsArray($data);
        foreach (['generic', 'not_one_country'] as $part) {
            $this->assertNotEmpty($data[$part]);
            foreach ($data[$part] as $tld => $why) {
                $this->assertMatchesRegularExpression('/^[a-z]{2}$/', (string) $tld);
                $this->assertGreaterThan(20, strlen((string) $why), "$tld has its reason");
                $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}]/u', (string) $why, 'no em or en dash');
            }
        }
        foreach (['io', 'co', 'ai', 'tv', 'me', 'fm'] as $tld) { $this->assertArrayHasKey($tld, $data['generic']); }
        $this->assertSame('GB', $data['domains']['uk'] ?? null);

        // Other data, other answers: nothing is decided in code.
        $own = PageCountry::forSearch([], '', null, null, ['domains' => ['zz' => 'DE'], 'generic' => ['de' => 'made up'], 'not_one_country' => []]);
        $this->assertNull($own->hostCountry('example.de'));
        $this->assertSame('DE', $own->hostCountry('example.zz'));
        $this->assertSame('MA', $own->hostCountry('example.ma'));
    }

    public function test_the_default_exit_comes_from_the_provider_catalog(): void
    {
        $catalog = \App\Lib\Harvester\Provider\ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml');
        $this->assertSame('US', $catalog->instance('ujeebu-prod')->defaultExitCountry);
        $this->assertNull($catalog->instance('scraperapi')->defaultExitCountry, 'not said: every country is sent');
        $this->assertSame('ujeebu-prod', $catalog->lead('scrape', [], [])?->name, 'no key known: the chain\'s first');
        $this->assertSame('scraperapi', $catalog->lead('scrape', [], ['SCRAPERAPI_KEY' => 'k'])?->name, 'the first with its key');
        $this->assertSame('ujeebu-prod', $catalog->lead('scrape', [], ['UJEEBU_QA_KEY' => 'k', 'UJEEBU_USE_QA' => '1', 'UJEEBU_PROD_KEY' => 'k'])?->name,
            'an opt-in instance after the others');
        $this->assertNull(PageCountry::installed(['serp_location' => 'United States'], '', [], [])->of('https://example.com/'), 'Ujeebu leads: US is its default exit');
        $this->assertSame('MA', PageCountry::installed(['serp_location' => 'Morocco'], '', [], [])->of('https://example.com/'));
    }
}
