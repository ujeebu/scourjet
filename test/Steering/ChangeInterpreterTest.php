<?php
namespace App\Test\Steering;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Service\AiActions;
use App\Lib\Harvester\Steering\{ChangeInterpreter, ChangeReading};
use PHPUnit\Framework\TestCase;

/**
 * The change interpreter (item 3 of the command center polish, "How I read your change"): one AI call reads a person's change
 * to the plan into what it does to the request, what one row is, what makes it count, the place, the columns, the conditions
 * and the searches. The model is told the plan with each search and site search numbered, and names them by number only, so
 * a reading never names a search the plan does not have. Its answer is cleaned and held to the plan it was told.
 */
final class ChangeInterpreterTest extends TestCase
{
    /** The plan as the interpreter is told it (the production case of ux-tweak-case.md, trimmed). */
    private const CONTEXT = [
        'request' => "Find remote PHP jobs that require or prefer a master's degree and that can accept a Canadian or Moroccan national",
        'row' => 'remote PHP job',
        'criteria' => "requires or prefers a master's degree; accepts Canadian or Moroccan nationals",
        'where' => '',
        'columns' => ['Job title', 'Company', 'Degree requirement', 'Accepted nationalities'],
        'searches' => ['remote PHP jobs master degree', 'remote PHP developer Morocco work authorization', 'remote PHP jobs Canada accepted', 'senior PHP engineer remote'],
        'site_searches' => ['linkedin: remote PHP developer, Canada', 'linkedin: remote PHP developer, Morocco'],
        'rows_cap' => 200,
    ];

    /** A model answer in the schema's shape: nothing changed, unless $over says so. @param array<string, mixed> $over */
    private static function answer(array $over = []): array
    {
        $same = ['changed' => false, 'after' => ''];
        return array_replace(['request' => $same, 'row_kind' => $same, 'row_criteria' => $same, 'where' => $same, 'conditions' => [],
            'columns_add' => [], 'columns_remove' => [], 'searches_drop' => [], 'searches_add' => [], 'site_searches_drop' => [],
            'rows_only' => false, 'unchanged_why' => ''], $over);
    }

    public function test_the_prompt_lists_the_plan_and_lets_the_request_change_only_when_asked(): void
    {
        $fake = new FakeLlm();
        [$m, $opts] = (new ChangeInterpreter($fake, 'fast'))->call(self::CONTEXT, 'drop the second condition', 1500);
        $this->assertStringContainsString('SEARCHES (', $m[1]['content']);
        $this->assertStringContainsString('only when the person asks', $m[0]['content']);
        $this->assertSame(['system', 'user'], array_column($m, 'role'));
        $this->assertSame(['model' => 'fast', 'max_tokens' => 1500], $opts);
        $this->assertSame(['model' => 'fast'], (new ChangeInterpreter($fake, 'fast'))->call(self::CONTEXT, 'x')[1], 'no room given: the client\'s own');

        // The plan, line by line, each search and site search with the number the answer names it by.
        $this->assertSame([
            "REQUEST: Find remote PHP jobs that require or prefer a master's degree and that can accept a Canadian or Moroccan national",
            'ONE ROW: remote PHP job',
            "WHAT MAKES IT COUNT: requires or prefers a master's degree; accepts Canadian or Moroccan nationals",
            'WHERE: anywhere',
            'COLUMNS: Job title, Company, Degree requirement, Accepted nationalities',
            'SEARCHES (4):',
            '[0] remote PHP jobs master degree',
            '[1] remote PHP developer Morocco work authorization',
            '[2] remote PHP jobs Canada accepted',
            '[3] senior PHP engineer remote',
            'SITE SEARCHES (2):',
            '[0] linkedin: remote PHP developer, Canada',
            '[1] linkedin: remote PHP developer, Morocco',
            'ROW CAP: 200',
            'CHANGE: drop the second condition',
        ], explode("\n", $m[1]['content']));

        // The rules, in generic words.
        foreach (['never add a condition they did not ask for', 'rewrite the whole request in their terms', 'drop a search only when it contradicts the changed request',
            'new searches to replace searches dropped', 'the searches that find rows of the changed request', 'in the style and language of the plan\'s own', 'remove a column only when the person asks',
            'its only purpose is a condition the change drops', 'only about which rows to keep', 'only from the lists given'] as $rule) {
            $this->assertStringContainsString($rule, strtolower($m[0]['content']), $rule);
        }
        // The lists' bounds are told, as the schema gives them.
        $this->assertStringContainsString('at most 60 searches_drop', $m[0]['content']);
        $this->assertSame(60, ChangeInterpreter::schema()['properties']['searches_drop']['maxItems']);
    }

