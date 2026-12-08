<?php
namespace Test\Validators;

use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Validators\RequestRanges;
use App\Lib\Harvester\Validators\RunDate;
use PHPUnit\Framework\TestCase;

/** Constraints the request states in words, as the drafter gives them, resolved against the run date. */
final class WordConstraintsTest extends TestCase
{
    protected function tearDown(): void
    {
        RunDate::fix(null);
    }

    public function test_relative_windows_statuses_and_periods_become_ranges(): void
    {
        RunDate::fix('2026-11-14');
        $schema = [['name' => 'headline', 'type' => 'string'], ['name' => 'published_date', 'type' => 'date'], ['name' => 'closing_date', 'type' => 'date'],
            ['name' => 'release_year', 'type' => 'number'], ['name' => 'status', 'type' => 'string']];
        $this->assertSame([
            'published_date' => ['after' => '2026-10-15'],
            'closing_date' => ['after' => '2026-11-14'],
            'release_year' => ['min' => 2026, 'max' => 2026],
        ], RequestRanges::constraints([
            ['column' => 'published_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d'],
            ['column' => 'closing_date', 'comparison' => 'at_least', 'bound' => 'run_date'],
            ['column' => 'release_year', 'comparison' => 'at_least', 'bound' => '2026'],
            ['column' => 'release_year', 'comparison' => 'at_most', 'bound' => '2026'],
            ['column' => 'status', 'comparison' => 'at_least', 'bound' => 'open'],
            ['column' => 'not_a_column', 'comparison' => 'at_least', 'bound' => 'run_date'],
        ], $schema));
    }

    public function test_a_value_with_no_whole_date_is_unknown_never_outside(): void
    {
        $ranges = ['closing_date' => ['after' => '2026-11-14']];
        $types = ['closing_date' => 'date'];
        $this->assertNull(RequestRanges::outside(['closing_date' => '2026'], $ranges, $types));
        $this->assertNull(RequestRanges::outside(['closing_date' => '15 December 2026'], $ranges, $types));
        $this->assertNotNull(RequestRanges::outside(['closing_date' => '30 September 2025'], $ranges, $types));
    }

    public function test_a_date_written_relative_to_its_reading_is_read_from_then(): void
    {
        // Dataset 2b9356ab646e90fe: "posted within the last 30 days" on a run of 7 December, Google Jobs values read on 6 December.
        RunDate::fix('2026-12-07');
        $schema = [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'posted_date', 'type' => 'date']];
        $ranges = RequestRanges::constraints([['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']], $schema);
        $this->assertSame(['posted_date' => ['after' => '2026-11-07']], $ranges);
        $types = ['posted_date' => 'date'];
        $read = ['posted_date' => (int) strtotime('2026-12-06T13:54:14Z')];

        foreach (['4 days ago', 'Posted 5 days ago', 'today', '3 weeks ago', 'il y a 4 jours', 'hace 5 días'] as $v) {
            $this->assertNull(RequestRanges::outside(['posted_date' => $v], $ranges, $types, $read), $v . ' is inside');
            $this->assertSame([], RequestRanges::unknown(['posted_date' => $v], $ranges, '', $read), $v . ' is known');
        }
        foreach (['45 days ago', '30+ days ago', '2 months ago'] as $v) {
            $this->assertSame(['field' => 'posted_date', 'value' => $v], RequestRanges::outside(['posted_date' => $v], $ranges, $types, $read), $v . ' is outside');
            $this->assertSame([], RequestRanges::unknown(['posted_date' => $v], $ranges, '', $read), $v . ' is known');
        }
        // A month the bound cuts through, a value it cannot read, no read time: unknown, never outside.
        foreach ([['1 month ago', $read], ['a few days ago', $read], ['4 days ago', []]] as [$v, $at]) {
            $this->assertNull(RequestRanges::outside(['posted_date' => $v], $ranges, $types, $at), $v);
            $this->assertSame(['posted_date'], RequestRanges::unknown(['posted_date' => $v], $ranges, '', $at), $v);
        }
        // Read days before the run date, "4 days ago" can be outside the window the run date opens.
        $early = ['posted_date' => (int) strtotime('2026-11-01T09:00:00Z')];
        $this->assertNotNull(RequestRanges::outside(['posted_date' => '4 days ago'], $ranges, $types, $early));
    }

    public function test_a_relative_date_is_read_from_then_against_the_years_a_request_names(): void
    {
        // "posted in 2026": the request's year is a period on the date column (a pattern naming 2026), not a date bound.
        $schema = [['name' => 'job_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'posted_date', 'type' => 'date']];
        $ranges = RequestRanges::of('PHP developer jobs posted in 2026', $schema);
        $this->assertSame(['posted_date' => ['regex' => '\\b(2026)\\b']], $ranges);
        $types = ['posted_date' => 'date'];
        $at = static fn(string $iso): array => ['posted_date' => (int) strtotime($iso)];

        $this->assertNull(RequestRanges::outside(['posted_date' => '4 days ago'], $ranges, $types, $at('2026-12-06T13:54:14Z')), 'read in December 2026: 2026');
        $this->assertSame([], RequestRanges::unknown(['posted_date' => '4 days ago'], $ranges, '', $at('2026-12-06T13:54:14Z')));
        $this->assertSame(['field' => 'posted_date', 'value' => '3 weeks ago'], RequestRanges::outside(['posted_date' => '3 weeks ago'], $ranges, $types, $at('2026-01-10T09:00:00Z')),
            'read on 10 January 2026: 17 to 24 December 2025');
        // A month that reaches back into 2025, no read time: unknown, never outside.
        foreach ([['1 month ago', $at('2026-01-20T09:00:00Z')], ['4 days ago', []]] as [$v, $read]) {
            $this->assertNull(RequestRanges::outside(['posted_date' => $v], $ranges, $types, $read), $v);
            $this->assertSame(['posted_date'], RequestRanges::unknown(['posted_date' => $v], $ranges, '', $read), $v);
        }
        // A whole date, and a pattern on a number, read as before.
        $this->assertNotNull(RequestRanges::outside(['posted_date' => '2025-12-20'], $ranges, $types, $at('2026-01-10T09:00:00Z')));
        $inches = ['screen_size' => ['regex' => '^65\\s?inches?$']];
        $this->assertNotNull(RequestRanges::outside(['screen_size' => '55-inch'], $inches, ['screen_size' => 'string'], ['screen_size' => (int) strtotime('2026-12-06T13:54:14Z')]));
    }

    public function test_the_run_date_is_today_unless_fixed(): void
    {
        $this->assertSame(gmdate('Y-m-d'), RunDate::today());
        RunDate::fix('2026-01-02');
        $this->assertSame('2026-01-02', RunDate::today());
        RunDate::fix('not a date');
        $this->assertSame(gmdate('Y-m-d'), RunDate::today());
    }
}
