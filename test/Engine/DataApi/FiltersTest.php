<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{DataApis, Filters, IsoCodes};
use PHPUnit\Framework\TestCase;

/**
 * The typed filters a planner fills (Engine\DataApi\Filters), checked against the description: codes to their prefix, countries to
 * the API's coverage, days to YYYY-MM-DD, choices to their names, text to plain words; an unknown filter or a value that is none
 * left out with a reason; written as the API's query clauses in the description's order.
 */
final class FiltersTest extends TestCase
{
    private static function ted(): \App\Lib\Engine\DataApi\ApiDescription
    {
        return DataApis::installed()->get('ted');
    }

    public function test_codes_are_cut_to_their_prefix_a_check_digit_dropped_and_one_a_shorter_holds_left_out(): void
    {
        [$f, $notes] = Filters::check(self::ted(), ['classification' => ['72000000-5', '72200000', '48000000', '7', 'CPV 33', '33140000*']]);
        $this->assertSame(['72', '48', '33'], $f['classification'], '722 is in 72; 3314 in 33; a check digit and a star off');
        $this->assertSame(['TED: classification: left out "7" (no code)'], $notes);
        [$g] = Filters::check(self::ted(), ['classification' => '70000000, 90910000']);
        $this->assertSame(['70', '9091'], $g['classification'], 'a division keeps its two digits; a list may be one text');
    }

    public function test_countries_are_names_codes_or_a_group_within_the_coverage(): void
    {
        [$f, $notes] = Filters::check(self::ted(), ['buyer_country' => ['Irlande', 'SE', 'DEU', 'United States', 'Atlantis']]);
        $this->assertSame(['DE', 'IE', 'SE'], $f['buyer_country']);
        $this->assertSame(['TED: buyer_country: left out "Atlantis" (no country)', 'TED: buyer_country: left out US (outside its coverage)'], $notes);
        [$eu] = Filters::check(self::ted(), ['buyer country' => 'European Union']);
        $this->assertCount(27, $eu['buyer_country'], 'a group is its countries; a name with a space is the filter');
        $this->assertSame(['IRL', 'IE'], [IsoCodes::alpha3('IE'), IsoCodes::alpha2('IRL')]);
        [$none, $why] = Filters::check(self::ted(), ['buyer_country' => ['Canada']]);
        $this->assertArrayNotHasKey('buyer_country', $none);
        $this->assertSame(['TED: buyer_country: left out CA (outside its coverage)'], $why);
    }

    public function test_days_are_normalised_and_a_range_backwards_or_no_day_is_left_out(): void
    {
        [$f, $notes] = Filters::check(self::ted(), ['deadline' => ['from' => '1 February 2027', 'to' => '20270331'], 'published' => ['after' => '2026-11-1']]);
        $this->assertSame(['from' => '2027-02-01', 'to' => '2027-03-31'], $f['deadline']);
        $this->assertSame(['from' => '2026-11-01'], $f['published']);
        $this->assertSame([], $notes);
        [$g, $why] = Filters::check(self::ted(), ['deadline' => ['from' => '2027-03-01', 'to' => '2027-02-01'], 'published' => ['from' => 'next spring']]);
        $this->assertSame([], $g);
        $this->assertSame(['TED: deadline: left out: its start (2027-03-01) is after its end (2027-02-01)', 'TED: published: left out its from "next spring" (no day)'], $why);
        [$one, $read] = Filters::check(self::ted(), ['deadline' => '2027-02-01']);
        $this->assertSame(['from' => '2027-02-01'], $one['deadline']);
        $this->assertSame(['TED: deadline: one day given, read as its start'], $read);
        $this->assertSame([null, '2027-02-28'], [Filters::date('2027-02-30'), Filters::date('February 28, 2027')]);
    }

    public function test_choices_are_their_names_or_their_api_values_and_text_is_plain_words(): void
    {
        [$f, $notes] = Filters::check(self::ted(), ['notice_type' => ['award', 'Call for tenders', 'cn-desg', 'everything'], 'text' => 'cloud "hosting" (managed) OR x*']);
        $this->assertSame(['call_for_tenders', 'design_contest', 'award'], $f['notice_type'], 'in the description\'s order');
        $this->assertSame('cloud hosting managed OR x', $f['text']);
        $this->assertStringContainsString('left out "everything" (none of call_for_tenders, ', $notes[0]);
    }

    public function test_an_unknown_filter_is_left_out_with_a_reason_and_enough_needs_one_of_the_api_s(): void
    {
        [$f, $notes] = Filters::check(self::ted(), ['colour' => 'red', 'deadline' => ['from' => '2027-02-01']]);
        $this->assertSame(['deadline' => ['from' => '2027-02-01']], $f);
        $this->assertSame(['TED: left out the filter colour (it has no such filter; its filters: classification, buyer_country, deadline, published, notice_type, text)'], $notes);
        $this->assertFalse(Filters::enough(self::ted(), $f), 'a deadline alone asks for the whole of TED');
        $this->assertTrue(Filters::enough(self::ted(), $f + ['text' => 'cloud']));
    }

    public function test_clauses_follow_the_description_s_order_and_the_label_and_hash_are_stable(): void
    {
        [$f] = Filters::check(self::ted(), ['text' => 'cloud', 'notice_type' => 'call_for_tenders', 'classification' => ['72', '48'], 'buyer_country' => 'IE',
            'deadline' => ['to' => '2027-01-31']]);
        $this->assertSame(['(classification-cpv = 72* OR classification-cpv = 48*)', 'buyer-country IN (IRL)', 'deadline-receipt-tender-date-lot <= 20270131',
            'notice-type IN (cn-standard cn-social)', 'FT ~ (cloud)'], Filters::clauses(self::ted(), $f));
        $this->assertSame('TED: classification 72, 48; buyer country IE; deadline to 2027-01-31; notice type call_for_tenders; text "cloud"', Filters::label(self::ted(), $f));
        $this->assertSame(Filters::hash($f), Filters::hash(array_reverse($f, true)), 'whatever the order');
        // Checked filters checked again are the same (a plan's action and its pass's cursor share their key), over the whole coverage.
        [$all] = Filters::check(self::ted(), array_replace($f, ['buyer_country' => self::ted()->coverage()]));
        $this->assertSame($all, Filters::check(self::ted(), $all)[0]);
        $this->assertSame(self::ted()->coverage(), array_values(array_intersect(self::ted()->coverage(), $all['buyer_country'])), 'every code of its coverage is a country');
        $this->assertSame($f, Filters::check(self::ted(), $f)[0]);
    }
}
