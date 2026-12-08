<?php
namespace Test\Validators;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Validators\RequestConditions;
use PHPUnit\Framework\TestCase;

/**
 * The conditions a request requires of every row that are no range (the parked change
 * condition_columns): the drafter's marks on yes/no columns, read as data, and a row's standing on
 * each from the pages its values were read on. Made-up searches of two kinds: nothing here, nor in
 * the code, names a condition.
 */
final class RequestConditionsTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** A made-up search: bakeries that deliver on weekends, with their website. */
    private const SCHEMA = [
        ['name' => 'bakery', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'delivers_on_weekends', 'type' => 'boolean', 'required' => true, 'role' => 'value', 'condition' => 'delivers on weekends', 'expected' => 'yes'],
        ['name' => 'delivery_area', 'type' => 'string', 'role' => 'value'],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
    ];

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        putenv(Parked::ENV);
        $this->restoreSwitches();
    }

    public function test_the_drafters_marks_are_data_on_yes_no_columns_and_apply_only_while_the_change_is_on(): void
    {
        $this->assertSame(['delivers_on_weekends' => ['condition' => 'delivers on weekends', 'expected' => true]], RequestConditions::marked(self::SCHEMA));
        $this->assertSame([], RequestConditions::of(self::SCHEMA), 'off as committed: a drafted mark does nothing');
        putenv(Parked::ENV . '=' . RequestConditions::SWITCH);
        $this->assertSame(RequestConditions::marked(self::SCHEMA), RequestConditions::of(self::SCHEMA));

        // The mark survives the pass's config (Field objects), as the reader and the pass read it.
        $fields = JobConfig::fromArray(['objective' => 'x', 'schema' => self::SCHEMA])->schema();
        $this->assertSame('delivers on weekends', $fields[1]->condition);
        $this->assertTrue($fields[1]->expected);
        $this->assertSame('', $fields[2]->condition);
        $this->assertSame(RequestConditions::marked(self::SCHEMA), RequestConditions::marked($fields));

        // A request for rows WITHOUT something: "no" meets it. A mark on a text column, or with no answer, is none.
        $without = [['name' => 'n', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'has_waiting_list', 'type' => 'boolean', 'condition' => 'has a waiting list', 'expected' => 'no'],
            ['name' => 'opening_hours', 'type' => 'string', 'condition' => 'opens early', 'expected' => 'yes'],
            ['name' => 'parking', 'type' => 'boolean', 'condition' => 'has parking']];
        $this->assertSame(['has_waiting_list' => ['condition' => 'has a waiting list', 'expected' => false]], RequestConditions::marked($without));
        $this->assertSame(['condition' => '', 'expected' => null], RequestConditions::mark(new Field('x', 'boolean')));
    }

    public function test_an_answer_is_a_truth_value_or_a_yes_no_word_never_a_phrase(): void
    {
        foreach ([[true, true], ['yes', true], ['Yes', true], ['true', true], ['oui', true], [1, true], [false, false], ['no', false], ['nein', false]] as [$v, $want]) {
            $this->assertSame($want, RequestConditions::answer($v), var_export($v, true));
        }
        foreach ([null, '', 'Weekend delivery program', 'A delivery service', 'API access', 2] as $v) {
            $this->assertNull(RequestConditions::answer($v), var_export($v, true) . ': a phrase near the condition says neither');
        }
    }

    public function test_an_entry_leaves_a_condition_unknown_when_it_gives_no_answer_of_its_own(): void
    {
        $c = RequestConditions::marked(self::SCHEMA);
        $this->assertSame([], RequestConditions::unknown(['delivers_on_weekends' => 'yes'], [], $c));
        $this->assertSame(['delivers_on_weekends'], RequestConditions::unknown(['bakery' => 'Crumb'], [], $c), 'empty');
        $this->assertSame(['delivers_on_weekends'], RequestConditions::unknown(['delivers_on_weekends' => 'Weekend orders welcome'], [], $c), 'no yes/no answer');
        $this->assertSame(['delivers_on_weekends'], RequestConditions::unknown(['delivers_on_weekends' => 'yes'], ['delivers_on_weekends' => ['unverified']], $c), 'its page does not show it');
        $this->assertSame([], RequestConditions::unmet(['delivers_on_weekends' => 'yes'], $c));
        $this->assertSame(['delivers_on_weekends'], RequestConditions::unmet(['delivers_on_weekends' => 'no'], $c));
    }

    /** A stored row: its values, each read on a page (url, via, flags). @param array<string, list<array<string,mixed>>> $sources */
    private static function row(array $fields, array $sources): DatasetRow
    {
        return new DatasetRow('r1', 'ds', 1, $fields, ['source' => 'extract', 'host' => 'guide.test', 'url' => 'https://guide.test/best-bakeries'],
            [], 50, 'pending', null, 'r1', $sources);
    }

    public function test_a_rows_standing_its_own_page_decides_a_no_and_any_page_that_shows_it_a_yes(): void
    {
        $c = RequestConditions::marked(self::SCHEMA);
        $list = 'https://guide.test/best-bakeries';
        $state = static fn(DatasetRow $r): string => RequestConditions::standing($r, $c, self::SCHEMA)['delivers_on_weekends']['state'];

        // A guide's yes, shown in the entry's own block: met.
        $this->assertSame(RequestConditions::MET, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'yes'],
            ['delivers_on_weekends' => [['value' => 'yes', 'url' => $list]]])));
        // A guide's no: only its own page can say so. It waits.
        $this->assertSame(RequestConditions::OPEN, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'no'],
            ['delivers_on_weekends' => [['value' => 'no', 'url' => $list]]])));
        // Its own page (a gap fill read it) says no: unmet, whatever a guide said.
        $this->assertSame(RequestConditions::UNMET, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'no'],
            ['delivers_on_weekends' => [['value' => 'yes', 'url' => $list], ['value' => 'no', 'url' => 'https://crumb.example/', 'via' => 'fill']]])));
        // A page of its own website says yes: met, whatever a guide said.
        $this->assertSame(RequestConditions::MET, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'yes', 'website' => 'https://www.crumb.example/'],
            ['delivers_on_weekends' => [['value' => 'no', 'url' => $list], ['value' => 'yes', 'url' => 'https://crumb.example/delivery']]])));
        // A yes its page does not show (unverified) counts for nothing; a phrase near the condition neither.
        $this->assertSame(RequestConditions::OPEN, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'yes'],
            ['delivers_on_weekends' => [['value' => 'yes', 'url' => $list, 'flags' => ['unverified']]]])));
        $this->assertSame(RequestConditions::OPEN, $state(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'Weekend brunch'],
            ['delivers_on_weekends' => [['value' => 'Weekend brunch', 'url' => $list]]])));
        // Its own pages disagree: it waits.
        $this->assertSame(RequestConditions::OPEN, $state(self::row(['bakery' => 'Crumb'],
            ['delivers_on_weekends' => [['value' => 'yes', 'url' => 'https://a.example/', 'via' => 'detail'], ['value' => 'no', 'url' => 'https://b.example/', 'via' => 'fill']]])));
        // No value at all.
        $this->assertSame(RequestConditions::OPEN, $state(self::row(['bakery' => 'Crumb'], [])));
        $unmet = RequestConditions::standing(self::row(['bakery' => 'Crumb', 'delivers_on_weekends' => 'no'],
            ['delivers_on_weekends' => [['value' => 'no', 'url' => 'https://crumb.example/', 'via' => 'fill']]]), $c, self::SCHEMA)['delivers_on_weekends'];
        $this->assertSame(['state' => RequestConditions::UNMET, 'value' => 'no', 'url' => 'https://crumb.example/', 'own' => true], $unmet);
    }

    public function test_the_activity_says_plainly_what_the_conditions_held_back(): void
    {
        $this->assertSame('', RequestConditions::notice(null));
        $this->assertSame('', RequestConditions::notice(['marked' => [], 'unmet' => 0, 'cut' => []]));
        $this->assertSame("12 rows stay in the table, partly confirmed: no page read yet confirms what the request requires of every row; 1 row was cut because its own page says it doesn't meet it.",
            RequestConditions::notice(['marked' => array_map('strval', range(1, 12)), 'unmet' => 1, 'cut' => ['x']]));
        $this->assertSame('1 row stays in the table, partly confirmed: no page read yet confirms what the request requires of every row.',
            RequestConditions::notice(['marked' => ['a'], 'cut' => []]), 'a row marked at an earlier pass end is not said again');
        $this->assertSame('does not meet the request: delivers on weekends (its own page says no)', RequestConditions::unmetReason('delivers on weekends'));
    }
}
