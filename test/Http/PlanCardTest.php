<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, SearchState, WorkspaceContext};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * The plan card (spec 6.1, operator 2026-11-18): Details, Plan. A search waiting for its OK shows what it will do line
 * by line, each line changed in place through the edit path Setup uses, the estimate made again after each change, the
 * changed lines highlighted and said; an open question comes first and keeps Proceed off with its reason; the prompt
 * line plans again with the change before the first run; Proceed is the card's one orange action and the plan-ready
 * line above the grid points to it. Outside the review the card shows the plan, read only, and changes nothing.
 */
class PlanCardTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;   // a saved note's words follow the parked switches (SearchCopy::noteSaved): as committed here

    private RunService $svc;
    private object $dispatcher;
    private object $starter;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $this->dispatcher = new class implements RunDispatcher {
            public array $dispatched = [];
            public function dispatch(string $runId): void { $this->dispatched[] = $runId; }
        };
        $this->starter = new class implements SearchStarter {
            public array $started = [];
            public function dispatch(string $datasetId): void { $this->started[] = $datasetId; }
        };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, null, $exec, $this->dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    /** A search waiting on its plan-ready card: 2 columns, 6 searches (one a site: search), a seed, a map listings input. */
    private function ready(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'string']]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['location' => 'Casablanca', 'serp_location' => 'Casablanca, Morocco'],
            'budget' => array_replace($d->budget, ['max_rows' => 200])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, [
            'queries' => ['dentists casablanca', 'dentiste casablanca', 'site:pagesjaunes.ma dentiste casablanca', 'cabinet dentaire casablanca', 'orthodontiste casablanca', 'dental clinic casablanca'],
            'seeds' => ['https://www.dabadoc.com/ma/dentiste/casablanca'],
            'inputs' => [['query' => 'dentist casablanca', 'params' => ['search_type' => 'maps']]],
            'entity_type' => 'dentist',
        ], PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => 120, 'max' => 400]], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);   // as planning ends for a search the person started
        return $ds->id;
    }

    /**
     * A search in Arabic waiting on an engine v2 plan, as SourcePlan writes one: two Google Jobs searches (one in English), a
     * Google Maps search, a listing page, a site: search and a web search, each with the planner's reason; it skips yelp.com.
     */
    private function readyV2(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'وظائف محاسب في الرياض', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone'], ['name' => 'website', 'type' => 'url']]);
        $this->svc->patchDataset($ds->id, static fn(Dataset $d): array => ['sources' => $d->sources + ['location' => 'Riyadh', 'serp_lang' => 'ar', 'exclude_hosts' => ['yelp.com']]]);
        $answer = ['one_row' => 'An accountant job posting in Riyadh', 'actions' => [
            ['tool' => 'jobs_search', 'query' => 'وظائف محاسب الرياض', 'place' => 'Riyadh', 'why' => 'Postings come as rows'],
            ['tool' => 'jobs_search', 'query' => 'accountant Riyadh', 'language' => 'en', 'place' => 'Riyadh', 'why' => 'Many postings are in English'],
            ['tool' => 'maps_search', 'query' => 'مكتب محاسبة الرياض', 'place' => 'Riyadh', 'why' => 'Firms with their phone'],
            ['tool' => 'read_listing', 'url' => 'https://www.bayt.com/en/saudi-arabia/jobs/accountant-jobs-in-riyadh/', 'site' => 'bayt.com', 'why' => 'Bayt lists them with the company'],
            ['tool' => 'site_web_search', 'site' => 'gulftalent.com', 'query' => 'accountant jobs Riyadh', 'why' => 'A Gulf job board'],
            ['tool' => 'web_search', 'query' => 'وظائف محاسب', 'why' => 'Arabic job boards'],
        ]];
        $body = \App\Lib\Engine\Plan\SourcePlan::fromAnswer($answer)->toBody(['serp_lang' => 'ar'], ['entity_type' => 'job posting'],
            new \App\Lib\Engine\Plan\Arsenal(null, \App\Lib\Harvester\Knowledge\ToolCatalog::fromParts(null, \App\Lib\Harvester\Knowledge\ToolCatalog::curatedFile())), 'claude-fable-5-2');
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, $body, PlanStatus::Draft, [], ['verdict' => 'pass', 'supplyRange' => ['min' => 120, 'max' => 400]],
            ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        return $ds->id;
    }

    private function htmx(string $method, string $path, array $body = []): \Taphra\Testing\TestResponse
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $method === 'GET' ? $this->get($path) : $this->post($path, $body); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    private function card(string $id): string
    {
        return $this->htmx('GET', '/datasets/' . $id . '/plan-card')->assertOk()->getBody();
    }

    private function change(string $id, string $part, array $body): string
    {
        return $this->htmx('POST', '/datasets/' . $id . '/plan-card/' . $part, $body)->assertOk()->getBody();
    }

    /** The text of a line of the card, its tags and spacing flattened. */
    private static function line(string $html, string $key): string
    {
        if (preg_match('#<div class="pc-line[^"]*" id="pc-' . $key . '"[^>]*>.*?<dd>(.*?)</dd></div>#s', $html, $m) !== 1) { return ''; }
        $m[1] = (string) preg_replace('#<div class="pc-ed".*?</div>#s', '', $m[1]);
        $m[1] = (string) preg_replace('#<(details|form)\b.*?</\1>#s', '', $m[1]);
        return trim((string) preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $m[1])), ENT_QUOTES)));
    }

    /**
     * The card's source lines, as read: a line's words in quotes, its reason and its cross left out; the four shown, or all
     * of them ($all: the folded ones too).
     * @return list<string>
     */
    private static function sources(string $html, bool $all = false): array
    {
        if (preg_match('#<div class="pc-line[^"]*" id="pc-sources"[^>]*>.*?<dd>(.*?)</dd></div>#s', $html, $m) !== 1) { return []; }
        $dd = $all ? $m[1] : (string) preg_replace('#<details class="pc-more">.*#s', '', $m[1]);
        preg_match_all('#<li class="pc-src">(.*?)</li>#s', $dd, $li);
        return array_map(static function (string $l): string {
            $l = (string) preg_replace(['#<form\b.*?</form>#s', '#<p\b.*?</p>#s'], '', $l);
            $l = str_replace(['<q><bdi dir="auto">', '</bdi></q>'], '"', $l);
            return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $l)), ENT_QUOTES)));
        }, $li[1]);
    }

    /** The hidden fields of the cross on the source line that reads $text (sources()), to post as its form does. @return array<string, string> */
    private static function crossOf(string $html, string $text): array
    {
        preg_match_all('#<li class="pc-src">(.*?)</li>#s', $html, $li);
        foreach ($li[1] as $l) {
            if (self::sources('<div class="pc-line" id="pc-sources"><dt>x</dt><dd><li class="pc-src">' . $l . '</li></dd></div>') !== [$text]) { continue; }
            preg_match_all('#<input type="hidden" name="([^"]+)" value="([^"]*)">#', $l, $in, PREG_SET_ORDER);
            return array_column(array_map(static fn(array $m): array => [$m[1], html_entity_decode($m[2], ENT_QUOTES)], $in), 1, 0);
        }
        return [];
    }

    private function state(string $id): SearchState
    {
        return SearchState::fromArray($this->svc->getDataset($id)->search);
    }

    public function test_the_card_says_what_the_search_will_do_and_the_page_points_to_it(): void
    {
        $id = $this->ready();
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        // Spec 6.4: the card is in the command center's feed, editable, at first paint; the Plan view loads the same card;
        // the page marks that a plan waits.
        $this->assertMatchesRegularExpression('#<div class="cc-said cc-plan"><span class="cc-who">The plan for run 1</span><section class="plancard" id="plan-card" aria-labelledby="pc-title" data-plan-card data-editable>#', $page);
        $this->assertMatchesRegularExpression('#<button role="tab" type="button" id="dt-plan"[^>]*hx-get="/datasets/' . $id . '/plan-card"[^>]*>Plan</button>#', $page);
        $this->assertStringContainsString('data-plan-waits="1"', $page);
        // One orange action on the page: Proceed, on the card.
        $this->assertSame(1, substr_count($page, 'btn primary'));
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>', $page);

        $card = $this->card($id);
        $this->assertStringContainsString('<h3 id="pc-title">Before we start</h3>', $card);
        $this->assertSame('dentist', self::line($card, 'row'));
        $this->assertSame('Name, Phone number', self::line($card, 'columns'));
        $this->assertSame('Casablanca', self::line($card, 'where'));
        $this->assertSame('Up to 200 rows', self::line($card, 'rows'));
        // Each source with the tool that runs it (its words, a typed search's too), four shown and the rest folded.
        $this->assertSame(['Google Maps "dentist casablanca"', 'Listing page dabadoc.com/ma/dentiste/casablanca (up to 10 pages)',
            'Google Search "dentists casablanca"', 'Google Search "dentiste casablanca"'], self::sources($card));
        $this->assertStringContainsString('<summary>+4 more</summary>', $card, 'four sources shown, the rest folded');
        // The tool's name shows once over its lines: the second web search says it to screen readers only.
        $first = (string) preg_replace('#<details class="pc-more">.*#s', '', (string) strstr($card, 'id="pc-sources"'));
        $this->assertSame(1, substr_count($first, '<span class="pc-src-n" dir="auto">Google Search</span>'));
        $this->assertSame(1, substr_count($first, '<span class="pc-src-n sr-only" dir="auto">Google Search</span>'));
        $this->assertContains('pagesjaunes.ma Google Search: "dentiste casablanca"', self::sources($card, true), 'a site: search under its site');
        // How it reads, as this install is configured.
        $this->assertStringContainsString('AI reads pages and checks rows with ' . \App\Lib\Harvester\Service\PlanReading::model(\App\Lib\Harvester\Llm\Models::fast()), self::line($card, 'reading'));
        $this->assertStringContainsString("Each row's own page read for what its listing leaves out", self::line($card, 'reading'));
        $this->assertStringNotContainsString('id="pc-sites"', $card);
        $this->assertStringNotContainsString('id="pc-searches"', $card);
        $this->assertSame('Each row is one dentist Only in Casablanca Only rows that have name', self::line($card, 'keep'));
        $this->assertMatchesRegularExpression('#id="pc-cost"><dt>Cost</dt><dd><span class="pc-price"><b class="n">About [\d,]+ credits[^<]*</b>, \d+ min</span>#', $card, 'one line of words: never split by its markup');
        // One calculation (PlanEstimate): the rows expected and a row's cost over them, beside them.
        // The plan's guess (120 to 400) never passes the rows asked for (up to 200: ExpectedRows).
        $this->assertMatchesRegularExpression('#<small data-pc-rows>120 to 200 rows expected, about [\d.]+ to [\d.]+ credits a row</small>#', $card);
        $this->assertSame(1, substr_count($card, 'btn primary'), 'one orange action');
        $this->assertStringContainsString('<button class="btn primary" type="submit" form="pc-go" data-busy="Starting…">Proceed</button>', $card);
        $this->assertStringContainsString('<a class="pc-adv" href="#details=setup" data-details="setup">Advanced setup</a>', $card);
        // A change in the person's words: the command center's prompt, not a line of the card.
        $this->assertStringNotContainsString('pc-prompt', $card);
        $this->assertStringContainsString('name="start_right_away"', $card);
    }

    public function test_each_line_changes_in_place_and_the_card_says_what_changed_with_a_fresh_estimate(): void
    {
        $id = $this->ready();
        $plan = $this->svc->approvedPlan($id)->id;

        // How many: the row cap, and the waiting search's own limit; the estimate made again.
        $card = $this->change($id, 'rows', ['rows' => '50']);
        $this->assertSame('Up to 50 rows', self::line($card, 'rows'));
        $this->assertMatchesRegularExpression('#<div class="pc-line changed" id="pc-rows"[^>]*><dt>How many<span class="pc-tag">Changed</span></dt>#', $card);
        $this->assertStringContainsString('<p class="msg ok" role="status">Saved how many rows.</p>', $card);
        $this->assertSame(50, (int) $this->svc->getDataset($id)->budget['max_rows']);
        $this->assertSame(50, (int) $this->state($id)->limits['max_rows']);
        $this->assertStringContainsString('<section id="wb-ready" class="card ready-card ready-line" hx-swap-oob="true"', $card, 'the line above the grid follows');
        $this->assertTrue($this->state($id)->pending['review'] ?? false, 'still waiting on the card');

        // One row: the plan's entity type and the search's.
        $card = $this->change($id, 'row', ['kind' => 'dental clinic', 'criteria' => '']);
        $this->assertSame('dental clinic', self::line($card, 'row'));
        $this->assertSame('dental clinic', $this->svc->approvedPlan($id)->body['entity_type']);
        $this->assertSame('dental clinic', $this->svc->getDataset($id)->sources['entity_type']);
        $this->assertStringContainsString('Each row is one dental clinic', self::line($card, 'keep'), 'the keep rule follows');

        // Where: the place, then anywhere.
        $card = $this->change($id, 'where', ['where' => 'Rabat']);
        $this->assertSame('Rabat', self::line($card, 'where'));
        $this->assertSame(['Rabat', 'Rabat', 'caller'], [$this->svc->getDataset($id)->sources['location'], $this->svc->getDataset($id)->sources['serp_location'], $this->svc->getDataset($id)->sources['location_source']]);
        $card = $this->change($id, 'keep', ['kind' => 'where', 'value' => '']);
        $this->assertSame('Anywhere', self::line($card, 'where'));

        // Columns: add, move, remove; the last one stays.
        $card = $this->change($id, 'columns', ['op' => 'add', 'name' => 'Email']);
        $this->assertSame('Name, Phone number, Email', self::line($card, 'columns'));
        $card = $this->change($id, 'columns', ['op' => 'left', 'name' => 'Email']);
        $this->assertSame('Name, Email, Phone number', self::line($card, 'columns'));
        $card = $this->change($id, 'columns', ['op' => 'remove', 'name' => 'phone_number']);
        $this->assertSame(['name', 'Email'], array_column($this->svc->getDataset($id)->schema, 'name'));
        $card = $this->change($id, 'columns', ['op' => 'add', 'name' => 'email']);
        $this->assertStringContainsString('<p class="msg err" role="alert">There is already a column with that name.</p>', $card);
        $this->assertStringContainsString('class="pc-line editing" id="pc-columns"', $card, 'a refused change keeps its editor open');

        // Searches: remove one, add one (the plan's queries, through editPlanTerms).
        $card = $this->change($id, 'searches', ['op' => 'remove', 'value' => 'dentiste casablanca']);
        $this->assertNotContains('dentiste casablanca', $this->svc->approvedPlan($id)->body['queries']);
        $card = $this->change($id, 'searches', ['op' => 'add', 'text' => 'dentist near anfa']);
        $this->assertContains('dentist near anfa', $this->svc->approvedPlan($id)->body['queries']);
        $this->assertMatchesRegularExpression('#class="pc-line changed" id="pc-sources"[^>]*><dt>Sources<span class="pc-tag">Changed</span></dt>#', $card);

        // Sites: a site: search, the seed and the map listings removed; a site added as a seed, words as a search.
        $this->change($id, 'sites', ['op' => 'remove', 'kind' => 'site_query', 'value' => 'pagesjaunes.ma']);
        $this->change($id, 'sites', ['op' => 'remove', 'kind' => 'input_type', 'value' => 'maps']);
        $card = $this->change($id, 'sites', ['op' => 'add', 'text' => 'annuaire-dentistes.ma']);
        $body = $this->svc->approvedPlan($id)->body;
        $this->assertSame([], array_values(array_filter($body['queries'], static fn($q) => str_contains($q, 'pagesjaunes'))));
        $this->assertSame([], $body['inputs']);
        $this->assertContains('https://annuaire-dentistes.ma', $body['seeds']);
        $this->assertSame(['Listing page dabadoc.com/ma/dentiste/casablanca (up to 10 pages)', 'Listing page annuaire-dentistes.ma (up to 10 pages)',
            'Google Search "dentists casablanca"', 'Google Search "cabinet dentaire casablanca"'], self::sources($card));
        $this->assertSame($plan, $this->svc->approvedPlan($id)->id, 'edited in place: no run is going');

        // Keep: a required column and a steering rule, removed.
        $this->svc->saveSteering($id, new SteeringProfile('skip chains', [['field' => 'name', 'contains' => 'chain']]));
        $this->assertStringContainsString('Not rows whose name has "chain"', self::line($this->card($id), 'keep'));
        $card = $this->change($id, 'keep', ['kind' => 'exclude', 'value' => '0']);
        $this->assertSame([], $this->svc->steeringProfile($id)->excludeRules);
        $card = $this->change($id, 'keep', ['kind' => 'required', 'value' => 'name']);
        $this->assertFalse((bool) $this->svc->getDataset($id)->schema[0]['required']);
        $this->assertStringNotContainsString('Only rows that have', self::line($card, 'keep'));
        $this->assertSame([], $this->dispatcher->dispatched, 'nothing ran');
    }

    public function test_each_source_says_its_tool_and_words_opens_on_its_reason_and_its_cross_removes_only_it(): void
    {
        $id = $this->readyV2();
        $card = $this->card($id);
        // The plan's order, each line its tool's name and its words in their own direction; four shown, the rest folded.
        $this->assertSame(['Google Jobs "وظائف محاسب الرياض" · Riyadh', 'Google Jobs "accountant Riyadh" · Riyadh · in English',
            'Google Maps "مكتب محاسبة الرياض" · Riyadh', 'Listing page bayt.com/en/saudi-arabia/jobs/accountant-jobs-in-riyadh (up to 10 pages)'], self::sources($card));
        $this->assertSame(['gulftalent.com Google Search: "accountant jobs Riyadh"', 'Google Search "وظائف محاسب"'], array_slice(self::sources($card, true), 4));
        $this->assertStringContainsString('<summary>+2 more</summary>', $card);
        $this->assertStringContainsString('<q><bdi dir="auto">وظائف محاسب الرياض</bdi></q>', $card, 'Arabic words read right to left in their quotes');
        // Why it was picked: the line opens on it, never shown for every line at once.
        $this->assertMatchesRegularExpression('#<li class="pc-src"><details class="pc-src-why"><summary><span class="pc-src-n" dir="auto">Google Jobs</span>.*?</summary><p dir="auto"><span class="sr-only">Why: </span>Postings come as rows</p></details>#s', $card);
        $this->assertSame(0, substr_count($card, '<details class="pc-src-why" open'));
        $this->assertStringContainsString('aria-label="Remove Google Jobs: &quot;accountant Riyadh&quot; · Riyadh · in English"', $card);
        // How it reads: the provider and the model, as configured; the row's own site for its phone (a website column).
        $this->assertStringContainsString('Searches and pages fetched with Ujeebu, JavaScript when needed', self::line($card, 'reading'));
        $this->assertStringContainsString("Each row's own website read for a missing phone", self::line($card, 'reading'));

        // One Google Jobs search removed: the other stays.
        $plan = $this->svc->approvedPlan($id)->id;
        $card = $this->change($id, 'sites', self::crossOf($card, 'Google Jobs "accountant Riyadh" · Riyadh · in English'));
        $this->assertStringContainsString('<p class="msg ok" role="status">Removed from the plan.</p>', $card);
        $this->assertSame([['query' => 'وظائف محاسب الرياض', 'params' => ['search_type' => 'jobs', 'location' => 'Riyadh']]],
            array_values(array_filter($this->svc->approvedPlan($id)->body['inputs'], static fn(array $in): bool => ($in['params']['search_type'] ?? '') === 'jobs')));
        $this->assertNotContains('Google Jobs "accountant Riyadh" · Riyadh · in English', self::sources($card, true));
        $this->assertMatchesRegularExpression('#class="pc-line changed" id="pc-sources"#', $card);
        // The listing page, and the site: search.
        $card = $this->change($id, 'sites', self::crossOf($card, 'Listing page bayt.com/en/saudi-arabia/jobs/accountant-jobs-in-riyadh (up to 10 pages)'));
        $this->assertSame([], $this->svc->approvedPlan($id)->body['seeds']);
        $card = $this->change($id, 'searches', self::crossOf($card, 'gulftalent.com Google Search: "accountant jobs Riyadh"'));
        $this->assertSame(['وظائف محاسب'], $this->svc->approvedPlan($id)->body['queries']);
        $this->assertSame(['Google Jobs "وظائف محاسب الرياض" · Riyadh', 'Google Maps "مكتب محاسبة الرياض" · Riyadh', 'Google Search "وظائف محاسب"'], self::sources($card, true));
        // The last web search goes too: the typed searches are still the plan's.
        $card = $this->change($id, 'searches', self::crossOf($card, 'Google Search "وظائف محاسب"'));
        $this->assertSame([], $this->svc->approvedPlan($id)->body['queries']);
        $this->assertStringContainsString('Search removed.', $card);
        $this->assertSame($plan, $this->svc->approvedPlan($id)->id, 'edited in place: no run is going');

        // A site it skips, read again with its cross.
        $this->assertMatchesRegularExpression('#id="pc-skipped"><dt>Skipped</dt><dd><div class="pchips"><span class="pchip skipped"><s dir="auto">yelp.com</s>#', $card);
        $card = $this->change($id, 'sites', ['op' => 'remove', 'kind' => 'skipped', 'value' => 'yelp.com']);
        $this->assertSame([], $this->svc->getDataset($id)->sources['exclude_hosts']);
        $this->assertStringNotContainsString('id="pc-skipped"', $card);
        $this->assertSame([], $this->dispatcher->dispatched, 'nothing ran');
    }

    public function test_the_prompt_line_plans_again_with_the_change_and_the_new_plan_shows_what_it_changed(): void
    {
        $id = $this->ready();
        $card = $this->change($id, 'change', ['text' => 'only Europe, add phone']);
        $this->assertStringContainsString('Planning again with your change. The card shows the new plan when it is ready.', $card);
        $this->assertSame('Dentists in Casablanca. Only Europe, add phone', $this->svc->getDataset($id)->objective, 'the request with the change');
        $this->assertSame('planning', $this->state($id)->status);
        $this->assertSame([$id], $this->starter->started, 'planned the way the search was');
        $this->assertStringContainsString('Planning:', $this->card($id), 'the card waits for the new plan');

        // The new plan (as planning leaves it): its lines that differ are highlighted.
        $ds = $this->svc->getDataset($id);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['sources' => array_replace($d->sources, ['location' => 'Europe', 'serp_location' => 'Europe'])]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $id, 2, 1, ['queries' => ['dentists europe'], 'seeds' => [], 'entity_type' => 'dentist'],
            PlanStatus::Draft, [], [], ['perCycle' => 300], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($id, [], false, true);
        $card = $this->card($id);
        $this->assertStringContainsString('<p class="msg ok" role="status">Planned again with your change.</p>', $card, 'the card says which of its two paths it took');
        $this->assertMatchesRegularExpression('#class="pc-line changed" id="pc-where"#', $card);
        $this->assertMatchesRegularExpression('#class="pc-line changed" id="pc-sources"#', $card);
        $this->assertMatchesRegularExpression('#class="pc-line" id="pc-rows"#', $card, 'what did not change is not marked');

    }

    public function test_after_the_first_run_the_prompt_line_saves_the_change_as_a_note_for_the_next_run(): void
    {
        $llm = new \App\Lib\Harvester\Llm\FakeLlm();
        $llm->pushExtract(['guidance' => 'only clinics with a website', 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []]);
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $llm, $exec, $this->dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $this->starter);
        RunServiceProvider::set($this->svc);
        $id = $this->ready();
        // A run happened; Find more waits on its card.
        (new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs'))->save(new \App\Lib\Harvester\Domain\Run('r1', $id, 'pv', 1,
            \App\Lib\Harvester\Domain\RunStatus::Complete, '2026-11-18T10:00:00Z', '2026-11-18T10:04:00Z', [], 'complete'));
        $card = $this->change($id, 'change', ['text' => 'only clinics with a website']);
        $this->assertStringContainsString('<p class="msg ok" role="status">Saved as a note. It affects which rows are kept, not where the search looks.</p>', $card);
        $this->assertSame('Dentists in Casablanca', $this->svc->getDataset($id)->objective, 'the request is fixed once the search has run');
        $this->assertSame(['only clinics with a website'], array_column($this->svc->steeringNotes($id), 'text'));
        $this->assertSame([], $this->starter->started, 'not planned again');
    }

    public function test_an_open_question_comes_first_and_keeps_proceed_off_with_its_reason(): void
    {
        $id = $this->ready();
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'waiting',
            'pending' => ['question' => ['text' => 'Do you want companies that buy scraping APIs, or that sell them?', 'options' => ['Buyers', 'Sellers']]]])->toArray()]);
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('data-plan-waits="1"', $page, 'a question opens the card too');
        $this->assertStringContainsString('<a class="btn ghost" href="#details=plan" data-details="plan">Answer the question</a>', $page);

        $card = $this->card($id);
        $this->assertStringContainsString('<span class="pc-qmark" aria-hidden="true">1</span><b dir="auto">Do you want companies that buy scraping APIs, or that sell them?</b>', $card);
        $this->assertStringContainsString('<input type="radio" name="answers[reading]" value="Buyers"><span dir="auto">Buyers</span><span class="pc-best">Best guess</span>', $card);
        $this->assertStringContainsString('<input type="radio" name="answers[reading]" value="Sellers"><span dir="auto">Sellers</span></label>', $card);
        $this->assertStringContainsString('name="other[reading]"', $card);
        $this->assertStringNotContainsString('form="pc-go"', $card, 'no Proceed before there is a plan');
        // A change in words while it waits: the card stays on its question.
        $this->assertStringContainsString('data-pc-questions', $this->change($id, 'change', ['text' => 'only Europe']));
    }

    public function test_editing_find_mores_card_where_no_run_measured_its_pages_keeps_its_figure_and_warning(): void
    {
        // Two runs that measured no pages (300 and 340 page credits, $0.10 and $0.14 of AI): Find more's card is what a run took on
        // average, 320 credits, past a saved 300-credit limit. A change on the card prices it again in the new session, which
        // holds no pass to average: the card keeps its figure, and its limit is weighed again on it.
        $id = \App\Test\Support\SearchStates::done($this->svc, $this->tmpDir, 12, 4, ['passes' => [[300.0, 0.1], [340.0, 0.14]]]);
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['ask_credits' => 300])]);
        $this->svc->searchLoop()->findMore($id, true);
        $before = $this->state($id)->pending;
        $this->assertSame([true, 'credits', 320.0, ['spent' => 0, 'with' => 320, 'cap' => 300]], [$before['review'], $before['crosses'], (float) $before['est_credits'], $before['limit']]);
        $card = $this->change($id, 'rows', ['rows' => '50']);
        $after = $this->state($id)->pending;
        $this->assertSame([true, 'credits', 320.0, 0.12, ['spent' => 0, 'with' => 320, 'cap' => 300]],
            [$after['review'], $after['crosses'], (float) $after['est_credits'], $after['est_ai_usd'], $after['limit']]);
        $this->assertStringStartsWith('About 320 credits and $0.12 of AI', self::line($card, 'cost'));
        $page = $this->get('/datasets/' . $id)->assertOk()->getBody();
        $this->assertStringContainsString('That goes past your 300-credit limit for asking first.', $page, 'the warning stays');
    }

    public function test_outside_the_review_the_card_shows_the_plan_and_changes_nothing(): void
    {
        $id = $this->ready();
        $this->htmx('POST', '/datasets/' . $id . '/search/approve')->assertOk();
        $this->assertSame('running', $this->state($id)->status);
        $card = $this->card($id);
        $this->assertStringContainsString('<h3 id="pc-title">The plan</h3>', $card);
        $this->assertStringNotContainsString('data-pc-edit', $card);
        $this->assertStringNotContainsString('btn primary', $card);
        $card = $this->change($id, 'rows', ['rows' => '10']);
        $this->assertStringContainsString('The plan changes here before the first run. Use Advanced setup to change it now.', $card);
        $this->assertSame(200, (int) $this->svc->getDataset($id)->budget['max_rows']);
        $this->htmx('POST', '/datasets/' . $id . '/plan-card/nonsense')->assertNotFound();

        // The rules the self-check adjusted after run 1 (applied as today): one a line in plain words, for the next runs, with
        // their Undo, until run 2 starts.
        $runs = new \App\Lib\Harvester\Repository\File\FileRunRepository($this->tmpDir . '/runs');
        $sid = $this->state($id)->id;
        // Run 1, the one Proceed started, has ended.
        $first = $this->svc->runs($id)[0] ?? new \App\Lib\Harvester\Domain\Run('r1', $id, 'pv', 1, \App\Lib\Harvester\Domain\RunStatus::Queued, null, null, ['search_id' => $sid], null);
        $this->assertSame([1], array_map(static fn($r): int => $r->cycle, $this->svc->runs($id) ?: [$first]));
        $runs->save($first->with(['status' => 'complete', 'startedAt' => '2026-11-18T10:00:00Z', 'finishedAt' => '2026-11-18T10:04:00Z', 'haltReason' => 'complete']));
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => $d->stats + ['self_check' => ['search_id' => $sid, 'pass' => 1,
            'note' => 'Adjusted after pass 1: added 1 search (clinic websites casablanca); dabadoc.com is read last (few new rows).',
            'adjustments' => [['kind' => 'add_queries', 'queries' => ['clinic websites casablanca']], ['kind' => 'lower_host', 'host' => 'dabadoc.com', 'why' => 'few new rows']], 'undone' => false]]]);
        $card = $this->card($id);
        $this->assertMatchesRegularExpression('#<h4 id="pc-adj-title">Rules adjusted after run 1</h4>\s*<p class="hint">The next runs use them.</p>\s*<ul class="pc-list"><li dir="auto">1 more web search: clinic websites casablanca</li><li dir="auto">dabadoc.com is read last: few new rows</li></ul>#', $card);
        $this->assertStringContainsString('action="/datasets/' . $id . '/adjustments/undo"', $card);
        $this->assertStringNotContainsString('Adjusted after', $card);

        // Undo on the card: it comes back saying so, the search's plan as it was.
        $back = $this->htmx('POST', '/datasets/' . $id . '/adjustments/undo')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<section class="plancard" id="plan-card"[^>]* hx-swap-oob="true">#', $back, 'the card, out of band');
        $this->assertStringContainsString('Undone: the search runs as planned from the next run.', $back);
        $this->assertStringNotContainsString('/adjustments/undo', $back);

        // Once run 2 has started the card says nothing of them: the run uses them (Details, Runs keeps them).
        $runs->save(new \App\Lib\Harvester\Domain\Run('r2', $id, 'pv', 2, \App\Lib\Harvester\Domain\RunStatus::Running, '2026-11-18T10:05:00Z', null, ['search_id' => $sid], null));
        $this->assertStringNotContainsString('pc-adj', $this->card($id));
    }
}
