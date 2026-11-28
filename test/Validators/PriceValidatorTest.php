<?php
namespace App\Test\Validators;

use App\Lib\Harvester\Validators\PriceValidator;
use PHPUnit\Framework\TestCase;

/** A price is the number the page wrote, its thousands separators read as such: $1,084.97 is never 1.084. */
final class PriceValidatorTest extends TestCase
{
    public function test_thousands_separators_are_not_decimal_marks(): void
    {
        $v = new PriceValidator();
        $this->assertSame('1084.97', $v->validate('$1,084.97')->normalized);
        $this->assertSame('1089', $v->validate('£1,089')->normalized);
        $this->assertSame('1249.90', $v->validate('1.249,90 €')->normalized);
        $this->assertSame('249.90', $v->validate('249,90 €')->normalized);
        $this->assertSame('45.00', $v->validate('45.00')->normalized);
        $this->assertSame('12.50', $v->validate('12.50 EUR')->normalized);
        $this->assertSame('1099', $v->validate('USD 1 099')->normalized);
        $this->assertFalse($v->validate('call us')->valid);
    }
}
