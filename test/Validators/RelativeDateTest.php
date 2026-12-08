<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Validators\RelativeDate;
use PHPUnit\Framework\TestCase;

/**
 * A date a page writes relative to when it was read ("4 days ago") is the days it can mean, counted back from the time
 * its value was read: a count of days is that day, a count of weeks, months or years its unit's range, "30+ days ago"
 * every day 30 days back or more. A bound decides it only when every one of those days is on one side of it.
 */
final class RelativeDateTest extends TestCase
{
    /** When the production values were read (dataset 2b9356ab646e90fe). */
    private const READ = '2026-12-06T13:54:14Z';

    private static function at(string $iso = self::READ): int
    {
        return (int) strtotime($iso);
    }

    public function test_each_form_is_the_days_it_means_from_its_reading(): void
    {
        $days = [
            '4 days ago' => ['2026-12-02', '2026-12-02'],
            'Posted 5 days ago' => ['2026-12-01', '2026-12-01'],
            'Active 3 days ago' => ['2026-12-03', '2026-12-03'],
            '4d ago' => ['2026-12-02', '2026-12-02'],
            '10 minutes ago' => ['2026-12-06', '2026-12-06'],
            '15 hours ago' => ['2026-12-05', '2026-12-05'],
            'an hour ago' => ['2026-12-06', '2026-12-06'],
            'a day ago' => ['2026-12-05', '2026-12-05'],
            'today' => ['2026-12-06', '2026-12-06'],
            'Just posted' => ['2026-12-06', '2026-12-06'],
            'just now' => ['2026-12-06', '2026-12-06'],
            'Posted yesterday' => ['2026-12-05', '2026-12-05'],
            // A listing posted again is posted on that day (ziprecruiter.com writes "Re-posted 22 days ago").
            'Re-posted 22 days ago' => ['2026-11-14', '2026-11-14'],
            'Reposted 7 days ago' => ['2026-11-29', '2026-11-29'],
            // French and Spanish, as the search's languages write them.
            'il y a 4 jours' => ['2026-12-02', '2026-12-02'],
            'Publié il y a une heure' => ['2026-12-06', '2026-12-06'],
            "aujourd'hui" => ['2026-12-06', '2026-12-06'],
            'hier' => ['2026-12-05', '2026-12-05'],
            'hace 4 días' => ['2026-12-02', '2026-12-02'],
            'Publicado hace un día' => ['2026-12-05', '2026-12-05'],
            'hoy' => ['2026-12-06', '2026-12-06'],
            'ayer' => ['2026-12-05', '2026-12-05'],
        ];
        foreach ($days as $value => $want) {
            $this->assertSame($want, RelativeDate::days($value, self::at()), $value);
        }
    }

    public function test_weeks_months_and_years_are_their_units_range(): void
    {
        // "2 months ago" is 45 to 75 days before its reading; "3 weeks ago" 17.5 to 24.5; "1 year ago" half a year either side.
        $this->assertSame(['2026-09-22', '2026-10-22'], RelativeDate::days('2 months ago', self::at()));
        $this->assertSame([45 * 86400, 75 * 86400], RelativeDate::age('2 months ago'));
        $this->assertSame(['2026-11-12', '2026-11-19'], RelativeDate::days('3 weeks ago', self::at()));
        $this->assertSame(['2025-06-07', '2026-06-07'], RelativeDate::days('1 year ago', self::at()));
        $this->assertSame(['2026-08-23', '2026-09-22'], RelativeDate::days('hace 3 meses', self::at()));
        $this->assertSame(['2026-11-19', '2026-11-26'], RelativeDate::days('il y a 2 semaines', self::at()));
        // Inside or outside only when the whole range is on one side of the bound.
        $this->assertNull(RelativeDate::within('1 month ago', self::at(), ['after' => '2026-11-07']), '22 Oct to 21 Nov: the bound cuts through it');
        $this->assertFalse(RelativeDate::within('2 months ago', self::at(), ['after' => '2026-11-07']));
        $this->assertTrue(RelativeDate::within('a week ago', self::at(), ['after' => '2026-11-07']));
        $this->assertTrue(RelativeDate::within('2 months ago', self::at(), ['before' => '2026-10-31']));
        $this->assertNull(RelativeDate::within('2 months ago', self::at(), ['before' => '2026-10-01']));
    }

