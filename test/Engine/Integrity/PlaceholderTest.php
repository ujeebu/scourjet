<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Engine\Integrity\Integrity;
use PHPUnit\Framework\TestCase;

final class PlaceholderTest extends TestCase
{
    /**
     * @covers-rule R3
     */
    public function test_a_masked_phone_is_a_placeholder(): void
    {
        $this->assertTrue(Integrity::placeholder('2125200xxxx0', 'phone'));
        $this->assertFalse(Integrity::placeholder('0522345678', 'phone'));
    }

    /**
     * @covers-rule R3
     */
    public function test_a_name_alone_is_not_a_row(): void
    {
        $this->assertFalse(Integrity::isRow(['name' => 'X', 'phone' => '', 'website' => ''], ['name']));
    }

    /**
     * @covers-rule R3
     */
    public function test_a_name_with_a_real_contact_is_a_row(): void
    {
        $this->assertTrue(Integrity::isRow(['name' => 'X', 'phone' => '0522345678'], ['name']));
    }

    /**
     * @covers-rule R3
     */
    public function test_a_name_with_only_a_placeholder_is_not_a_row(): void
    {
        $this->assertFalse(Integrity::isRow(['name' => 'X', 'phone' => '2125200xxxx0'], ['name']));
        $this->assertFalse(Integrity::isRow(['name' => '', 'phone' => '  '], ['name']));
    }
}
