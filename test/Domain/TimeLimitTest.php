<?php
namespace Test\Domain;

use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, SearchState, TimeLimit};
use PHPUnit\Framework\TestCase;

/**
 * A run's time limit (operator 2026-11-24: "constrain search to a set time. default: 20 min (max 24hrs)"; 2026-11-28: "a free
 * form field accepting a time between 1min and 72h"): one value a search keeps on its budget, the default when it sets none,
 * at least a minute and at most 72 hours; each pass's deadline is the time its run has left.
 */
final class TimeLimitTest extends TestCase
{
    public function test_the_default_is_twenty_minutes_and_the_bounds_a_minute_and_72_hours(): void
    {
        $this->assertSame(1200, TimeLimit::DEFAULT_SECONDS);
        $this->assertSame(60, TimeLimit::MIN_SECONDS);
        $this->assertSame(259200, TimeLimit::MAX_SECONDS);
        $this->assertSame(1200, SearchState::defaultLimits()['max_seconds'], 'a new search session runs 20 minutes');
        $this->assertSame(60, TimeLimit::clamp(5));
        $this->assertSame(200000, TimeLimit::clamp(200000));
        $this->assertSame(259200, TimeLimit::clamp(300000));
        $this->assertSame(5400, TimeLimit::clamp(5400));
    }

    public function test_a_budget_that_sets_nothing_gets_the_default_and_one_set_keeps_its_value_within_72_hours(): void
    {
        $this->assertSame(1200, TimeLimit::ofBudget([]));
        $this->assertSame(1200, TimeLimit::ofBudget(['max_seconds' => 0]));
        $this->assertSame(1200, TimeLimit::ofBudget(['max_seconds' => 'soon']));
        $this->assertFalse(TimeLimit::isSet([]));
        // Every search was saved with the old default, 30 minutes, whether anyone chose it or not: that sets nothing.
        $this->assertSame(1200, TimeLimit::ofBudget(['max_seconds' => 1800]));
        $this->assertFalse(TimeLimit::isSet(['max_seconds' => 1800]));
        // Any other value was set by a person or an admin (Setup, a script): kept, at most 72 hours.
        $this->assertSame(2700, TimeLimit::ofBudget(['max_seconds' => 2700]));
        $this->assertTrue(TimeLimit::isSet(['max_seconds' => 2700]));
        $this->assertSame(172800, TimeLimit::ofBudget(['max_seconds' => 172800]));
        $this->assertSame(259200, TimeLimit::ofBudget(['max_seconds' => 400000]));
        $this->assertSame(60, TimeLimit::ofBudget(['max_seconds' => 30]));
        // Set from now on, it is marked: 30 minutes chosen stays 30 minutes.
        $b = TimeLimit::onBudget(['max_rows' => 50], 1800);
        $this->assertSame(['max_rows' => 50, 'max_seconds' => 1800, TimeLimit::SET_KEY => true], $b);
        $this->assertSame(1800, TimeLimit::ofBudget($b));
        $this->assertTrue(TimeLimit::isSet($b));
        $this->assertSame(259200, TimeLimit::ofBudget(TimeLimit::onBudget([], 300000)), 'clamped when set');
    }

    public function test_a_pass_gets_the_time_its_run_has_left_and_never_more_than_the_limit(): void
    {
        $ds = static fn(array $search, array $budget = []): Dataset => new Dataset('d1', 'w', 'n', 'prompt', 'o', [], [], [], $budget, [], [], DatasetStatus::Draft, [], search: $search);
        $state = static fn(int $limit, int $active): array => SearchState::fresh(['max_seconds' => $limit])->with(['status' => 'running', 'activeSeconds' => $active])->toArray();
        $this->assertSame(1200, TimeLimit::passSeconds($ds($state(1200, 0)), false), 'the first pass: the whole limit');
        $this->assertSame(500, TimeLimit::passSeconds($ds($state(1200, 700)), false), 'a later pass: what is left');
        $this->assertSame(1, TimeLimit::passSeconds($ds($state(1200, 1300)), false), 'none left: the pass ends at once, its decision ends the run');
        $this->assertSame(1200, TimeLimit::passSeconds($ds($state(1200, 1300)), true), 'a fill of a finished search: its own limit');
        $this->assertSame(259200, TimeLimit::passSeconds($ds($state(300000, 0)), false), 'never more than 72 hours');
        // A pass of no search session (a run started outside one): the budget's limit.
        $this->assertSame(2700, TimeLimit::passSeconds($ds([], ['max_seconds' => 2700]), false));
        $this->assertSame(1200, TimeLimit::passSeconds($ds([], ['max_seconds' => 1800]), false));
        $this->assertSame(700, TimeLimit::left(SearchState::fromArray($state(1200, 500))));
        $this->assertSame(0, TimeLimit::left(SearchState::fromArray($state(1200, 1500))));
    }

