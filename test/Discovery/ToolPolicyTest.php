<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Discovery\{AnswerCandidates, DiscoveryInput, ToolPolicy};
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use PHPUnit\Framework\TestCase;

/**
 * The tool policy (parked: tool_policy) picks the tools of a search from the tool knowledge base:
 * the search types and site searches that list its kind of row join the first rounds, an answer
 * engine names candidates for a list of named things, a tool the learned data finds poor is not
 * used, and a tool that gives nothing within a pass is paused for the rest of it.
 */
final class ToolPolicyTest extends TestCase
{
    private static function catalog(): ToolCatalog
    {
        return ToolCatalog::fromParts(UjeebuKnowledge::fromDir(UjeebuKnowledge::defaultBundleDir()), ToolCatalog::curatedFile());
    }

    /** @param list<string> $queries */
    private static function inputs(array $queries): array
    {
        return array_map(static fn(string $q): DiscoveryInput => new DiscoveryInput('query', $q), $queries);
    }

    private static function policy(array $sources, array $outcomes = [], string $objective = 'Remote PHP developer jobs', array $budget = ['target_rows' => 10], array $schema = []): ToolPolicy
    {
        $c = self::catalog();
        return new ToolPolicy($c, $outcomes, $objective, $sources, $budget, $c->kindOf($sources, $schema), false, $schema);
    }

