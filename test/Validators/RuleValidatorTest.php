<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\RuleValidator;
use PHPUnit\Framework\TestCase;

class RuleValidatorTest extends TestCase
{
    public function test_regex(): void
    {
        $v = new RuleValidator(['regex' => '^[A-Z]{3}-\d{4}$']);
        $this->assertTrue($v->validate('ABC-1234')->valid);
        $this->assertFalse($v->validate('abc-1')->valid);
    }

    public function test_enum_in_normalizes_to_configured_spelling(): void
    {
        $v = new RuleValidator(['in' => ['In Stock', 'Out of Stock']]);
        $r = $v->validate('in stock');
        $this->assertTrue($r->valid);
        $this->assertSame('In Stock', $r->normalized);
        $this->assertFalse($v->validate('backordered')->valid);
    }

    public function test_min_max_numeric(): void
    {
        $v = new RuleValidator(['min' => 0, 'max' => 1000]);
        $this->assertTrue($v->validate('249,90')->valid);   // comma decimal tolerated
        $this->assertFalse($v->validate('-5')->valid);
        $this->assertFalse($v->validate('2000')->valid);
    }

    public function test_min_max_on_a_text_field_bound_its_length(): void
    {
        // A title "min 5" is five characters, not a number of at least 5: a title with no number
        // (or a small one) is a valid title.
        $v = new RuleValidator(['min' => 5], 'string');
        $this->assertTrue($v->validate('Quantifying the self-discharge rate of solid-state batteries')->valid);
        $this->assertTrue($v->validate('3D-Printing Electrolytes for Solid-State Batteries')->valid);
        $this->assertSame('Ionic', $v->validate(' Ionic ')->normalized);
        $this->assertFalse($v->validate('Li')->valid);
        $short = new RuleValidator(['max' => 10], 'text');
        $this->assertTrue($short->validate('Été 2025')->valid);   // eight characters, not bytes
        $this->assertFalse($short->validate('A much longer value')->valid);
    }

    public function test_min_max_on_a_numeric_field_stay_numeric_bounds(): void
    {
        foreach (['number', 'price', 'integer', null] as $type) {
            $v = new RuleValidator(['min' => 100000], $type);
            $this->assertTrue($v->validate('250000')->valid, (string) $type);
            $this->assertFalse($v->validate('5000')->valid, (string) $type);
            $this->assertFalse($v->validate('many')->valid, (string) $type);
        }
    }

    public function test_numeric_bounds_read_a_counts_short_form_and_its_thousands(): void
    {
        $v = new RuleValidator(['min' => 100000], 'number');
        foreach (['2.1M', '657K', '1.2 million', '9.39M subscribers', '1,200,000', '250 000', '3bn'] as $ok) {
            $this->assertTrue($v->validate($ok)->valid, $ok);
            $this->assertSame($ok, $v->validate($ok)->normalized, 'the value is kept as written');
        }
        foreach (['99.3K', '45.7K', '10K', '1,200', '5 Monate', 'Top 10 2025'] as $below) {
            $this->assertFalse($v->validate($below)->valid, $below);
        }
        $this->assertTrue((new RuleValidator(['min' => 0, 'max' => 1000], 'price'))->validate('249,90')->valid, 'a decimal comma');
        $this->assertFalse((new RuleValidator(['max' => 1000], 'price'))->validate('1.249,90')->valid, 'thousands then a decimal comma');
    }

    public function test_a_date_rule_is_checked_on_the_dates_iso_form_when_the_value_names_its_day(): void
    {
        $v = new RuleValidator(['regex' => '^2027-'], 'date');
        $this->assertSame('2027-05-25', $v->validate('25 May 2027')->normalized);
        $this->assertSame('2027-01-21', $v->validate('January 21, 2027')->normalized);
        $this->assertSame('2027-03-02', $v->validate('2027-03-02')->normalized);
        $this->assertFalse($v->validate('24 November 2026')->valid);
        $this->assertFalse($v->validate('December 2027')->valid, 'no day: never given one');
        $this->assertFalse($v->validate('next Friday')->valid);
        $this->assertFalse($v->validate('05/06/2027')->valid, 'day and month could be either way');
        $this->assertSame('2027-06-25', $v->validate('25.06.2027')->normalized);
        $this->assertFalse((new RuleValidator(['regex' => '^2027-'], 'string'))->validate('25 May 2027')->valid, 'only a date field');
    }

    public function test_contains(): void
    {
        $v = new RuleValidator(['contains' => 'Austin']);
        $this->assertTrue($v->validate('100 Main St, Austin')->valid);
        $this->assertFalse($v->validate('Dallas downtown')->valid);
    }
}