    public function test_the_plan_told_is_one_line_per_entry_whatever_its_text(): void
    {
        $ctx = ['request' => "Find shops\nthat open late", 'row' => '', 'criteria' => '', 'where' => 'Old town', 'columns' => [],
            'searches' => ["late shops\nold town", ''], 'site_searches' => [], 'rows_cap' => 0];
        [$m] = (new ChangeInterpreter(new FakeLlm(), 'fast'))->call($ctx, "  only\n\nthe ones open on Sunday  ");
        $this->assertSame(['REQUEST: Find shops that open late', 'ONE ROW: not stated', 'WHAT MAKES IT COUNT: not stated', 'WHERE: Old town', 'COLUMNS: none',
            'SEARCHES (2):', '[0] late shops old town', '[1] ', 'SITE SEARCHES (0):', 'none', 'ROW CAP: none', 'CHANGE: only the ones open on Sunday'],
            explode("\n", $m[1]['content']), 'an empty search keeps its number, so the numbers stay the plan\'s');
    }

    public function test_the_schema_asks_every_part_and_names_searches_by_number(): void
    {
        $s = ChangeInterpreter::schema();
        $this->assertSame(['request', 'row_kind', 'row_criteria', 'where', 'conditions', 'columns_add', 'columns_remove', 'searches_drop', 'searches_add',
            'site_searches_drop', 'rows_only', 'unchanged_why'], $s['required']);
        $this->assertSame(array_keys($s['properties']), $s['required']);
        foreach (['request', 'row_kind', 'row_criteria', 'where'] as $k) {
            $this->assertSame(['changed', 'after'], $s['properties'][$k]['required'], $k);
            $this->assertSame('boolean', $s['properties'][$k]['properties']['changed']['type'], $k);
        }
        $this->assertSame('integer', $s['properties']['searches_drop']['items']['type'], 'C22: a search is named by its number, never by free text');
        $this->assertSame('integer', $s['properties']['site_searches_drop']['items']['type']);
        $this->assertSame(['what', 'before', 'after'], $s['properties']['conditions']['items']['required']);
        $this->assertSame('boolean', $s['properties']['rows_only']['type']);
    }

    public function test_the_answer_is_cleaned_and_unchanged_parts_are_null(): void
    {
        $fake = (new FakeLlm())->pushExtract(self::answer([
            'request' => ['changed' => true, 'after' => "  Find remote PHP jobs that require\n or prefer a master's degree  "],
            'row_kind' => ['changed' => false, 'after' => 'ignored, unchanged'],
            'row_criteria' => ['changed' => true, 'after' => "requires or prefers a master's degree"],
            'conditions' => [
                ['what' => ' Nationality ', 'before' => 'Canadian or Moroccan', 'after' => 'any nationality'],
                ['what' => 'nationality', 'before' => 'again', 'after' => 'twice'],
                ['what' => '', 'before' => 'a', 'after' => 'b'],
                ['what' => 'Degree', 'before' => "master's", 'after' => "Master's"],
                'not a condition',
            ],
            'columns_remove' => ['Accepted nationalities', ' accepted  nationalities ', '', 7],
            'searches_drop' => [1, 2, 1, -1, '2', 'x', 9],
            'searches_add' => ['remote PHP developer work authorization', 'Remote PHP developer  work authorization', '', 'remote PHP jobs master degree'],
            'site_searches_drop' => [0, 1, 1, 5],
            'unchanged_why' => '  ',
        ]));
        $r = (new ChangeInterpreter($fake, 'fast'))->read(self::CONTEXT, 'remove the Canadian or Moroccan national constraints');

        $this->assertSame("Find remote PHP jobs that require or prefer a master's degree", $r->request, 'trimmed, its spaces as one');
        $this->assertNull($r->kind, 'changed false gives null, whatever its after says');
        $this->assertSame("requires or prefers a master's degree", $r->criteria);
        $this->assertNull($r->where);
        $this->assertSame([['what' => 'Nationality', 'before' => 'Canadian or Moroccan', 'after' => 'any nationality']], $r->conditions,
            'one per condition, never one unnamed, nor one whose before and after are the same words');
        $this->assertSame(['Accepted nationalities'], $r->columnsRemove, 'one, as COLUMNS spells it');
        $this->assertSame([1, 2], $r->searchesDrop, 'the numbers of searches the plan has, each once');
        $this->assertSame(['remote PHP developer work authorization'], $r->searchesAdd, 'each once, never one the plan has');
        $this->assertSame([0, 1], $r->siteSearchesDrop);
        $this->assertSame([], $r->columnsAdd);
        $this->assertFalse($r->rowsOnly);
        $this->assertSame('', $r->why);
        $this->assertFalse($r->isEmpty());
        $this->assertStringContainsString('CHANGE: remove the Canadian or Moroccan national constraints', $fake->lastUserMessage());
        $this->assertSame(ChangeInterpreter::schema(), $fake->calls[0]['schema']);
    }

