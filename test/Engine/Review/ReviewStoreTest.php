<?php

declare(strict_types=1);

namespace App\Test\Engine\Review;

use App\Lib\Engine\Review\{PlanReading, RequestSet, Review, ReviewBoard, ReviewData, ReviewForm, ReviewParts, ReviewRequest};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Reviews: the form's reading (Good or Fix per part, a take for a fix, All good), the score (the share of parts accepted
 * unchanged), the store (a new review replaces the earlier one), and the list's figures (states, filters, what needs review
 * first, the learning and held-out averages apart, the spend, the next request to review).
 */
final class ReviewStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_review_store_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_review_store_');
    }

    /** @return array<string, mixed> a saved plan record */
    public static function record(string $id, int $version = 1, string $status = 'planned'): array
    {
        return ['id' => $id, 'version' => $version, 'status' => $status, 'request' => 'x',
            'structure' => ['objective' => 'Bakeries in a town', 'schema' => [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone', 'type' => 'phone']],
                'sources' => ['entity_type' => 'bakery', 'serp_location' => 'A town', 'languages' => ['fr', 'en'],
                    'constraints' => [['column' => 'rating', 'comparison' => 'at_least', 'bound' => '4']]]],
            'plan' => ['queries' => ['boulangerie'], 'v2' => ['model' => 'm', 'one_row' => 'a bakery in the town', 'notes' => ['bakeries only'], 'actions' => [
                ['tool' => 'maps_search', 'query' => 'boulangerie', 'language' => 'fr', 'why' => 'places as rows'],
                ['tool' => 'site_search:guide.test', 'site' => 'guide.test', 'query' => 'boulangerie', 'role' => 'lists_rows', 'why' => 'its search'],
                ['tool' => 'site_web_search', 'site' => 'list.test', 'query' => 'site:list.test bakeries', 'why' => 'a site'],
                ['tool' => 'web_search', 'query' => 'bakeries town', 'why' => 'pages'],
                ['tool' => 'read_listing', 'url' => 'https://dir.test/bakeries', 'role' => 'lists_rows', 'why' => 'a listing'],
            ]]],
            'model' => 'm', 'usd' => 0.3, 'seconds' => 20.0, 'at' => '2026-11-23T10:00:00Z', 'history' => []]
            + ($status === 'failed' ? ['error' => 'RuntimeException: no answer'] : []);
    }

    /** @param array<string, string> $fixes part => take */
    private static function review(string $id, array $fixes = [], int $version = 1, string $at = '2026-11-23T11:00:00Z'): Review
    {
        $parts = [];
        foreach (ReviewParts::keys() as $p) {
            $parts[$p] = isset($fixes[$p]) ? ['verdict' => Review::FIX, 'take' => $fixes[$p], 'proposed' => 'what it proposed'] : ['verdict' => Review::GOOD];
        }
        return new Review($id, $version, $parts, 'admin@example.com', $at);
    }

    public function test_the_score_is_the_share_of_parts_accepted_unchanged(): void
    {
        $this->assertSame(100, self::review('a')->score());
        $two = self::review('a', ['tools' => 'use maps', 'sites' => 'add the guide']);
        $this->assertSame(67, $two->score());
        $this->assertSame(['tools', 'sites'], $two->fixed());
        $this->assertSame(0, self::review('a', array_fill_keys(ReviewParts::keys(), 'no'))->score());
    }

    public function test_a_review_is_stored_and_a_new_one_replaces_it(): void
    {
        $store = (new ReviewData($this->dir))->reviews();
        $store->put(self::review('a', ['columns' => 'add the phone']));
        $got = $store->get('a');
        $this->assertSame(83, $got->score());
        $this->assertSame('add the phone', $got->take('columns'));
        $this->assertSame('what it proposed', $got->proposed('columns'));
        $this->assertSame('admin@example.com', $got->by);
        $this->assertSame(83, json_decode((string) file_get_contents($this->dir . '/reviews/a.json'), true)['score'], 'the file says its score');
        $store->put(self::review('a'));
        $this->assertSame(100, $store->get('a')->score());
        $this->assertCount(1, $store->all());
        $this->assertNull($store->get('../a'), 'no path out of the folder');
    }

    public function test_the_form_needs_each_part_answered_and_a_take_for_each_fix(): void
    {
        $plan = new PlanReading(self::record('a'));
        $form = ReviewForm::fromPost(['plan_version' => '1', 'verdict' => ['one_row' => 'good', 'columns' => 'fix', 'tools' => 'maybe'], 'take' => ['columns' => '  ']]);
        $errors = $form->errors();
        $this->assertSame('Say what it should be.', $errors['columns']);
        $this->assertSame('Choose Good or Fix.', $errors['tools']);
        $this->assertArrayNotHasKey('one_row', $errors);
        $this->assertCount(5, $errors);

        $ok = ReviewForm::fromPost(['plan_version' => '1', 'verdict' => array_replace(array_fill_keys(ReviewParts::keys(), 'good'), ['sites' => 'fix']),
            'take' => ['sites' => "add the town's own guide\r\nand its listing", 'tools' => 'ignored: Good']]);
        $this->assertSame([], $ok->errors());
        $r = $ok->review('a', $plan, 'admin@example.com', '2026-11-23T12:00:00Z');
        $this->assertSame(['sites'], $r->fixed());
        $this->assertSame("add the town's own guide\nand its listing", $r->take('sites'));
        $this->assertSame('guide.test (site search), list.test (site web search), dir.test (read listing)', $r->proposed('sites'), 'what the plan proposed is kept');
        $this->assertSame('', $r->take('tools'));
        $this->assertSame(1, $r->planVersion);
    }

    public function test_all_good_accepts_every_part(): void
    {
        $form = ReviewForm::fromPost(['all_good' => '1', 'plan_version' => '1', 'verdict' => ['tools' => 'fix']]);
        $this->assertSame([], $form->errors());
        $this->assertSame(100, $form->review('a', new PlanReading(self::record('a')), 'x', 'y')->score());
    }

    public function test_a_plan_is_read_into_its_parts(): void
    {
        $p = new PlanReading(self::record('a'));
        $this->assertSame('a bakery in the town', $p->oneRow());
        $this->assertSame(['rating at least 4'], $p->criteria());
        $this->assertSame(['name', 'phone'], array_column($p->columns(), 'name'));
        $this->assertSame('A town', $p->place());
        $this->assertSame(['fr', 'en'], $p->languages());
        $this->assertSame([['tool' => 'maps_search', 'count' => 1], ['tool' => 'site_search', 'count' => 1], ['tool' => 'site_web_search', 'count' => 1],
            ['tool' => 'web_search', 'count' => 1], ['tool' => 'read_listing', 'count' => 1]], $p->tools());
        $this->assertSame('bakeries', $p->terms()[2]['query'], "a site web search's words, without its site: prefix");
        $this->assertSame(['bakeries only'], $p->notes());
        $this->assertSame('', $p->fallback());
        $this->assertSame('"boulangerie" [fr]; "boulangerie"; "bakeries"; "bakeries town"', $p->proposed(ReviewParts::TERMS));
        $this->assertSame('A town; languages: fr, en', $p->proposed(ReviewParts::PLACE));
    }

    public function test_a_plan_v1_drafted_is_read_from_v1_keys_with_its_message(): void
    {
        $rec = self::record('a');
        $rec['plan'] = ['queries' => ['bakeries town', 'site:list.test bakeries'], 'inputs' => [['query' => 'bakery', 'params' => ['search_type' => 'maps', 'lang' => 'fr']],
            ['site' => 'guide.test', 'search' => ['q' => 'bakery']]], 'seeds' => ['https://dir.test/b'],
            'v2' => ['model' => 'm', 'fallback' => 'Planned by the earlier planner: the planning model gave no answer']];
        $p = new PlanReading($rec);
        $this->assertSame('Planned by the earlier planner: the planning model gave no answer', $p->fallback());
        $this->assertSame(['web_search', 'site_web_search', 'maps_search', 'site_search', 'read_listing'], array_column($p->actions(), 'tool'));
        $this->assertSame(['list.test', 'guide.test', 'dir.test'], array_column($p->sites(), 'host'));
        $this->assertSame('bakery', $p->oneRow(), "the setup's entity type when the planner said none");
    }

    public function test_the_board_says_each_state_and_lists_what_needs_review_first(): void
    {
        $set = RequestSet::of([
            new ReviewRequest('en-a', 'en', 'Bakeries in a town', 'easy', 'local businesses', false, false),
            new ReviewRequest('en-b', 'en', 'Software firms by size', 'hard', 'companies', true, false),
            new ReviewRequest('fr-c', 'fr', 'Boulangeries', 'easy', 'local businesses', false, false),
            new ReviewRequest('es-d', 'es', 'Restaurantes', 'medium', 'local businesses', true, false),
            new ReviewRequest('ar-e', 'ar', 'مطاعم', 'medium', 'videos', false, true),
        ]);
        $data = new ReviewData($this->dir);
        $data->plans()->put('en-a', self::record('en-a'));
        $data->plans()->put('en-b', self::record('en-b'));
        $data->plans()->put('fr-c', self::record('fr-c', 2));
        $data->plans()->put('es-d', self::record('es-d', 1, 'failed'));
        $data->reviews()->put(self::review('en-a', ['tools' => 'maps first']));
        $data->reviews()->put(self::review('en-b'));
        $data->reviews()->put(self::review('fr-c', [], 1));   // of plan 1: plan 2 is to review
        $data->spend()->add('en-a', 0.3, true, 'generate', 'now');
        $board = new ReviewBoard($set, $data, 6.0);

        $status = array_map(static fn($e): string => $e->status, $board->entries());
        $this->assertSame(['reviewed', 'reviewed', 'to_review', 'failed', 'not_planned'], $status);
        $this->assertSame(['all' => 5, 'to_review' => 1, 'failed' => 1, 'not_planned' => 1, 'reviewed' => 2], $board->counts());
        $this->assertSame(['fr-c', 'es-d', 'ar-e', 'en-a', 'en-b'], array_map(static fn($e): string => $e->request->id, $board->filtered([])));
        $this->assertSame(['learning' => 83.0, 'learning_n' => 1, 'held_out' => 100.0, 'held_out_n' => 1], $board->averages());
        $this->assertSame(['usd' => 0.3, 'cap' => 6.0, 'attempts' => 1], $board->spend());
        $this->assertSame('fr-c', $board->next('en-a'));
        $this->assertNull($board->next('fr-c'), 'none left but itself');

        $only = static fn(array $f): array => array_map(static fn($e): string => $e->request->id, $board->filtered($board->filters($f)));
        $this->assertSame(['fr-c', 'es-d', 'en-a'], $only(['kind' => 'local businesses']));
        $this->assertSame(['en-a'], $only(['q' => 'BAKER']));
        $this->assertSame(['es-d', 'en-b'], $only(['set' => 'held_out']));
        $this->assertSame(['ar-e'], $only(['language' => 'ar']));
        $this->assertSame(['en-a', 'en-b'], $only(['status' => 'reviewed']));
        $this->assertSame(['fr-c', 'es-d', 'ar-e', 'en-a', 'en-b'], $only(['language' => 'xx', 'status' => 'nonsense']), 'an unknown value filters nothing');
        $this->assertSame(['en', 'fr', 'es', 'ar'], $board->options()['language']);
    }

    public function test_a_held_out_request_planned_again_shows_its_score_before(): void
    {
        $data = new ReviewData($this->dir);
        $rec = self::record('en-b', 2);
        $rec['history'] = [['plan' => self::record('en-b'), 'review' => self::review('en-b', ['tools' => 'x'])->toArray(), 'score' => 83]];
        $data->plans()->put('en-b', $rec);
        $board = new ReviewBoard(RequestSet::of([new ReviewRequest('en-b', 'en', 'Software firms', 'hard', 'companies', true, false)]), $data, 6.0);
        $e = $board->entry('en-b');
        $this->assertSame('to_review', $e->status);
        $this->assertSame(83, $e->before());
        $this->assertNull($e->score());
    }
}
