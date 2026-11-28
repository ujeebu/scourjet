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

    public function test_the_run_date_is_today_unless_fixed(): void
    {
        $this->assertSame(gmdate('Y-m-d'), RunDate::today());
        RunDate::fix('2026-01-02');
        $this->assertSame('2026-01-02', RunDate::today());
        RunDate::fix('not a date');
        $this->assertSame(gmdate('Y-m-d'), RunDate::today());
    }
}