    public function test_rows_only_with_a_reason(): void
    {
        $fake = (new FakeLlm())->pushExtract(self::answer(['rows_only' => true, 'unchanged_why' => ' It is about which rows are kept. ']));
        $r = (new ChangeInterpreter($fake, 'fast'))->read(self::CONTEXT, 'only keep the ones posted this month');
        $this->assertTrue($r->rowsOnly);
        $this->assertSame('It is about which rows are kept.', $r->why);
        $this->assertTrue($r->isEmpty(), 'nothing in the plan changes');

        // Rows only, the request said again as the plan has it and a search dropped that the plan has not: still rows only.
        $fake = (new FakeLlm())->pushExtract(self::answer(['rows_only' => true, 'unchanged_why' => 'About rows.',
            'request' => ['changed' => true, 'after' => self::CONTEXT['request']], 'searches_drop' => [7]]));
        $r = (new ChangeInterpreter($fake, 'fast'))->read(self::CONTEXT, 'only keep the ones posted this month');
        $this->assertSame([true, true, 'About rows.'], [$r->rowsOnly, $r->isEmpty(), $r->why]);
    }

    public function test_a_change_to_the_plan_is_never_rows_only(): void
    {
        // The model said rows only, and changed the plan too: the plan's change stands (the production case's change was a
        // condition of the request, read as a note that only the row check used).
        $r = ChangeReading::fromArray(self::answer(['rows_only' => true, 'unchanged_why' => 'About rows.', 'searches_drop' => [1]]));
        $this->assertFalse($r->rowsOnly);
        $this->assertFalse($r->isEmpty());
        $this->assertSame('About rows.', $r->why);
    }

    public function test_the_reading_is_held_to_the_plan_it_was_told(): void
    {
        $fake = (new FakeLlm())->pushExtract(self::answer([
            'request' => ['changed' => true, 'after' => self::CONTEXT['request']],   // the same request: no change
            'row_kind' => ['changed' => true, 'after' => '  Remote PHP job '],        // the same kind, other case and spaces
            'where' => ['changed' => true, 'after' => ''],                            // anywhere, as it is
            'conditions' => [['what' => 'Nationality', 'before' => 'Canadian or Moroccan', 'after' => 'any']],
            'columns_add' => ['Company', 'Salary'],
            'columns_remove' => ['Unknown column', 'company'],
            'searches_drop' => [3, 4, 60],
            'searches_add' => ['SENIOR php engineer remote'],
            'site_searches_drop' => [2],
        ]));
        $r = (new ChangeInterpreter($fake, 'fast'))->read(self::CONTEXT, 'x');
        $this->assertSame([null, null, null], [$r->request, $r->kind, $r->where], 'a part that stays as the plan has it is unchanged');
        $this->assertSame([], $r->conditions, 'no condition without a new request');
        $this->assertSame(['Salary'], $r->columnsAdd, 'a column the plan has is not added again');
        $this->assertSame(['Company'], $r->columnsRemove, 'only a column of the plan, as it spells it');
        $this->assertSame([3], $r->searchesDrop, 'only a number of the plan\'s searches');
        $this->assertSame([], $r->searchesAdd, 'never a search the plan has');
        $this->assertSame([], $r->siteSearchesDrop);

        $where = ChangeReading::fromArray(self::answer(['where' => ['changed' => true, 'after' => ' Old town ']]))->within(['where' => 'Harbour'] + self::CONTEXT);
        $this->assertSame('Old town', $where->where);
        $anywhere = ChangeReading::fromArray(self::answer(['where' => ['changed' => true, 'after' => '']]))->within(['where' => 'Harbour'] + self::CONTEXT);
        $this->assertSame('', $anywhere->where, 'changed to anywhere: empty, not null');
        $this->assertFalse($anywhere->isEmpty());
        $this->assertNull(ChangeReading::fromArray(self::answer(['row_kind' => ['changed' => true, 'after' => ' ']]))->kind, 'no row kind is empty');
        $this->assertNull(ChangeReading::fromArray(self::answer(['request' => ['changed' => true, 'after' => '']]))->request, 'no request is empty');
    }