    public function test_job_postings_get_jobs_searches_first_and_a_job_site_s_own_search(): void
    {
        $p = self::policy(['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs'], 'terms' => [['language' => 'en', 'subject' => ['PHP']]]]);
        $plan = self::inputs(['remote PHP jobs', 'PHP developer remote', 'remote Laravel jobs', 'remote PHP engineer', 'PHP backend remote', 'remote symfony jobs', 'remote PHP roles', 'remote PHP work']);
        $out = $p->plan($plan);
        $jobs = array_values(array_filter($out, static fn(DiscoveryInput $i): bool => ($i->params['search_type'] ?? '') === 'jobs'));
        $this->assertCount(2, $jobs, 'no learned data yet: two jobs searches, a small share (explore_calls)');
        $this->assertSame('remote PHP jobs', $jobs[0]->value, 'the plan\'s first web searches, as jobs searches');
        $this->assertTrue($p->added($jobs[0]));
        $this->assertSame(array_slice($out, 0, 8), $plan, 'no data: the plan\'s own inputs first, in their order; the tools to explore after them');
        $share = $p->share(Cursor::forInput($jobs[0], [], Cursor::FROM_POLICY), new Frontier('s'));
        $this->assertSame(['tool' => 'serp:jobs', 'share' => 2, 'ahead' => false, 'due' => false], $share, 'exploring: a small share of each round, after the plan\'s own searches (and of the pass\'s steps: none yet)');
        $this->assertNull($p->share(Cursor::forInput($plan[0]), new Frontier('s')), 'the plan\'s own searches keep the round\'s full share');
        $sites = array_values(array_filter($out, static fn(DiscoveryInput $i): bool => $i->kind === 'site-search'));
        $this->assertLessThanOrEqual(1, count($sites), 'one site search to explore');
        foreach ($sites as $s) { $this->assertSame('PHP', array_values($s->params['search'])[0], 'the drafter\'s subject words'); }
        $notice = $p->notices()[0];
        $this->assertStringStartsWith('Tools for this search (job postings): Google Jobs searches (2 added)', $notice);
        $this->assertStringContainsString('results on sites the guides read with a recipe first', $notice, 'the jobs category\'s listing recipes\' sites');
        $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}!]/u', $notice, 'plain words: no dashes, no exclamation');
        $this->assertSame($notice, \App\Lib\Harvester\Service\ActivityFeed::notice($notice), 'What happened shows it as said');
        $this->assertSame([], $p->notices(), 'said once');
        $trace = $p->trace();
        $this->assertSame('head:job', $trace['kind'], 'one key for the kind of row: the head word of its English term');
        $this->assertContains('serp:jobs', array_column($trace['decisions'], 'tool'));
    }

    /**
     * An added tool's share is counted in the pass's steps too (tick): a round can last the whole pass, and a share given
     * only once the plan's own round was done then never came (the crawl tool's failure 2 of its first live evaluation).
     * Exploring, its steps are due while they took under explore_share of the pass's steps; one worse than the plan's
     * searches, under worse_share; one that earned its turns is never "due" (it takes turns from the round's first search).
     */
    public function test_an_added_tool_s_share_is_counted_in_the_pass_s_steps_too(): void
    {
        $p = self::policy(['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs'], 'terms' => [['language' => 'en', 'subject' => ['PHP']]]]);
        $plan = self::inputs(['remote PHP jobs', 'PHP developer remote', 'remote Laravel jobs', 'remote PHP engineer']);
        $out = $p->plan($plan);
        $f = new Frontier('s');
        $jobs = Cursor::forInput(array_values(array_filter($out, static fn(DiscoveryInput $i): bool => ($i->params['search_type'] ?? '') === 'jobs'))[0], [], Cursor::FROM_POLICY);
        $f->add($jobs);
        $mine = Cursor::forInput($plan[0]);
        $f->add($mine);
        $this->assertSame(0.25, $p->stepFraction('serp:jobs'), 'no data: explore_share of the pass\'s steps');
        $this->assertFalse($p->share($jobs, $f)['due'], 'no step yet: nothing is due');
        for ($i = 0; $i < 4; $i++) { $p->tick($mine, $f); }
        $this->assertTrue($p->share($jobs, $f)['due'], 'four steps of the plan\'s own: a quarter is one, and it took none');
        $p->tick($jobs, $f);
        $this->assertFalse($p->share($jobs, $f)['due'], 'one of five steps: its share taken');
        for ($i = 0; $i < 3; $i++) { $p->tick($mine, $f); }
        $this->assertTrue($p->share($jobs, $f)['due'], 'one of eight: due again');
        $this->assertNull($p->share($mine, $f), 'the plan\'s own cursors keep their full share');

        // Worse than the plan's searches for the kind: a tenth. Earned: never due (it takes turns as before).
        $behind = self::policy(['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs']],
            ['serp:jobs' => ['head:job' => ['calls' => 10, 'rows' => 10, 'kept' => 6, 'cut' => 4, 'credits' => 500, 'seconds' => 90]],
             'serp:search' => ['head:job' => ['calls' => 10, 'rows' => 40, 'kept' => 38, 'cut' => 2, 'credits' => 50, 'seconds' => 90]]]);
        $behind->plan($plan);
        $this->assertSame(0.1, $behind->stepFraction('serp:jobs'), 'worse than the plan\'s searches: worse_share');
        $earned = self::policy(['entity_type' => 'remote PHP job', 'entity_terms' => ['remote PHP jobs']],
            ['serp:jobs' => ['head:job' => ['calls' => 10, 'rows' => 60, 'kept' => 55, 'cut' => 5, 'credits' => 50, 'seconds' => 90]]]);
        $earnedOut = $earned->plan($plan);
        $e = Cursor::forInput($earnedOut[0], [], Cursor::FROM_POLICY);
        for ($i = 0; $i < 8; $i++) { $earned->tick($mine, $f); }
        $this->assertSame(['ahead' => true, 'due' => false], array_intersect_key($earned->share($e, $f), ['ahead' => 1, 'due' => 1]));
    }

    public function test_learned_data_decides_how_many_and_a_poor_tool_is_not_used(): void
    {
        $good = ['serp:jobs' => ['head:job' => ['calls' => 20, 'rows' => 150, 'kept' => 140, 'cut' => 10, 'credits' => 100, 'seconds' => 200, 'passes' => 6]]];
        $p = self::policy(['entity_type' => 'remote PHP job'], $good);
        $out = $p->plan(self::inputs(['a jobs', 'b jobs', 'c jobs', 'd jobs', 'e jobs', 'f jobs']));
        $this->assertCount(3, array_filter($out, static fn(DiscoveryInput $i): bool => ($i->params['search_type'] ?? '') === 'jobs'), 'kept rows before: typed_searches_added of them');
        $this->assertSame('jobs', $out[0]->params['search_type'] ?? null, 'it earned it (the plan\'s web searches have no data for the kind): it goes first');
        $this->assertSame(['tool' => 'serp:jobs', 'share' => 20, 'ahead' => true, 'due' => false], $p->share(Cursor::forInput($out[0], [], Cursor::FROM_POLICY), new Frontier('s')));

        $poor = ['serp:jobs' => ['head:job' => ['calls' => 20, 'rows' => 100, 'kept' => 20, 'cut' => 80, 'credits' => 100, 'seconds' => 200, 'passes' => 6]]];
        $p = self::policy(['entity_type' => 'remote PHP job'], $poor);
        $plan = [...self::inputs(['a jobs', 'b jobs']), new DiscoveryInput('query', 'a jobs', ['search_type' => 'jobs'])];
        $out = $p->plan($plan);
        $this->assertSame($plan, array_slice($out, 0, 3), 'the plan\'s own inputs first; a site search to explore after them');
        $this->assertCount(1, array_filter($out, static fn(DiscoveryInput $i): bool => ($i->params['search_type'] ?? '') === 'jobs'), 'none added');
        $this->assertTrue($p->paused('serp:jobs', new Cursor(Cursor::JOBS_QUERY, 'a jobs', '', ['search_type' => 'jobs'])), 'the plan\'s own jobs search waits too');
        $this->assertStringContainsString('20% of its rows right', implode("\n", $p->notices()));
    }

    public function test_a_named_subject_s_competitors_ask_an_answer_engine_for_candidates_first(): void
    {
        $p = self::policy(['entity_type' => 'competitor', 'entity_terms' => ['web scraping APIs']], [], 'Ujeebu competitors with website and pricing', ['target_rows' => 15],
            [['name' => 'company', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url']]);
        $out = $p->plan(self::inputs(['Ujeebu competitors', 'Ujeebu alternatives']));
        $answer = array_values(array_filter($out, static fn(DiscoveryInput $i): bool => isset($i->params['answer_engine'])));
        $this->assertSame('chatgpt', $answer[0]->params['answer_engine'] ?? null, 'a relation to a named subject: an answer engine names candidates');
        $this->assertSame(20, $answer[0]->params['max'], 'twice the row target, at most max_candidates');
        $this->assertStringContainsString('"Ujeebu competitors with website and pricing"', $answer[0]->value);
        $this->assertStringContainsString('one name per line', $answer[0]->value);
        $this->assertSame('Ujeebu competitors', $out[0]->value, 'no data for it yet: after the plan\'s own searches, never instead of them');
        $this->assertSame(['tool' => 'answer:chatgpt', 'share' => 2, 'ahead' => false, 'due' => false], $p->share(Cursor::forInput($answer[0], [], Cursor::FROM_POLICY), new Frontier('s')));
        // Once it gave more right rows a credit than the plan's web searches for the kind (their rows marked wrong), it earns its share: first.
        $learned = ['answer:chatgpt' => ['head:competitor' => ['calls' => 3, 'rows' => 32, 'kept' => 32, 'cut' => 0, 'wrong' => 3, 'credits' => 600, 'seconds' => 900, 'passes' => 3]],
            'serp:search' => ['head:competitor' => ['calls' => 13, 'rows' => 28, 'kept' => 28, 'cut' => 0, 'wrong' => 28, 'credits' => 400, 'seconds' => 600, 'passes' => 4]]];
        $p = self::policy(['entity_type' => 'competitor', 'entity_terms' => ['web scraping APIs']], $learned, 'Ujeebu competitors with website and pricing', ['target_rows' => 15],
            [['name' => 'company', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url']]);
        $out = $p->plan(self::inputs(['Ujeebu competitors', 'Ujeebu alternatives']));
        $this->assertSame('chatgpt', $out[0]->params['answer_engine'] ?? null);
        $this->assertSame(['tool' => 'answer:chatgpt', 'share' => 20, 'ahead' => true, 'due' => false], $p->share(Cursor::forInput($out[0], [], Cursor::FROM_POLICY), new Frontier('s')));
        // A kind the web lists well and no relation: no answer engine.
        $none = self::policy(['entity_type' => 'remote PHP job'])->plan(self::inputs(['remote PHP jobs']));
        $this->assertSame([], array_filter($none, static fn(DiscoveryInput $i): bool => isset($i->params['answer_engine'])));
        $this->assertTrue(ToolPolicy::statesRelation('Alternativen zu Notion'));
        $this->assertTrue(ToolPolicy::statesRelation('منافسين أوجيبو'));
        $this->assertFalse(ToolPolicy::statesRelation('dentists in Casablanca'));
    }

    public function test_a_tool_that_gives_nothing_in_a_pass_is_paused_and_one_that_gives_more_than_web_search_gets_more(): void
    {
        $p = self::policy(['entity_type' => 'remote PHP job']);
        $p->plan(self::inputs(['a jobs', 'b jobs', 'c jobs', 'd jobs', 'e jobs', 'f jobs', 'g jobs', 'h jobs']));
        $ledger = new ToolLedger(null, 'category:jobs');
        $f = new Frontier('s');
        $site = new Cursor(Cursor::SITE_SEARCH, 'glassdoor.com: query=php', 'glassdoor.com', ['site' => 'glassdoor.com', 'search' => ['query' => 'php']]);
        $b = $ledger->begin();
        for ($i = 0; $i < 3; $i++) {
            $ledger->stepped('site_search:glassdoor.com', $site, $b, 5, 0, 0, 1);
            $p->afterStep('site_search:glassdoor.com', $site, [], $ledger);
        }
        $this->assertTrue($p->paused('site_search:glassdoor.com', $site), 'three calls gave no new rows');
        // Web search is never paused, whatever it gave.
        $web = new Cursor(Cursor::SERP_QUERY, 'a jobs', '', []);
        for ($i = 0; $i < 5; $i++) { $ledger->stepped('serp:search', $web, $b, 5, 0, 0, 1); $p->afterStep('serp:search', $web, [], $ledger); }
        $this->assertFalse($p->paused('serp:search', $web));
        // Jobs searches gave 10 rows a call, web search none: more of the plan's searches as jobs searches.
        $jobs = new Cursor(Cursor::JOBS_QUERY, 'a jobs', '', ['search_type' => 'jobs']);
        $ledger->stepped('serp:jobs', $jobs, $b, 5, 10, 0, 1);
        $more = $p->afterRound($ledger);
        $this->assertCount(3, $more);
        $this->assertSame(['c jobs', 'd jobs', 'e jobs'], array_map(static fn(Cursor $c): string => $c->value, $more));
        $this->assertSame(Cursor::FROM_POLICY, $more[0]->origin, 'a policy cursor: never pruned with the plan');
        $this->assertSame('jobs', $more[0]->params['search_type']);
        $events = array_column($p->trace()['events'], 'at');
        $this->assertSame(['pause', 'promote'], $events);
    }

    public function test_the_same_assignment_and_knowledge_give_the_same_decisions(): void
    {
        $sources = ['entity_type' => 'iphone 17 pro price listing', 'serp_location' => 'US', 'terms' => [['language' => 'en', 'subject' => ['iPhone 17 Pro']]]];
        $a = self::policy($sources)->plan(self::inputs(['iPhone 17 Pro price', 'iPhone 17 Pro 256GB deal']));
        $b = self::policy($sources)->plan(self::inputs(['iPhone 17 Pro price', 'iPhone 17 Pro 256GB deal']));
        $this->assertEquals($a, $b);
    }

    public function test_an_answer_s_names_are_its_list_items_never_its_own_sentences(): void
    {
        $reply = "Here are some popular alternatives to Quillpad:\n1. **Notewell** - notes for teams\n2. Inkpad (free tier)\n- [JotStream](https://jotstream.test): lists\n* Notewell\n\nThese are all good choices for teams that want simple notes and sharing.";
        $this->assertSame(['Notewell', 'Inkpad', 'JotStream'], AnswerCandidates::names($reply, 20));
        $this->assertSame(['Zyte', 'ScrapingBee', 'Bright Data'], AnswerCandidates::names('Zyte, ScrapingBee and Bright Data', 20));
        $this->assertSame(['Notewell'], AnswerCandidates::names("Notewell\nInkpad", 1));
        $this->assertSame(['Inkpad'], AnswerCandidates::names("Notewell\nInkpad", 5, ['notewell']));
    }

    public function test_an_answer_engine_is_asked_only_where_the_plan_s_own_searches_are_weak_for_the_kind(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'dates', 'type' => 'date'], ['name' => 'website', 'type' => 'url']];
        $answers = static fn(array $out): array => array_values(array_filter($out, static fn(DiscoveryInput $i): bool => isset($i->params['answer_engine'])));
        $conf = static fn(array $outcomes): ToolPolicy => self::policy(['entity_type' => 'tech conference', 'entity_terms' => ['tech conferences']], $outcomes,
            'Tech conferences in Europe in 2027', ['target_rows' => 20], $schema);
        // No specialised source and nothing learned: web search is what the kind starts with, no answer engine.
        $this->assertSame([], $answers($conf([])->plan(self::inputs(['tech conferences Europe 2027']))));
        // Web search did well for the kind: none either.
        $strong = ['serp:search' => ['head:conference' => ['calls' => 32, 'rows' => 293, 'kept' => 254, 'cut' => 39, 'credits' => 900, 'seconds' => 600, 'passes' => 8]]];
        $this->assertSame([], $answers($conf($strong)->plan(self::inputs(['tech conferences Europe 2027']))));
        // Its kept rows were found wrong since (marks): the evidence is weak, an answer engine names candidates.
        $weak = ['serp:search' => ['head:conference' => ['calls' => 32, 'rows' => 293, 'kept' => 254, 'cut' => 39, 'wrong' => 250, 'credits' => 900, 'seconds' => 600, 'passes' => 8]]];
        $p = $conf($weak);
        $this->assertCount(1, $answers($p->plan(self::inputs(['tech conferences Europe 2027']))));
        $this->assertStringContainsString('% of the plan\'s own searches\' rows right', implode("\n", array_column($p->trace()['decisions'], 'why')));
        // Too little spent on the kind to call it weak: none.
        $thin = ['serp:search' => ['head:conference' => ['calls' => 2, 'rows' => 3, 'kept' => 0, 'cut' => 3, 'credits' => 10, 'seconds' => 20, 'passes' => 1]]];
        $this->assertSame([], $answers($conf($thin)->plan(self::inputs(['tech conferences Europe 2027']))));
    }

    public function test_a_maps_search_in_another_language_with_nothing_learned_gets_no_answer_engine_and_keeps_its_own_searches_first(): void
    {
        // The draft of "accounting firms in Lyon" in French (French kind and columns, its own search type maps): the plan's own searches are
        // the maps searches, the best tool there; no evidence says they are weak, so nothing is added ahead of them.
        $schema = [['name' => 'nom', 'type' => 'string', 'role' => 'identity'], ['name' => 'téléphone', 'type' => 'phone'], ['name' => 'adresse', 'type' => 'string'], ['name' => 'site_web', 'type' => 'url']];
        $p = self::policy(['entity_type' => 'cabinet comptable', 'serp_search_type' => 'maps', 'serp_location' => 'Lyon, France', 'terms' => [['language' => 'fr', 'entity' => ['cabinet comptable']]]], [],
            'Collect accounting firms in Lyon, France with their name, phone number, address and website', ['target_rows' => 20], $schema);
        $plan = self::inputs(['cabinets comptables Lyon', 'expert-comptable Lyon']);
        $out = $p->plan($plan);
        $this->assertSame([], array_filter($out, static fn(DiscoveryInput $i): bool => isset($i->params['answer_engine'])), 'no answer engine by default');
        $this->assertSame($plan, array_slice($out, 0, 2), 'the plan\'s own searches first');
    }

    public function test_product_prices_take_the_shopping_category_s_recipes_and_its_site_search(): void
    {
        $schema = [['name' => 'retailer', 'type' => 'string'], ['name' => 'price', 'type' => 'price'], ['name' => 'product_link', 'type' => 'url']];
        $p = self::policy(['entity_type' => 'iphone 17 pro price listing', 'serp_location' => 'US', 'terms' => [['language' => 'en', 'subject' => ['iPhone 17 Pro']]]], [],
            'iPhone 17 Pro prices at US retailers', ['target_rows' => 15], $schema);
        $out = $p->plan(self::inputs(['iPhone 17 Pro price', 'buy iPhone 17 Pro', 'iPhone 17 Pro deals', 'iPhone 17 Pro 256GB price']));
        $sites = array_values(array_filter($out, static fn(DiscoveryInput $i): bool => $i->kind === 'site-search'));
        $this->assertCount(1, $sites, 'one of the category\'s site searches, to explore');
        $this->assertSame('iPhone 17 Pro', array_values($sites[0]->params['search'])[0]);
        $listing = new Cursor(Cursor::LISTING, 'https://' . self::catalog()->listingHostsOf('ecommerce')[0] . '/s?k=iphone', self::catalog()->listingHostsOf('ecommerce')[0], []);
        $this->assertTrue(($p->preferred())($listing), 'a result on a site the category\'s listing recipe reads is read first');
        $this->assertFalse(($p->preferred())(new Cursor(Cursor::LISTING, 'https://blog.example.com/x', 'blog.example.com', [])));
    }

    public function test_an_article_shaped_row_reads_its_own_pages_through_extract(): void
    {
        $schema = [['name' => 'title', 'type' => 'string'], ['name' => 'outlet', 'type' => 'string'], ['name' => 'publication_date', 'type' => 'date'], ['name' => 'link', 'type' => 'url']];
        $p = self::policy(['entity_type' => 'news article'], [], 'News about solid-state batteries in the last 30 days', ['target_rows' => 15], $schema);
        $out = $p->plan(self::inputs(['solid-state battery news']));
        $this->assertTrue($p->articleReads());
        $this->assertSame('news', $out[1]->params['search_type'] ?? null, 'and the news search joins the web searches, after the plan\'s own (no data yet)');
    }
}
