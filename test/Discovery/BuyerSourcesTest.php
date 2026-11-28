<?php
namespace Test\Discovery;

use App\Lib\Harvester\Discovery\BuyerSources;
use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\{JobConfig, Parked, Planner};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Understanding\Assignment;
use PHPUnit\Framework\TestCase;

/**
 * Where the users or buyers of a product or category are named (the parked change buyer_sources, with relation_direction):
 * the plan searches the subject's sellers first and reads their customer pages, job ads, usage directories and public
 * mentions; each row carries the page's words naming it a user. Off, or with relation_direction off, every prompt and plan
 * is as before. The leads search 49adfae16af5bead's shape (made-up names): rows that use web data APIs, never their sellers.
 */
final class BuyerSourcesTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void { $this->clearSwitches(); }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
    }

    private const USERS = ['word' => 'users', 'direction' => Assignment::OTHER_KIND, 'subject' => 'web data APIs'];

    private static function config(array $sources = []): JobConfig
    {
        return JobConfig::fromArray(['objective' => 'Companies that use web data APIs, with their name and website',
            'schema' => [['name' => 'company_name', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'website', 'type' => 'url']],
            'sources' => ['mode' => 'search', 'entity_type' => 'company', 'relation' => self::USERS, 'languages' => ['en']] + $sources]);
    }

    public function test_it_applies_only_on_with_relation_direction_to_rows_on_the_other_side_of_the_subject(): void
    {
        $sources = self::config()->sources();
        $this->assertFalse(BuyerSources::applies($sources), 'off: nothing changes');
        putenv(Parked::ENV . '=buyer_sources');
        $this->assertFalse(BuyerSources::applies($sources), 'without relation_direction the request has no relation to read');
        putenv(Parked::ENV . '=relation_direction,buyer_sources');
        $this->assertSame(['word' => 'users', 'subject' => 'web data APIs'], BuyerSources::relation($sources));
        // A same-kind relation (competitors) or a kind asked alone is never planned so.
        $this->assertFalse(BuyerSources::applies(['entity_type' => 'competitor', 'relation' => ['word' => 'competitors', 'direction' => Assignment::SAME_KIND, 'subject' => 'Name']]));
        $this->assertFalse(BuyerSources::applies(['entity_type' => 'dentist']));
    }

    public function test_a_sellers_customer_pages_are_searched_on_its_own_site_in_english_and_the_searchs_language(): void
    {
        $this->assertSame('site:vendor-a.test (customers OR "case studies" OR "customer stories")', BuyerSources::customerQuery('www.vendor-a.test'));
        $this->assertSame('site:vendor-a.test (customers OR "case studies" OR "customer stories" OR clients OR "cas clients" OR témoignages)',
            BuyerSources::customerQuery('https://vendor-a.test/pricing', ['fr', 'en']));
        $this->assertSame('vendor', BuyerSources::siteName('app.vendor.co.uk'));
        // A platform that reviews, compares or discusses products is never a seller (buyer_sources.json platforms).
        $this->assertTrue(BuyerSources::isPlatform('https://www.g2.com/categories/data-extraction'));
        $this->assertTrue(BuyerSources::isPlatform('en.wikipedia.org'));
        $this->assertFalse(BuyerSources::isPlatform('https://vendor-a.test/'));
        $this->assertSame('datagrid', BuyerSources::siteName('data-grid.io'));
    }

    public function test_the_seller_on_its_own_customer_page_is_never_a_row_and_its_customers_are(): void
    {
        $this->assertTrue(BuyerSources::isVendor(['company_name' => 'Acme', 'website' => 'https://www.vendor-a.test/'], 'vendor-a.test', 'company_name'));
        $this->assertTrue(BuyerSources::isVendor(['company_name' => 'Vendor A'], 'vendor-a.test', 'company_name'), 'its name is its site\'s name');
        $this->assertTrue(BuyerSources::isVendor(['company_name' => 'x', 'website' => 'docs.vendor-a.test'], 'vendor-a.test', 'company_name'));
        $this->assertFalse(BuyerSources::isVendor(['company_name' => 'Acme Retail', 'website' => 'https://acme-retail.test'], 'vendor-a.test', 'company_name'));
        $this->assertFalse(BuyerSources::isVendor(['company_name' => 'Vendor Analytics'], 'vendor-a.test', 'company_name'), 'a name that only starts like it');
    }

    public function test_a_quote_is_evidence_only_when_the_page_holds_it_and_a_job_ad_quotes_the_sentence_naming_the_tool(): void
    {
        $page = "## Customers\n\n**Acme Retail** — \"We use *Vendor A*'s API to track 40,000 prices a day.\"\n";
        $this->assertTrue(BuyerSources::onPage("We use Vendor A's API to track 40,000 prices a day", $page), 'markup, quotes and case aside');
        $this->assertFalse(BuyerSources::onPage('Acme Retail relies on Vendor A for all its data', $page));
        $this->assertFalse(BuyerSources::onPage('', $page));
        $ad = "Data Engineer at Shopline. You will build our pipelines. Experience with Gridscrape and Python is required. Remote.";
        $this->assertSame('Experience with Gridscrape and Python is required.', BuyerSources::jobQuote('Data Engineer', $ad, 'gridscrape python'));
        $this->assertSame('Experience with Gridscrape and Python is required.', BuyerSources::jobQuote('Data Engineer', $ad, 'Gridscrape developer'), 'its longest word, when no sentence has them all');
        $this->assertSame('', BuyerSources::jobQuote('Data Engineer', 'You will build our pipelines.', 'Gridscrape'));
    }

    public function test_a_job_ads_row_carries_the_sentence_naming_the_tool_only_when_asked(): void
    {
        $job = ['title' => 'Data Engineer', 'company' => 'Shopline', 'location' => 'Remote', 'link' => 'https://jobs.test/1', 'jobs' => true,
            'description' => 'You will build our pipelines. Experience with Gridscrape is a must.'];
        $rows = new \App\Lib\Harvester\Discovery\CandidateRows(static fn() => null);
        $rows->useSchema([new \App\Lib\Harvester\Field('company', 'string', true, role: 'identity'), new \App\Lib\Harvester\Field('location', 'string')]);
        $this->assertArrayNotHasKey('relation_quote', $rows->serpRows('jobs', [$job], 'Gridscrape')[0]['provenance']);
        $rows->quoteJobs(true);
        $out = $rows->serpRows('jobs', [$job], 'Gridscrape');
        $this->assertSame('Experience with Gridscrape is a must.', $out[0]['provenance']['relation_quote']);
        $this->assertSame('Shopline', $out[0]['data']['company']);
        $this->assertArrayNotHasKey('__relation_quote', $out[0]['data']);
    }

    public function test_the_planner_plans_where_buyers_are_named_only_on_and_finds_the_sellers_first(): void
    {
        $answer = ['seed_queries' => ['companies using Gridscrape'], 'vendor_queries' => ['web data API providers', 'web data API providers', 'scraping API vendors'],
            'serp_inputs' => [['query' => 'Gridscrape engineer', 'search_type' => 'jobs']]];
        // Off: the prompt, the schema and the plan as before (no vendor searches, even when an answer had some).
        $llm = (new FakeLlm())->pushExtract($answer);
        $off = (new Planner($llm, 'm'))->plan(self::config());
        $this->assertStringNotContainsString('BUYER SOURCES', $llm->calls[0]['messages'][0]['content']);
        $this->assertArrayNotHasKey('vendor_queries', $llm->calls[0]['schema']['properties']);
        $this->assertSame(['companies using Gridscrape', ['query' => 'Gridscrape engineer', 'params' => ['search_type' => 'jobs']]], $off->seedQueries);

        putenv(Parked::ENV . '=relation_direction,buyer_sources');
        $llm = (new FakeLlm())->pushExtract($answer);
        $on = (new Planner($llm, 'm'))->plan(self::config());
        $system = $llm->calls[0]['messages'][0]['content'];
        $this->assertStringContainsString('BUYER SOURCES', $system);
        foreach (['vendor_queries', 'customer, case-study and testimonial pages', 'search_type "jobs"', 'technology-usage directories', 'engineering blogs'] as $said) {
            $this->assertStringContainsString($said, $system);
        }
        $this->assertArrayHasKey('vendor_queries', $llm->calls[0]['schema']['properties']);
        // The sellers' searches first (each once), as searches whose results are sellers; then the plan's own.
        $this->assertSame([
            ['query' => 'web data API providers', 'params' => BuyerSources::VENDORS],
            ['query' => 'scraping API vendors', 'params' => BuyerSources::VENDORS],
            'companies using Gridscrape',
            ['query' => 'Gridscrape engineer', 'params' => ['search_type' => 'jobs']],
        ], $on->seedQueries);
    }

    public function test_a_named_subjects_own_site_is_searched_for_its_customer_pages(): void
    {
        putenv(Parked::ENV . '=relation_direction,buyer_sources');
        $understanding = ['kind' => 'company', 'relation' => 'customers', 'subject' => 'Gridscrape', 'direction' => Assignment::OTHER_KIND, 'confidence' => 'high',
            'facts' => [['name' => 'Gridscrape', 'fact' => 'a web data API', 'url' => 'https://www.gridscrape.test/about', 'own_site' => true]]];
        $llm = (new FakeLlm())->pushExtract(['seed_queries' => []]);
        $plan = (new Planner($llm, 'm'))->plan(self::config(['understanding' => $understanding, 'exclude_hosts' => ['gridscrape.test']]));
        $this->assertSame([['query' => 'site:gridscrape.test (customers OR "case studies" OR "customer stories")', 'params' => ['vendor' => 'gridscrape.test', 'search_type' => 'search']]],
            $plan->seedQueries);
    }

    public function test_the_reader_quotes_each_entrys_evidence_only_when_asked(): void
    {
        $page = 'Acme Retail uses Gridscrape to track prices.';
        $llm = (new FakeLlm())->pushExtract(['rows' => [['company_name' => 'Acme Retail', '_relation_quote' => 'Acme Retail uses Gridscrape to track prices.']]])
            ->pushExtract(['rows' => []])->pushExtract(['company_name' => 'Acme Retail', '_relation_quote' => 'uses Gridscrape'])->pushExtract(['rows' => []]);
        $reader = new LlmExtractor($llm, 'm');
        $rows = $reader->rows($page, ['company_name'], 'https://vendor.test/customers', 'company', [], ['word' => 'users', 'subject' => 'Gridscrape']);
        $this->assertSame('Acme Retail uses Gridscrape to track prices.', $rows[0]['_relation_quote']);
        $this->assertStringContainsString('RELATION: the rows are users of Gridscrape. In _relation_quote, copy exactly', $llm->calls[0]['messages'][0]['content']);
        $this->assertArrayHasKey('_relation_quote', $llm->calls[0]['schema']['properties']['rows']['items']['properties']);
        $reader->rows($page, ['company_name'], 'https://vendor.test/customers', 'company');
        $this->assertStringNotContainsString('RELATION', $llm->calls[1]['messages'][0]['content'], 'not asked: the prompt as it was');
        $this->assertArrayNotHasKey('_relation_quote', $llm->calls[1]['schema']['properties']['rows']['items']['properties']);
        $rec = $reader->record($page, ['company_name'], 'https://acme.test/', 'company', [], ['word' => 'users', 'subject' => 'Gridscrape']);
        $this->assertSame(['company_name' => 'Acme Retail', '_relation_quote' => 'uses Gridscrape'], $rec);
        $this->assertStringContainsString('this record itself uses', $llm->calls[2]['messages'][0]['content']);
    }
}