    public function test_strings_and_lists_are_capped(): void
    {
        $r = ChangeReading::fromArray(self::answer([
            'request' => ['changed' => true, 'after' => str_repeat('r', 400)],
            'where' => ['changed' => true, 'after' => str_repeat('w', 400)],
            'conditions' => array_map(static fn(int $i): array => ['what' => "c$i " . str_repeat('x', 300), 'before' => 'a', 'after' => 'b'], range(1, 15)),
            'columns_add' => array_map(static fn(int $i): string => "column $i", range(1, 30)),
            'searches_drop' => range(0, 99),
            'searches_add' => array_map(static fn(int $i): string => "search $i", range(1, 99)),
            'unchanged_why' => str_repeat('y', 400),
        ]));
        $this->assertSame([300, 200, 200], [mb_strlen((string) $r->request), mb_strlen((string) $r->where), mb_strlen($r->why)]);
        $this->assertSame(200, mb_strlen($r->conditions[0]['what']));
        $this->assertCount(ChangeReading::BOUNDS['conditions'], $r->conditions);
        $this->assertSame([20, 60, 20], [count($r->columnsAdd), count($r->searchesDrop), count($r->searchesAdd)],
            'searches added are fewer: each is text, and the answer must fit its output room (test below)');
        $this->assertSame(['conditions', 'columns_add', 'searches_drop', 'searches_add'], $r->capped, 'each list cut is said');
    }

    public function test_a_reading_kept_and_read_back_is_the_same(): void
    {
        $r = ChangeReading::fromArray(self::answer([
            'request' => ['changed' => true, 'after' => "Find remote PHP jobs that require or prefer a master's degree"],
            'conditions' => [['what' => 'Nationality', 'before' => 'Canadian or Moroccan', 'after' => 'any nationality']],
            'columns_remove' => ['Accepted nationalities'], 'searches_drop' => [1, 2], 'searches_add' => ['remote PHP developer'], 'site_searches_drop' => [0],
            'unchanged_why' => '',
        ]));
        $this->assertSame($r->toArray(), ChangeReading::fromArray($r->toArray())->toArray());
        $this->assertSame(['changed' => true, 'after' => "Find remote PHP jobs that require or prefer a master's degree"], $r->toArray()['request']);
        $this->assertSame(['changed' => false, 'after' => ''], $r->toArray()['where'], 'unchanged as the model says it');
        $this->assertSame([...array_keys(ChangeInterpreter::schema()['properties']), 'capped'], array_keys($r->toArray()), 'in the answer\'s own shape, and what it capped');
        $this->assertSame([], $r->capped);
        $this->assertTrue(ChangeReading::fromArray([])->isEmpty(), 'nothing said: nothing changes');
    }