    public function test_it_is_said_in_a_compact_human_form(): void
    {
        $this->assertSame('20 min', TimeLimit::said(1200));
        $this->assertSame('1 min', TimeLimit::said(60));
        $this->assertSame('1 min', TimeLimit::said(45));
        $this->assertSame('1 h', TimeLimit::said(3600));
        $this->assertSame('1 h 30 min', TimeLimit::said(5400));
        $this->assertSame('4 h', TimeLimit::said(14400));
        $this->assertSame('24 h', TimeLimit::said(86400));
        $this->assertSame('21 min', TimeLimit::said(1230), 'whole minutes, rounded up');
    }

    public function test_a_number_and_its_unit_from_a_form(): void
    {
        $this->assertSame(1200, TimeLimit::fromForm('20', 'min'));
        $this->assertSame(7200, TimeLimit::fromForm(' 2 ', 'h'));
        $this->assertSame(90000, TimeLimit::fromForm('25', 'h'), 'out of range is the caller\'s to refuse or clamp');
        $this->assertNull(TimeLimit::fromForm('0', 'min'));
        $this->assertNull(TimeLimit::fromForm('1.5', 'h'));
        $this->assertNull(TimeLimit::fromForm('ten', 'min'));
        $this->assertNull(TimeLimit::fromForm('10', 'days'));
        $this->assertNull(TimeLimit::fromForm(['10'], 'min'));
        // What a form shows for a limit: whole hours in hours, else minutes.
        $this->assertSame([20, 'min'], TimeLimit::formValue(1200));
        $this->assertSame([90, 'min'], TimeLimit::formValue(5400));
        $this->assertSame([4, 'h'], TimeLimit::formValue(14400));
        $this->assertSame([24, 'h'], TimeLimit::formValue(86400));
        $this->assertSame([600, 1200, 3600, 14400, 86400], TimeLimit::PRESETS);
    }

    /**
     * What a person types in "Stop after", as seconds: a number alone is minutes; a number with its unit (m, min, minutes, h, hr,
     * hours, d, days), a decimal ("1.5 h", "1,5 h"), hours and minutes ("1h30", "1 h 30 min", "1:30"). Null for anything else;
     * the bounds are the caller's (a minute to 72 hours).
     */
    public function test_a_time_typed_in_free_form_is_read_as_seconds(): void
    {
        $cases = ['45' => 2700, '45 min' => 2700, '45m' => 2700, '45 minutes' => 2700, ' 20 MIN ' => 1200, '1 mn' => 60,
            '2h' => 7200, '2 h' => 7200, '2 hours' => 7200, '1 hour' => 3600, '2hrs' => 7200, '72h' => 259200, '3 days' => 259200, '1d' => 86400,
            '1.5 h' => 5400, '1,5 h' => 5400, '1h30' => 5400, '1h 30' => 5400, '1 h 30 min' => 5400, '1h30m' => 5400, '1:30' => 5400, '0:45' => 2700];
        foreach ($cases as $typed => $seconds) { $this->assertSame($seconds, TimeLimit::parse($typed), $typed); }
        foreach (['', 'soon', 'h', '20 parsecs', '1h30h', '-5 min', '2 h ago', '1:75', null, ['20 min'], '99999999 h'] as $bad) {
            $this->assertNull(TimeLimit::parse($bad), json_encode($bad));
        }
        $this->assertSame(TimeLimit::parse(TimeLimit::said(5400)), 5400, 'what the form shows reads back as itself');
        $this->assertSame(TimeLimit::parse(TimeLimit::said(259200)), 259200);
    }
}
