<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\RequestRanges;
use PHPUnit\Framework\TestCase;

/** The range and threshold rules that come from the user's request: filters on rows, never checks that empty a value. */
final class RequestRangesTest extends TestCase
{
    public function test_rules_whose_bounds_the_request_names_are_the_requests(): void
    {
        $schema = [
            ['name' => 'title', 'type' => 'string', 'rules' => ['min' => 5]],
            ['name' => 'year', 'type' => 'number', 'rules' => ['hint' => ['2025', '2026']]],
            ['name' => 'doi', 'type' => 'string', 'rules' => ['regex' => '^10\.[0-9]{4,}/[^\s]+$']],
        ];
        $ranges = RequestRanges::of('Peer-reviewed papers published in 2025 and 2026, with title and DOI', $schema);
        $this->assertSame(['year' => ['in' => ['2025', '2026']]], $ranges, 'a length, or a pattern naming no number of the request, is a check');

        $this->assertSame(['start_date' => ['regex' => '^2027-']], RequestRanges::of('European technology conferences scheduled for 2027',
            [['name' => 'start_date', 'type' => 'date', 'rules' => ['regex' => '^2027-']], ['name' => 'price', 'type' => 'price', 'rules' => ['min' => 0]]]));
        $this->assertSame(['subscribers' => ['min' => 100000]], RequestRanges::of('channels with over 100,000 subscribers',
            [['name' => 'subscribers', 'type' => 'number', 'rules' => ['min' => 100000]]]));
        $this->assertSame([], RequestRanges::of('prices in the US and UK', [['name' => 'currency', 'type' => 'string', 'rules' => ['hint' => ['USD', 'GBP']]]]),
            'a hint the request does not name stays a hint');
    }

