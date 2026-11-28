<?php
namespace Test\Validators;

use App\Lib\Harvester\Service\ConfigDatasetSynthesizer;
use App\Lib\Harvester\Validators\ValueCleaner;
use PHPUnit\Framework\TestCase;

/** A number column holds a full number in one unit: a page's scale is applied, a range's end goes to its column, a part period is flagged. */
final class AmountTest extends TestCase
{
    public function test_a_scale_is_applied_and_a_range_fills_its_ends(): void
    {
        $this->assertSame('120000', ValueCleaner::amount('$120K–$180K a year', 'salary_min'));
        $this->assertSame('180000', ValueCleaner::amount('$120K–$180K a year', 'salary_max'));
        $this->assertSame('185000', ValueCleaner::amount('120-185K', 'salary_max'));
        $this->assertSame('120000', ValueCleaner::amount('120-185K', 'salary_min'), 'the scale written after the range applies to each end');
        $this->assertSame('114500', ValueCleaner::amount('$114,500', 'salary_min'));
        $this->assertSame('180000', ValueCleaner::amount('$180k', 'salary_min'));
        $this->assertSame('100', ValueCleaner::amount('MAD 100–300', 'price'), 'a column that names no end takes the low one');
        $this->assertSame('1084.97', ValueCleaner::amount('$1,084.97', 'price'));
        $this->assertNull(ValueCleaner::amount('competitive', 'salary_min'));
    }

    public function test_a_value_given_for_part_of_a_period_is_flagged(): void
    {
        $this->assertTrue(ValueCleaner::partPeriod('$25 per hour', 'salary_min'));
        $this->assertFalse(ValueCleaner::partPeriod('$25 per hour', 'hourly_rate'), 'the column names the period');
        $this->assertFalse(ValueCleaner::partPeriod('$120K a year', 'salary_min'));
    }

    public function test_two_columns_for_one_thing_are_one(): void
    {
        $names = array_column(ConfigDatasetSynthesizer::oneColumnEach([['name' => 'brand'], ['name' => 'screen_size_inches'], ['name' => 'hdmi_ports'],
            ['name' => 'screen_size'], ['name' => 'hdmi_port_count'], ['name' => 'panel_type']]), 'name');
        $this->assertSame(['brand', 'screen_size_inches', 'hdmi_ports', 'panel_type'], $names);
    }

    public function test_a_range_is_only_between_two_amounts_and_a_currency_is_read(): void
    {
        $this->assertSame('120', ValueCleaner::amount('Model-120', 'price_max'), 'a dash after a name is neither a minus nor a range');
        $this->assertSame('990', ValueCleaner::amount('€ 500 - € 990', 'price_max'));
        $this->assertSame('120000', ValueCleaner::amount('90k to 120k', 'salary_max'));
        $this->assertSame('EUR', ValueCleaner::currency('12.50 EUR'));
        $this->assertSame('GBP', ValueCleaner::currency('£1,037'));
        $this->assertSame('USD', ValueCleaner::currency('US$ 999'));
        $this->assertNull(ValueCleaner::currency('$999'), 'a bare $ names several currencies');
        $this->assertSame('currency', ValueCleaner::currencyColumn([['name' => 'price', 'type' => 'price'], ['name' => 'currency', 'type' => 'string']]));
        $this->assertNull(ValueCleaner::currencyColumn([['name' => 'price', 'type' => 'price']]));
    }
}