    public function test_thirty_plus_days_ago_is_at_least_thirty_days_old(): void
    {
        foreach (['30+ days ago', 'more than 30 days ago', 'il y a plus de 30 jours', 'hace más de 30 días'] as $v) {
            $this->assertSame([30 * 86400, null], RelativeDate::age($v), $v);
            $this->assertSame([null, '2026-11-06'], RelativeDate::days($v, self::at()), $v);
            $this->assertFalse(RelativeDate::within($v, self::at(), ['after' => '2026-11-07']), $v . ': outside the last 30 days of a run on 7 December');
        }
        // Read on the run date itself, the bound's first day is still among the days it can mean: unknown.
        $this->assertNull(RelativeDate::within('30+ days ago', self::at('2026-12-07T13:00:00Z'), ['after' => '2026-11-07']));
        // An upper bound it is wholly before decides it: inside.
        $this->assertTrue(RelativeDate::within('30+ days ago', self::at(), ['before' => '2026-11-30']));
    }

    public function test_a_period_of_years_decides_it_only_when_every_day_is_on_one_side(): void
    {
        $this->assertTrue(RelativeDate::inYears('4 days ago', self::at(), [2026]));
        $this->assertFalse(RelativeDate::inYears('2 months ago', self::at(), [2025]));
        $this->assertNull(RelativeDate::inYears('1 year ago', self::at(), [2026]), 'June 2025 to June 2026');
        $this->assertTrue(RelativeDate::inYears('1 year ago', self::at(), [2025, 2026]));
        $this->assertFalse(RelativeDate::inYears('30+ days ago', self::at(), [2027]), 'no day of it in 2027');
        $this->assertNull(RelativeDate::inYears('30+ days ago', self::at(), [2026]), 'no earliest day');
        $this->assertNull(RelativeDate::inYears('4 days ago', null, [2026]));
    }

    public function test_a_bound_compares_the_days_from_when_the_value_was_read_not_the_run_date(): void
    {
        $last30 = ['after' => '2026-11-07'];   // run_date-30d on 7 December
        $this->assertTrue(RelativeDate::within('4 days ago', self::at(), $last30), 'read 6 December: 2 December');
        $this->assertFalse(RelativeDate::within('45 days ago', self::at(), $last30));
        // Read on 1 November, days before the run date: "4 days ago" was 28 October, outside.
        $this->assertFalse(RelativeDate::within('4 days ago', self::at('2026-11-01T09:00:00Z'), $last30));
        $this->assertSame(['2026-10-28', '2026-10-28'], RelativeDate::days('4 days ago', self::at('2026-11-01T09:00:00Z')));
    }

    public function test_what_it_cannot_read_is_unknown(): void
    {
        foreach (['4 days', 'in 3 days', '2026-12-02', 'Dec 2, 2026', 'December 2026', 'a few days ago', 'Posted 4 days ago · Full-time', ''] as $v) {
            $this->assertNull(RelativeDate::age($v), $v);
            $this->assertNull(RelativeDate::within($v, self::at(), ['after' => '2026-11-07']), $v);
        }
        $this->assertNull(RelativeDate::days('4 days ago', null), 'no read time');
        $this->assertNull(RelativeDate::within('4 days ago', null, ['after' => '2026-11-07']));
    }

