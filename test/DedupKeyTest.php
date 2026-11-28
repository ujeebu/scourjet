<?php
namespace App\Test;

use App\Lib\Harvester\DedupKey;
use PHPUnit\Framework\TestCase;

class DedupKeyTest extends TestCase
{
    public function test_prefers_phone_when_present(): void
    {
        $a = DedupKey::for(['name' => 'Austin Dental', 'address' => 'X', 'phone' => '+15125550142'], ['phone', 'name+address']);
        $b = DedupKey::for(['name' => 'DIFFERENT Dental', 'address' => 'Y', 'phone' => '+15125550142'], ['phone', 'name+address']);
        $this->assertSame($a, $b, 'same phone => same key regardless of other fields');
    }

    public function test_falls_back_to_name_address(): void
    {
        $a = DedupKey::for(['name' => 'Austin  Dental', 'address' => '100 Main St'], ['phone', 'name+address']);
        $b = DedupKey::for(['name' => 'austin dental', 'address' => '100 main st'], ['phone', 'name+address']);
        $this->assertSame($a, $b, 'name+address normalized case/space-insensitively');
    }

    public function test_distinct_when_no_key_fields(): void
    {
        $a = DedupKey::for(['note' => 'one'], ['phone', 'name+address']);
        $b = DedupKey::for(['note' => 'two'], ['phone', 'name+address']);
        $this->assertNotSame($a, $b);
    }
}
