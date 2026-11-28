<?php
namespace Test\Language;

use App\Lib\Harvester\Language\{LocaleDates, ValueLocale};
use App\Lib\Harvester\Validators\{RequestRanges, RuleValidator};
use PHPUnit\Framework\TestCase;

/**
 * A numeric day whose order the value itself tells: its day past 12, or written with dots (day first: no language writes a
 * short date month first with dots, ICU's patterns). The tenders of the operator's search 52a7da2e03f4deb1 (EU countries,
 * read in English only) give deadlines as "15/02/2027" (French, Italian, Spanish, Portuguese pages) and "05.02.2027" (German,
 * Polish, Czech, Romanian pages): a search in English read neither, so a row with one waited as unconfirmed for its own page.
 * Read with multi_country_reading on; off, as before.
 */
final class ToldDayTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /** multi_country_reading is on as committed: each test starts with it off ("off: ... as before") and turns it on. */
    protected function setUp(): void { $this->clearSwitches(); $this->parked([], ['multi_country_reading']); }

    protected function tearDown(): void
    {
        ValueLocale::set([]);
        $this->restoreSwitches();
    }

    private function on(): void { $this->parked(['multi_country_reading']); }

    public function test_the_day_a_value_tells_by_its_numbers_or_its_dots(): void
    {
        $this->assertSame('2027-02-15', LocaleDates::toldDay('15/02/2027'));
        $this->assertSame('2027-02-15', LocaleDates::toldDay('15/02/2027 17:00'));
        $this->assertSame('2027-02-15', LocaleDates::toldDay('02/15/2027'), 'its day past 12, second');
        $this->assertSame('2027-02-05', LocaleDates::toldDay('05.02.2027'));
        $this->assertSame('2027-02-05', LocaleDates::toldDay('Frist: 05.02.2027, 10:00 Uhr'));
        $this->assertSame('2027-03-03', LocaleDates::toldDay('03-03-2027'));
        $this->assertNull(LocaleDates::toldDay('05/02/2027'), 'only a country tells');
        $this->assertNull(LocaleDates::toldDay('05-02-2027'));
        $this->assertNull(LocaleDates::toldDay('31.02.2027'), 'no such day');
        $this->assertNull(LocaleDates::toldDay('15/02/2027 to 20/02/2027'), 'two days');
        $this->assertNull(LocaleDates::toldDay('15 February 2027'), 'numeric days only');
    }

    public function test_a_search_in_english_reads_them_with_the_switch_on(): void
    {
        ValueLocale::set(['en']);
        foreach (['15/02/2027', '15/02/2027 17:00', '05.02.2027'] as $v) {
            $this->assertNull(RuleValidator::isoDate($v), "off: $v as before");
        }
        $this->on();
        $this->assertSame('2027-02-15', RuleValidator::isoDate('15/02/2027'));
        $this->assertSame('2027-02-15', RuleValidator::isoDate('15/02/2027 17:00'));
        $this->assertSame('2027-02-05', RuleValidator::isoDate('05.02.2027'));
        $this->assertNull(RuleValidator::isoDate('05/02/2027'), 'only a country tells: never guessed');
        $this->assertSame('2027-02-15', RuleValidator::isoDate('02/15/2027'), 'as before');
        $this->assertSame('2027-05-25', RuleValidator::isoDate('May 25, 2027'), 'as before');
    }

    public function test_a_search_in_several_languages_reads_a_dotted_day_day_first_with_the_switch_on(): void
    {
        ValueLocale::set(['en', 'de', 'fr']);
        $this->assertNull(LocaleDates::iso('05.02.2027'), 'off: the languages order it two ways');
        $this->on();
        $this->assertSame('2027-02-05', LocaleDates::iso('05.02.2027'));
        $this->assertNull(LocaleDates::iso('05/02/2027'), 'a slash is still read two ways');
        $this->assertSame('2027-02-15', LocaleDates::iso('15/02/2027'));
    }

    /**
     * The request's condition on the deadline as its drafter states it ({deadline, at_least, 2027-02-01}), read on the values
     * the EU's pages write. Off, the request's year was also required of the deadline (RequestRanges' period: "2027" is named
     * with a day and a month between it and "after"), so a deadline in 2028 was cut as outside the range.
     */
    public function test_a_deadline_on_or_after_a_day_reads_such_values(): void
    {
        ValueLocale::set(['en']);
        $schema = [['name' => 'tender_title', 'type' => 'string', 'role' => 'identity'], ['name' => 'deadline', 'type' => 'date']];
        $request = 'Open public tenders for IT services issued by public buyers in EU countries, with submission deadline on or after 1 February 2027';
        $constraints = [['column' => 'deadline', 'comparison' => 'at_least', 'bound' => '2027-02-01']];
        $types = ['tender_title' => 'string', 'deadline' => 'date'];
        $row = static fn(string $d): array => ['tender_title' => 'IT services', 'deadline' => $d];

        $ranges = RequestRanges::of($request, $schema, $constraints);
        $this->assertSame(['deadline' => ['regex' => '\b(2027)\b', 'after' => '2027-02-01']], $ranges, 'off: the year required too');
        $this->assertSame(['field' => 'deadline', 'value' => '2028-01-15'], RequestRanges::outside($row('2028-01-15'), $ranges, $types), 'off: a 2028 deadline cut');
        $this->assertSame(['deadline'], RequestRanges::unknown($row('05.02.2027'), $ranges), 'off: unread, so the row waits for its own page');
        $this->assertNull(RequestRanges::outside($row('15/01/2027'), $ranges, $types), 'off: unread, never cut');

        $this->on();
        $ranges = RequestRanges::of($request, $schema, $constraints);
        $this->assertSame(['deadline' => ['after' => '2027-02-01']], $ranges, 'the day, from it on');
        $this->assertNull(RequestRanges::outside($row('2028-01-15'), $ranges, $types), 'a 2028 deadline is on or after it');
        $this->assertSame([], RequestRanges::unknown($row('05.02.2027'), $ranges));
        $this->assertNull(RequestRanges::outside($row('05.02.2027'), $ranges, $types), 'inside');
        $this->assertSame(['field' => 'deadline', 'value' => '15/01/2027'], RequestRanges::outside($row('15/01/2027'), $ranges, $types), 'before the day asked');
        $this->assertSame(['deadline'], RequestRanges::unknown($row('05/02/2027'), $ranges), 'only a country tells: still unread');
        // The period's own bounds keep the period: "conferences in 2027" drafted from its first day to its last.
        $this->assertSame(['date' => ['regex' => '\b(2027)\b', 'after' => '2027-01-01', 'before' => '2027-12-31']], RequestRanges::of('Tech conferences in 2027',
            [['name' => 'name', 'type' => 'string'], ['name' => 'date', 'type' => 'date']],
            [['column' => 'date', 'comparison' => 'at_least', 'bound' => '2027-01-01'], ['column' => 'date', 'comparison' => 'at_most', 'bound' => '2027-12-31']]));
    }
}