    public function test_a_pass_reads_a_relative_date_as_its_pass_end_does(): void
    {
        // A row in hand was read now; a stored one when its source says (RowNormalizer: the row target, engine v2's checks).
        \App\Lib\Clock::runFrom(self::at());
        \App\Lib\Harvester\Validators\RunDate::fix('2026-12-07');
        try {
            $n = new \App\Lib\Harvester\RowNormalizer(\App\Lib\Harvester\JobConfig::fromArray(['objective' => 'Remote part time gigs for senior php developer',
                'schema' => [['name' => 'job_title', 'type' => 'string', 'required' => true, 'role' => 'identity'], ['name' => 'posted_date', 'type' => 'date']],
                'sources' => ['constraints' => [['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']]]]),
                new \App\Lib\Harvester\Validators\ValidatorRegistry());
            $inHand = static fn(string $posted): \App\Lib\Harvester\Row => new \App\Lib\Harvester\Row(['job_title' => 'Senior PHP Developer', 'posted_date' => $posted], ['url' => 'https://jobs.example/1']);
            $this->assertTrue($n->countsTowardLimit($inHand('4 days ago')));
            $this->assertFalse($n->failsChecks($inHand('4 days ago')));
            $this->assertFalse($n->countsTowardLimit($inHand('45 days ago')), 'the pass end cuts it: no count');
            $this->assertTrue($n->failsChecks($inHand('45 days ago')));

            $stored = static fn(string $posted, string $at): DatasetRow => new DatasetRow('r', 'd', 1, ['job_title' => 'Senior PHP Developer', 'posted_date' => $posted],
                [], [], 50, 'pending', null, 'raw:r', ['posted_date' => [['value' => $posted, 'at' => $at]]]);
            $this->assertTrue($n->storedCounts($stored('4 days ago', self::READ)));
            $this->assertFalse($n->storedCounts($stored('4 days ago', '2026-10-20T08:00:00Z')), 'read in October: outside');
            $this->assertTrue($n->failsRequest($stored('45 days ago', self::READ)));
        } finally {
            \App\Lib\Clock::runFrom(null);
            \App\Lib\Harvester\Validators\RunDate::fix(null);
        }
    }

    public function test_the_read_time_is_the_source_that_gave_the_value_else_the_latest_else_the_rows_update(): void
    {
        $sources = [
            ['value' => '9 days ago', 'host' => 'a.example', 'url' => 'https://a.example/1', 'at' => '2026-12-01T08:00:00Z'],
            ['value' => '4 days ago', 'host' => 'b.example', 'url' => 'https://b.example/1', 'at' => self::READ],
            ['value' => '6 days ago', 'host' => 'c.example', 'url' => 'https://c.example/1', 'at' => '2026-12-07T10:00:00Z'],
        ];
        $this->assertSame(self::at(), RelativeDate::readAt($sources, '4 days ago'), 'the source whose value it is');
        $this->assertSame(self::at(), RelativeDate::readAt($sources, ' 4 Days ago '), 'written the same way');
        $this->assertSame(self::at('2026-12-07T10:00:00Z'), RelativeDate::readAt($sources, 'Posted 4 days ago'), 'no source gave it: the latest');
        $this->assertSame(self::at('2026-12-07T10:00:00Z'), RelativeDate::readAt([...$sources, ['value' => '4 days ago', 'at' => '2026-12-07T10:00:00Z']], '4 days ago'),
            'several gave it: the latest of them');
        $this->assertNull(RelativeDate::readAt([['value' => '4 days ago']], '4 days ago'), 'no time');

        $row = static fn(array $fs, ?string $updated): DatasetRow => new DatasetRow('r', 'd', 1, ['title' => 'PHP developer', 'posted_date' => '4 days ago'],
            [], [], 50, 'pending', null, 'raw:r', $fs, [], $updated);
        $this->assertSame(['title' => self::at('2026-12-01T08:00:00Z'), 'posted_date' => self::at()],
            RelativeDate::readTimes($row(['title' => [['value' => 'PHP developer', 'at' => '2026-12-01T08:00:00Z']], 'posted_date' => $sources], null)));
        $this->assertSame(['title' => self::at('2026-12-05T00:00:00Z'), 'posted_date' => self::at('2026-12-05T00:00:00Z')],
            RelativeDate::readTimes($row([], '2026-12-05T00:00:00Z')), 'no source time: the row updated');
        $this->assertSame([], RelativeDate::readTimes($row([], null)), 'none at all');
    }
}