    public function test_the_years_the_request_names_are_a_range_on_the_entitys_dates_with_no_drafted_rule(): void
    {
        $schema = [['name' => 'conference_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'start_date', 'type' => 'date', 'role' => 'value'],
            ['name' => 'end_date', 'type' => 'date', 'role' => 'value'], ['name' => 'posted', 'type' => 'date', 'role' => 'meta']];
        $ranges = RequestRanges::of('Collect tech conferences in Europe in 2027 with their name, dates, city', $schema);
        $this->assertSame(['start_date', 'end_date'], array_keys($ranges), 'the entity\'s dates, never a date about the record');
        $types = ['start_date' => 'date', 'end_date' => 'date'];
        $this->assertSame(['field' => 'start_date', 'value' => '29 October 2026'], RequestRanges::outside(['start_date' => '29 October 2026'], $ranges, $types));
        $this->assertSame(['field' => 'start_date', 'value' => '2026-11-16'], RequestRanges::outside(['start_date' => '2026-11-16'], $ranges, $types));
        $this->assertNull(RequestRanges::outside(['start_date' => '1 March 2027', 'end_date' => '2027-03-04'], $ranges, $types));
        $two = RequestRanges::of('Papers published in 2025 and 2026', [['name' => 'published', 'type' => 'date']]);
        $this->assertNull(RequestRanges::outside(['published' => '2025-12-01'], $two, ['published' => 'date']));
        $this->assertNotNull(RequestRanges::outside(['published' => '2024-12-01'], $two, ['published' => 'date']));
        // A bound, not a period: no range is made up.
        $this->assertSame([], RequestRanges::of('Conferences in Europe after 2026', $schema));
        $this->assertSame([], RequestRanges::of('Companies founded before 2010', [['name' => 'founded', 'type' => 'date']]));
        $this->assertSame([], RequestRanges::of('Firms founded in 1999 hiring in 2026', [['name' => 'founded', 'type' => 'date']]), 'years far apart are no one period');
        $this->assertSame([], RequestRanges::of('Tech conferences in Europe', $schema));
    }

    public function test_a_row_is_outside_when_a_known_value_falls_outside_a_requested_range(): void
    {
        $ranges = ['year' => ['in' => ['2025', '2026']], 'subscribers' => ['min' => 100000], 'starts' => ['regex' => '^2027-']];
        $types = ['year' => 'number', 'subscribers' => 'number', 'starts' => 'date'];

        $this->assertSame(['field' => 'year', 'value' => '2021'], RequestRanges::outside(['year' => 2021], $ranges, $types));
        $this->assertSame(['field' => 'subscribers', 'value' => '45.7K'], RequestRanges::outside(['subscribers' => '45.7K'], $ranges, $types));
        $this->assertSame(['field' => 'starts', 'value' => '2026-11-14'], RequestRanges::outside(['starts' => '2026-11-14'], $ranges, $types));
        $this->assertNull(RequestRanges::outside(['year' => '2026', 'subscribers' => '2.1M', 'starts' => '25 May 2027'], $ranges, $types));
        $this->assertNull(RequestRanges::outside(['year' => ''], $ranges, $types), 'an unknown value is no reason to cut');
    }

    public function test_a_value_is_checked_only_against_the_rules_that_are_not_the_requests(): void
    {
        $this->assertSame(['max' => 300], RequestRanges::checks(['min' => 100000, 'max' => 300], ['min' => 100000]));
        $this->assertSame(['regex' => 'x'], RequestRanges::checks(['regex' => 'x'], []));
    }

    public function test_a_pattern_on_the_requests_number_is_that_number_however_the_page_writes_it(): void
    {
        $r = ['screen_size' => ['regex' => '^65\\s?inches?$']];
        $t = ['screen_size' => 'string'];
        foreach (['65"', '65-inch', '65', '55, 65, 77 inches', 'sixty-five'] as $v) {
            $this->assertNull(\App\Lib\Harvester\Validators\RequestRanges::outside(['screen_size' => $v], $r, $t), $v . ' is inside, or unknown');
        }
        $this->assertSame(['field' => 'screen_size', 'value' => '55-inch'], \App\Lib\Harvester\Validators\RequestRanges::outside(['screen_size' => '55-inch'], $r, $t));
    }

    public function test_a_value_a_requested_range_cannot_read_is_unknown(): void
    {
        $r = ['date' => ['after' => '2026-10-15'], 'year' => ['min' => 2025]];
        $this->assertSame(['date', 'year'], \App\Lib\Harvester\Validators\RequestRanges::unknown(['date' => 'October 2026'], $r));
        $this->assertSame([], \App\Lib\Harvester\Validators\RequestRanges::unknown(['date' => '2026-11-02', 'year' => '2026'], $r));
        $years = ['regex' => '\\b(2027)\\b'];
        $this->assertSame([], \App\Lib\Harvester\Validators\RequestRanges::unknown(['start_date' => '2027-03-02'], ['start_date' => $years, 'end_date' => $years]), 'one date of the range is known');
        $this->assertSame(['start_date', 'end_date'], \App\Lib\Harvester\Validators\RequestRanges::unknown([], ['start_date' => $years, 'end_date' => $years]));
    }

    public function test_a_value_that_writes_an_allowed_value_is_that_kind(): void
    {
        $r = ['panel_type' => ['in' => ['OLED']]];
        $this->assertNull(\App\Lib\Harvester\Validators\RequestRanges::outside(['panel_type' => 'QD-OLED'], $r, ['panel_type' => 'string']));
        $this->assertSame('Mini-LED', \App\Lib\Harvester\Validators\RequestRanges::outside(['panel_type' => 'Mini-LED'], $r, ['panel_type' => 'string'])['value'] ?? null);
    }

    public function test_the_date_bounds_of_one_period_are_one_fact_and_a_year_the_name_writes_dates_it(): void
    {
        $r = ['start_date' => ['after' => '2027-01-01'], 'end_date' => ['before' => '2027-12-31']];
        $this->assertSame([], \App\Lib\Harvester\Validators\RequestRanges::unknown(['start_date' => '2027-03-18'], $r), 'its start date is known');
        $this->assertSame([], \App\Lib\Harvester\Validators\RequestRanges::unknown([], $r, 'Quantum Summit 2027'), 'its name writes a year wholly inside');
        $this->assertSame(['start_date', 'end_date'], \App\Lib\Harvester\Validators\RequestRanges::unknown([], $r, 'Quantum Summit'));
        $this->assertSame(['date'], \App\Lib\Harvester\Validators\RequestRanges::unknown([], ['date' => ['after' => '2026-10-15']], 'Fusion in 2026'), 'a year is no date of a 30-day window');
    }

    public function test_the_range_columns_that_hold_a_year(): void
    {
        $schema = [['name' => 'year', 'type' => 'number'], ['name' => 'published', 'type' => 'date'], ['name' => 'subscribers', 'type' => 'number'], ['name' => 'release', 'type' => 'string']];
        $ranges = ['year' => ['in' => ['2025', '2026']], 'published' => ['after' => '2025-01-01'], 'subscribers' => ['min' => 100000], 'release' => ['min' => 2026, 'max' => 2026]];
        $this->assertSame(['year', 'release'], RequestRanges::yearFields($ranges, $schema), 'a date column and a count are no year column');
        $this->assertSame([], RequestRanges::yearFields(['year' => ['min' => 2025, 'max' => 5000]], $schema), 'every bound a year');
        $papers = [['name' => 'title', 'type' => 'string', 'role' => 'identity'], ['name' => 'year', 'type' => 'number', 'rules' => ['hint' => [2025, 2026]]]];
        $this->assertSame(['year'], RequestRanges::yearFields(RequestRanges::of('Collect peer-reviewed papers published in 2025 and 2026, with their publication year', $papers), $papers));
        $this->assertSame(['year'], RequestRanges::yearFields(RequestRanges::of('Collect papers', $papers,
            [['column' => 'year', 'comparison' => 'at_least', 'bound' => '2025'], ['column' => 'year', 'comparison' => 'at_most', 'bound' => '2026']]), $papers), 'constraints stated in words');
    }

    /**
     * A cut for a range says why in plain words (Simo, 2026-12-08): the column, the bound as the request put it, and the value
     * as read. A year is said as a year; a date read relative to its reading ("45 days ago"), with the day it was read when that
     * was days before the run.
     */
    public function test_a_cut_for_a_range_says_why_in_plain_words(): void
    {
        \App\Lib\Harvester\Validators\RunDate::fix('2026-12-08');
        try {
            $last30 = [['column' => 'posted_date', 'comparison' => 'at_least', 'bound' => 'run_date-30d']];
            $rules = ['after' => '2026-11-08'];
            $this->assertSame('Posted more than 30 days ago (40 days ago)', RequestRanges::reason('posted_date', $rules, '2026-10-29', $last30));
            $this->assertSame('Posted more than 30 days ago (45 days ago)', RequestRanges::reason('posted_date', $rules, '45 days ago', $last30, strtotime('2026-12-08 09:00:00 UTC')));
            $this->assertSame('Posted more than 30 days ago (40 days ago, read Nov 20)', RequestRanges::reason('posted_date', $rules, '40 days ago', $last30, strtotime('2026-11-20 09:00:00 UTC')),
                'read days before the run: said when');
            $this->assertSame('Year before 2025 (2024)', RequestRanges::reason('year', ['min' => 2025], '2024'));
            $this->assertSame('Release year after 2026 (2027)', RequestRanges::reason('release_year', ['max' => 2026], '2027'));
            $this->assertSame('Subscribers under 100,000 (85,000)', RequestRanges::reason('subscribers', ['min' => 100000], '85,000'));
            $this->assertSame('Year not 2025 or 2026 (2021)', RequestRanges::reason('year', ['in' => ['2025', '2026']], '2021'));
        } finally {
            \App\Lib\Harvester\Validators\RunDate::fix(null);
        }
    }
}