    /**
     * Review I1: a list cut at its bound is said (capped), never cut silently. It is counted on the answer's distinct entries, before
     * the plan holds them: the searches the plan already has leave a capped list below its bound, and repeats are no cut.
     */
    public function test_a_list_cut_at_its_bound_says_so(): void
    {
        $adds = static fn(int $n, int $from = 1): array => array_map(static fn(int $i): string => "remote PHP developer work authorization $i", range($from, $from + $n - 1));
        $read = static fn(array $over, array $ctx = self::CONTEXT): ChangeReading => (new ChangeInterpreter((new FakeLlm())->pushExtract(self::answer($over)), 'fast'))->read($ctx, 'x');

        $r = $read(['searches_add' => $adds(25)]);
        $this->assertSame([20, ['searches_add']], [count($r->searchesAdd), $r->capped], '25 asked, 20 kept: said');
        $this->assertSame(['searches_add'], ChangeReading::fromArray($r->toArray())->capped, 'kept and read back');
        $this->assertSame(['searches_add'], $r->within(self::CONTEXT)->capped);

        // Six of the 25 are searches the plan has: 19 new ones are kept, below the bound, and the list is still capped.
        $ctx = ['searches' => [...self::CONTEXT['searches'], ...$adds(6, 20)]] + self::CONTEXT;
        $r = $read(['searches_add' => $adds(25)], $ctx);
        $this->assertSame([19, ['searches_add']], [count($r->searchesAdd), $r->capped]);

        $this->assertSame(['searches_add'], $read(['searches_add' => $adds(20)])->capped, 'filled to its bound: the change may have asked for more');
        $this->assertSame([], $read(['searches_add' => $adds(19)])->capped);
        $repeats = [...$adds(17), ...array_map('strtoupper', $adds(5))];
        $r = $read(['searches_add' => $repeats]);
        $this->assertSame([17, []], [count($r->searchesAdd), $r->capped], '22 answered, 17 distinct: repeats are no cut');

        // A plan of more searches than one reading drops: 70 dropped of 80, 60 kept, said.
        $ctx = ['searches' => array_map(static fn(int $i): string => "search $i", range(0, 79))] + self::CONTEXT;
        $r = $read(['searches_drop' => range(0, 69)], $ctx);
        $this->assertSame([60, range(0, 59), ['searches_drop']], [count($r->searchesDrop), $r->searchesDrop, $r->capped]);
        $this->assertSame(['searches_drop'], ChangeReading::fromArray($r->toArray(), $ctx)->capped);

        $both = $read(['searches_drop' => range(0, 69), 'searches_add' => $adds(25), 'columns_add' => array_map(static fn(int $i): string => "column $i", range(1, 20))], $ctx);
        $this->assertSame(['columns_add', 'searches_drop', 'searches_add'], $both->capped, 'in the bounds\' order');
        $this->assertSame([], $read(['conditions' => array_map(static fn(int $i): array => ['what' => "c$i", 'before' => 'a', 'after' => 'b'], range(1, 12))])->capped,
            'conditions without a new request are none, so none is cut');
    }

    /**
     * Preflight C22: a long reading fits the change's output room (AiActions::MAX_TOKENS, counted over at 3 characters a token as
     * Money\WorstCost counts it). Its searches are numbers, so dropping many costs a few tokens each: here a new request, two
     * conditions, a column removed, 60 searches dropped and 20 added in the plan's style, each of the plan's own length.
     */
    public function test_a_long_reading_fits_its_output_room(): void
    {
        $search = 'remote PHP developer master degree work authorization';
        $long = self::answer([
            'request' => ['changed' => true, 'after' => str_repeat('r', 300)],
            'row_criteria' => ['changed' => true, 'after' => str_repeat('c', 200)],
            'conditions' => [['what' => str_repeat('w', 30), 'before' => str_repeat('b', 60), 'after' => str_repeat('a', 60)],
                ['what' => str_repeat('w', 30), 'before' => str_repeat('b', 60), 'after' => str_repeat('a', 60)]],
            'columns_remove' => ['Accepted nationalities'],
            'searches_drop' => range(0, 59),
            'searches_add' => array_map(static fn(int $i): string => "$search $i", range(1, ChangeReading::BOUNDS['searches_add'])),
            'unchanged_why' => str_repeat('y', 100),
        ]);
        $tokens = (int) ceil(strlen((string) json_encode($long, JSON_UNESCAPED_UNICODE)) / 3);
        $this->assertLessThan(AiActions::maxTokens('change'), $tokens);
        $this->assertSame(1500, AiActions::maxTokens('change'));
    }
}
