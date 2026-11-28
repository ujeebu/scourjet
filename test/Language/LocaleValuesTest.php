<?php
namespace Test\Language;

use App\Lib\Harvester\Language\{LocaleDates, LocaleNumbers, ValueLocale};
use App\Lib\Harvester\Validators\{DateValidator, RuleValidator, ValueCleaner};
use PHPUnit\Framework\TestCase;

/**
 * Numbers and dates read as the search's languages write them (M5), from ICU's data; a value
 * those languages read two ways is flagged, never guessed; a search wholly in English reads them
 * exactly as before.
 */
final class LocaleValuesTest extends TestCase
{
    protected function tearDown(): void
    {
        ValueLocale::set([]);
    }

    public function test_numbers_in_each_language(): void
    {
        ValueLocale::set(['fr']);
        $this->assertSame('1234.56', RuleValidator::numberText('1.234,56 €'));
        $this->assertSame('1234.56', RuleValidator::numberText('1 234,56'));
        $this->assertSame('1250', RuleValidator::numberText('1.250 €'), 'French: a point before three digits groups thousands');
        $this->assertSame('1.250', RuleValidator::numberText('1,250'), 'French: a comma is the decimal mark (1.25)');
        $this->assertSame('123', RuleValidator::numberText('١٢٣'));
        $this->assertSame('2000000', ValueCleaner::number('plus de deux millions'));
        ValueLocale::set(['de']);
        $this->assertSame('12500', RuleValidator::numberText('12.500 €'));
        $this->assertNull(ValueCleaner::number('zwei Millionen'), 'a spelled number ICU reads only in part is no number');
        ValueLocale::set(['ar']);
        $this->assertSame(1230.0, RuleValidator::number('١٢٣٠ مشارك'));
        $this->assertSame('12.5', RuleValidator::numberText('١٢٫٥'), 'the Arabic decimal mark');
        ValueLocale::set(['ja']);
        $this->assertSame('1200', RuleValidator::numberText('１，２００人'));
    }

    public function test_a_number_the_search_languages_read_two_ways_is_ambiguous(): void
    {
        ValueLocale::set(['fr', 'en']);
        $this->assertTrue(LocaleNumbers::ambiguous('1.250'));
        $this->assertTrue(LocaleNumbers::ambiguous('1,250'));
        $this->assertFalse(LocaleNumbers::ambiguous('1.250,00'), 'both marks: one reading');
        $this->assertFalse(LocaleNumbers::ambiguous('1.25'), 'two digits after: a decimal in both');
        $this->assertFalse(LocaleNumbers::ambiguous('1.250.000'));
        $this->assertSame('1250', RuleValidator::numberText('1.250'), 'read as the request\'s language (the first) writes it');
        ValueLocale::set(['fr']);
        $this->assertFalse(LocaleNumbers::ambiguous('1.250'), 'one language: one reading');
    }

    public function test_english_reads_numbers_as_before(): void
    {
        ValueLocale::set(['en']);
        $this->assertTrue(ValueLocale::englishOnly());
        $this->assertSame('1.250', RuleValidator::numberText('1.250'), 'a decimal point (1.25)');
        $this->assertSame('1250', RuleValidator::numberText('1,250'));
        $this->assertSame('1084.97', RuleValidator::numberText('$1,084.97'));
        $this->assertSame('249.90', RuleValidator::numberText('249,90'));
        $this->assertSame('2000000', ValueCleaner::number('more than two million'));
        ValueLocale::set([]);
        $this->assertTrue(ValueLocale::englishOnly(), 'a search that names no language is read in English, as before');
    }

    public function test_dates_in_each_language(): void
    {
        ValueLocale::set(['fr']);
        $this->assertSame('2027-05-25', LocaleDates::iso('25 mai 2027'));
        $this->assertSame('2026-08-01', LocaleDates::iso('le 1er août 2026'));
        $this->assertSame('2026-04-03', LocaleDates::iso('03/04/2026'), 'French writes the day first');
        $this->assertSame('2026-04-03', (new DateValidator())->validate('03/04/2026')->normalized);
        ValueLocale::set(['de']);
        $this->assertSame('2026-03-15', LocaleDates::iso('15. März 2026'));
        ValueLocale::set(['es']);
        $this->assertSame('2026-03-15', LocaleDates::iso('15 de marzo de 2026'));
        ValueLocale::set(['ar']);
        $this->assertSame('2027-03-15', LocaleDates::iso('15 مارس 2027'));
        $this->assertSame('2027-04-20', LocaleDates::iso('٢٠ أبريل ٢٠٢٧'));
        ValueLocale::set(['ja']);
        $this->assertSame('2026-03-15', LocaleDates::iso('2026年3月15日'));
        $this->assertSame('2026-03-15', (new DateValidator())->validate('2026年3月15日')->normalized);
        $this->assertSame(['2026-03-15', '2026-04-01'], LocaleDates::all('2026年3月15日〜2026年4月1日'));
    }

    public function test_a_numeric_day_the_languages_order_two_ways_is_no_date(): void
    {
        ValueLocale::set(['fr', 'en']);
        $this->assertNull(LocaleDates::iso('03/04/2026'));
        $this->assertFalse((new DateValidator())->validate('03/04/2026')->valid, 'never guessed');
        $this->assertSame('2026-04-13', LocaleDates::iso('13/04/2026'), 'a day past 12 says the order');
    }

    public function test_english_reads_dates_as_before(): void
    {
        ValueLocale::set(['en']);
        $this->assertSame(date('Y-m-d', (int) strtotime('03/04/2026')), (new DateValidator())->validate('03/04/2026')->normalized);
        $this->assertFalse((new DateValidator())->validate('25 mai 2027')->valid, 'English reads no French month, as before');
        $this->assertSame('2027-05-25', RuleValidator::isoDate('May 25, 2027'));
    }

    public function test_a_language_written_as_a_name_is_its_code_and_a_word_that_is_none_is_left_out(): void
    {
        // A template or the planner may name the languages: "Portuguese" read as "po" made every formatter of the search throw.
        ValueLocale::forSearch(['languages' => ['Portuguese', 'English']]);
        $this->assertSame(['pt', 'en'], ValueLocale::languages());
        $this->assertSame(',', ValueLocale::decimalMark('pt'));
        foreach (['pt' => 'pt', 'pt-BR' => 'pt', 'pt_BR' => 'pt', 'Français' => 'fr', 'Deutsch' => 'de', 'Japanese' => 'ja', 'العربية' => 'ar', 'po' => '', 'not a language' => ''] as $in => $code) {
            $this->assertSame($code, ValueLocale::code($in), $in);
        }
        ValueLocale::forSearch(['languages' => ['Klingonese']]);
        $this->assertSame(['en'], ValueLocale::languages(), 'none that is a language: English, as a search with none');
        ValueLocale::set([]);
    }
}
