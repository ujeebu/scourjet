<?php
namespace Test\Entity;

use App\Lib\Harvester\Entity\ItemQualifiers;
use PHPUnit\Framework\TestCase;

final class ItemQualifiersExtraTest extends TestCase
{
    public function test_an_offer_in_another_condition_names_it(): void
    {
        $ask = 'Collect prices of the Phone X Pro 256 GB at US retailers';
        $this->assertSame('renewed', ItemQualifiers::condition('Shop One Renewed', $ask));
        $this->assertSame('prepaid', ItemQualifiers::condition('Phone X Pro 256 GB Prepaid', $ask));
        $this->assertSame('carrier locked', ItemQualifiers::condition('Phone X Pro - Carrier Locked', $ask));
        $this->assertNull(ItemQualifiers::condition('Phone X Pro 256 GB Unlocked', $ask));
        $this->assertNull(ItemQualifiers::condition('Phone X Pro, no contract', $ask));
        $this->assertNull(ItemQualifiers::condition('Shop One Renewed', 'Collect prices of renewed Phone X Pro offers'), 'the request asks for it');
    }

    public function test_another_capacity_in_the_offers_words(): void
    {
        $this->assertTrue(ItemQualifiers::differsIn('Phone X Pro 512 GB', '256 GB'));
        $this->assertFalse(ItemQualifiers::differsIn('Phone X Pro 256GB Silver', '256 GB'));
        $this->assertNull(ItemQualifiers::differsIn('Phone X Pro Silver', '256 GB'));
        $this->assertNull(ItemQualifiers::differsIn('Phone X Pro 1 TB', '256 GB'), 'another unit says nothing of this one');
    }
}
