<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use PHPUnit\Framework\TestCase;

/**
 * The tool knowledge base's catalog: every tool the engine can reach, built from the synced guides
 * (here the bundled snapshot) and the curated file, each figure with where it comes from.
 */
final class ToolCatalogTest extends TestCase
{
    private static function catalog(): ToolCatalog
    {
        return ToolCatalog::fromParts(UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir()), ToolCatalog::curatedFile());
    }

    public function test_every_curated_tool_says_what_it_returns_costs_and_how_the_engine_uses_it(): void
    {
        $c = self::catalog();
        $curated = ToolCatalog::curatedFile()['tools'];
        $this->assertNotEmpty($curated);
        foreach (array_keys($curated) as $id) {
            $t = $c->tool($id);
            $this->assertNotNull($t, $id);
            $this->assertContains($t['returns'], ['rows', 'links', 'page', 'answer', 'free'], $id);
            $this->assertNotSame('', $t['label'], $id);
            $this->assertNotSame('', $t['credits_source'], "$id: a credit figure says where it comes from");
            $this->assertContains($t['engine_use']['status'] ?? null, ['used', 'partly', 'unused'], $id);
            if (($t['engine_use']['status'] ?? '') === 'unused') { $this->assertNotSame('', (string) ($t['engine_use']['why_not'] ?? ''), "$id: unused says why"); }
        }
        // The figures the guides and the API description state, never a guess: a search 5 credits, a resolve free, a page read 10.
        $this->assertSame(5.0, $c->credits('serp:jobs'));
        $this->assertSame(0.0, $c->credits('serp:resolve'));
        $this->assertSame(10.0, $c->credits('markdown'));
        $this->assertSame(25.0, $c->credits('answer:chatgpt'));
    }

    public function test_recipes_and_site_searches_come_from_the_guides_with_their_credits_and_status(): void
    {
        $k = UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir());
        $c = ToolCatalog::fromParts($k, ToolCatalog::curatedFile());
        $tools = $c->tools();
        $recipes = array_filter($tools, static fn(array $t): bool => str_starts_with($t['id'], 'recipe:'));
        $searches = array_filter($tools, static fn(array $t): bool => str_starts_with($t['id'], 'site_search:'));
        $this->assertCount(count($k->recipeNames()), $recipes);
        $this->assertCount(count($k->searchRecipes()), $searches);
        foreach ($searches as $t) {
            $this->assertSame('/scrape', $t['endpoint']);
            $this->assertSame('rows', $t['returns']);
            $this->assertNotSame('', $t['status'], $t['id']);
        }
        $inv = $c->inventory();
        $this->assertSame(count($k->searchRecipes()), array_sum($inv['site_searches']));
        $this->assertSame(count($k->recipeNames()), array_sum(array_map('array_sum', $inv['recipes'])));
    }

    public function test_site_searches_of_a_category_are_the_fillable_ones_of_its_sites_and_country(): void
    {
        $c = self::catalog();
        foreach (array_keys($c->categories()) as $category) {
            foreach ($c->siteSearchesOf($category, 'us') as $sr) {
                $this->assertSame($category, $sr->category);
                $this->assertNotNull(ToolCatalog::queryParam($sr), $sr->domain . ' takes search words');
                $this->assertContains(ToolCatalog::countryOf($sr->domain), [null, 'us'], 'no site of another country');
            }
        }
        $this->assertSame('gb', ToolCatalog::countryOf('homes.example.co.uk'));
        $this->assertSame('de', ToolCatalog::countryOf('shop.example.de'));
        $this->assertNull(ToolCatalog::countryOf('board.example.com'));
        $this->assertNull(ToolCatalog::countryOf('models.example.co'));
    }

    /** @param list<string> $columns name:type */
    private static function schema(array $columns): array
    {
        return array_map(static function (string $c): array { [$n, $t] = array_pad(explode(':', $c, 2), 2, 'string'); return ['name' => $n, 'type' => $t]; }, $columns);
    }

    /** The sources ToolCatalog::matches finds for an assignment, best first. @return list<string> */
    private static function sources(ToolCatalog $c, array $src, array $columns): array
    {
        return array_column($c->matches($src, self::schema($columns)), 'source');
    }

    /**
     * One mechanism for every kind of row: each tool's declared kind of result (the curated `result`
     * and `categories`) against what one row is and the columns asked. The same call picks the jobs
     * search for job postings, the news search for news in a date window, maps for local businesses,
     * the videos search for videos (never for their channels) and the shopping category's recipes and site searches for
     * product prices; nothing in the matching names any of them (the next test reads its code).
     */
    public function test_one_rule_matches_every_kind_of_row_to_the_tools_whose_results_are_that_kind(): void
    {
        $c = self::catalog();
        $jobs = self::sources($c, ['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs']], ['job_title', 'company', 'location', 'salary', 'application_link:url']);
        $this->assertContains('serp:jobs', $jobs);
        $this->assertContains('category:jobs', $jobs);
        $news = self::sources($c, ['entity_type' => 'news article', 'entity_terms' => ['news articles']], ['title', 'outlet', 'publication_date:date', 'link:url']);
        $this->assertContains('serp:news', $news);
        $this->assertContains('extract', $news, 'an article-shaped row: /extract reads its own page');
        $local = self::sources($c, ['entity_type' => 'dentist'], ['name', 'phone:phone', 'address:address', 'website:url']);
        $this->assertContains('serp:maps', $local, 'a phone and an address asked: places, by the columns alone');
        $this->assertContains('category:local', $local);
        // A channel is no video: a videos search's results are videos (63 searches of this server's kept 0 channel rows, 6 more
        // kept 1 in phase 2), so it does not match a channels search; a request for videos still gets it.
        $videos = self::sources($c, ['entity_type' => 'YouTube channel', 'entity_terms' => ['personal finance YouTube channels']], ['channel_name', 'subscriber_count:number', 'channel_link:url']);
        $this->assertNotContains('serp:videos', $videos);
        $this->assertContains('serp:videos', self::sources($c, ['entity_type' => 'tutorial video', 'entity_terms' => ['tutorial videos']], ['title', 'channel', 'video_link:url']));
        $products = self::sources($c, ['entity_type' => 'iphone 17 pro price listing'], ['retailer', 'price:price', 'condition', 'product_link:url']);
        $this->assertSame(['category:ecommerce'], $products, 'a "price listing": the generic head gives "price" its say');
        $this->assertNotEmpty($c->siteSearchesOf('ecommerce', 'us'), 'the shopping category\'s site searches');
        $this->assertNotEmpty($c->listingHostsOf('ecommerce'), 'and its listing recipes\' sites');
        // No specialised source for a kind no tool lists: it is the web's (and an answer engine's).
        $this->assertSame([], self::sources($c, ['entity_type' => 'tech conference'], ['name', 'dates:date', 'city', 'country', 'website:url']));
        $this->assertNotContains('serp:jobs', self::sources($c, ['entity_type' => 'job board', 'entity_terms' => ['job sites']], ['name', 'website:url']), 'a board is not a posting: the head word decides');
        // A request in French: the English entity terms the drafter states tell, whatever the columns are named.
        $this->assertContains('serp:jobs', self::sources($c, ['entity_type' => "offre d'emploi PHP", 'terms' => [['language' => 'en', 'entity' => ['PHP job', 'PHP jobs']]]],
            ['intitule_du_poste', 'entreprise', 'lieu', 'lien:url']));
        // The kind of row outcomes are kept under: one key, the head word of the drafter's English term, whatever the columns.
        $this->assertSame('head:job', $c->kindOf(['entity_type' => 'remote PHP job'], self::schema(['job_title', 'company', 'salary'])));
        $this->assertSame('head:conference', $c->kindOf(['entity_type' => 'tech conference'], self::schema(['name'])));
    }

    public function test_the_matching_code_names_no_kind_of_row_tool_or_site(): void
    {
        $root = dirname(__DIR__, 2);
        $code = static fn(string $f): string => implode('', array_map(static fn($t) => is_array($t) ? (in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? '' : $t[1]) : $t,
            token_get_all((string) file_get_contents("$root/$f"))));
        foreach (['app/Lib/Harvester/Knowledge/ToolCatalog.php', 'app/Lib/Harvester/Discovery/ToolPolicy.php', 'app/Lib/Harvester/Knowledge/ToolOutcomes.php'] as $f) {
            $src = $code($f);
            foreach (["'jobs'", "'news'", "'maps'", "'videos'", "'images'", "'ecommerce'", "'local'", "'job'", "'posting'", "'serp:jobs'", "'serp:maps'", "'serp:news'", "'serp:videos'", "'chatgpt'", "'gemini'"] as $word) {
                $this->assertStringNotContainsString($word, $src, "$f's code names $word");
            }
        }
    }

    public function test_the_hosted_edition_reaches_ujeebu_only(): void
    {
        $c = self::catalog();
        $this->assertTrue($c->inEdition('serp:jobs', true));
        $this->assertTrue($c->inEdition('answer:chatgpt', true));
        $this->assertFalse($c->inEdition('serper:search', true));
        $this->assertTrue($c->inEdition('serper:search', false));
    }

    /**
     * Crawl jobs are described like any tool (credits a page from the quote, seconds, what one
     * result is: pages of one host) and are unusable until the account's crawl access is known.
     * They match no kind of row by words: a crawl is chosen for a host proven productive (step 2),
     * so adding them changes no match, no kind key and no other tool's use.
     */
    public function test_crawl_is_described_and_unusable_without_the_accounts_crawl_access(): void
    {
        $c = self::catalog();
        $crawl = $c->tool('crawl');
        $this->assertSame('pages of one host', $crawl['result']['what']);
        $this->assertSame('crawl_access', $crawl['needs']);
        $this->assertSame(10.0, $crawl['credits_per_page'], 'billed by the page: the quote\'s credits_per_page');
        $this->assertNull($c->credits('crawl'), 'no credits a call: a job costs its pages');
        $this->assertSame(0.0, $c->credits('crawl:sitemap'), 'a sitemap listing makes no page call');
        foreach (['crawl', 'crawl:sitemap'] as $id) {
            $this->assertFalse($c->usable($id, false), "$id: no grant known");
            $this->assertFalse($c->usable($id, true));
            $this->assertTrue($c->usable($id, false, ['crawl_access']));
            $this->assertTrue($c->usable($id, true, ['crawl_access']), 'Ujeebu\'s own: open to the hosted edition once granted');
        }
        $this->assertTrue($c->usable('serp:search', true), 'a tool that needs no grant is as its edition says');
        $this->assertTrue($c->usable('markdown', false));
        $this->assertFalse($c->usable('serper:search', true, ['crawl_access']));
        $cases = [
            [['entity_type' => 'remote PHP job'], ['job_title', 'company', 'salary']],
            [['entity_type' => 'dentist'], ['name', 'phone:phone', 'address:address', 'website:url']],
            [['entity_type' => 'page'], ['title', 'link:url']],
            [['entity_type' => 'site page listing'], ['link:url']],
        ];
        foreach ($cases as [$src, $cols]) {
            $this->assertEmpty(array_filter(self::sources($c, $src, $cols), static fn(string $s): bool => str_starts_with($s, 'crawl')), 'crawl matches no kind of row by words');
        }
        $this->assertSame('head:host', $c->kindOf(['entity_type' => 'host']), 'its result words are none: no kind key changes');
    }

    public function test_one_kind_of_row_gets_one_key_whatever_the_draft_s_wording_columns_or_language(): void
    {
        $c = self::catalog();
        // A request in French: its drafter's English term decides, not its French entity type or columns.
        $fr = $c->kindOf(['entity_type' => "offre d'emploi", 'terms' => [['language' => 'fr', 'entity' => ["offre d'emploi"]], ['language' => 'en', 'entity' => ['job posting', 'job postings']]]],
            self::schema(['intitule_du_poste', 'entreprise', 'lieu', 'lien:url']));
        $en = $c->kindOf(['entity_type' => 'remote PHP job'], self::schema(['job_title', 'company', 'salary', 'application_link:url']));
        $this->assertSame($en, $fr);
        $this->assertSame('head:job', $fr, 'posting, job, vacancy: the words the catalog holds for one kind of result are one key');
        // Two drafts of one kind with other columns (one matching the videos search best, one the social category): one key.
        $a = $c->kindOf(['entity_type' => 'YouTube channel'], self::schema(['channel_name', 'subscriber_count:number', 'channel_link:url']));
        $b = $c->kindOf(['entity_type' => 'YouTube channel', 'entity_terms' => ['finance creators']], self::schema(['name', 'profile:url', 'followers:number']));
        $this->assertSame($a, $b);
        // A phrase's head is before its linking word; a generic head gives the word before it its say.
        $this->assertSame('head:apartment', $c->kindOf(['entity_type' => 'apartment for rent']));
        $this->assertSame($c->kindOf(['entity_type' => 'rental apartment']), $c->kindOf(['entity_type' => 'apartment for rent']));
        $this->assertSame('head:product', $c->kindOf(['entity_type' => 'price listing']));
        $this->assertNull($c->kindOf([]));
    }
}
