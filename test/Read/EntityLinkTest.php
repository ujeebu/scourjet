<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\EntityLink;
use PHPUnit\Framework\TestCase;

final class EntityLinkTest extends TestCase
{
    public function test_an_address_that_writes_the_entrys_name_is_its_own(): void
    {
        $this->assertTrue(EntityLink::addressed('https://videos.example/c/ThePlainBagel', ['The Plain Bagel']));
        $this->assertTrue(EntityLink::addressed('https://videos.example/@marktilbury', ['Mark Tilbury']));
        $this->assertTrue(EntityLink::addressed('https://videos.example/c/FinancialEducation/featured', ['Jeremy Lefebvre', 'Financial Education']));
        $this->assertTrue(EntityLink::addressed('https://tenders.example/tender-detail/acquisition-of-scada-licenses-for-drinking-a-Z',
            ['Acquisition Of Scada Licenses For Drinking Water Treatment Plants']), 'a slug cut short still writes three of its words');
    }

    public function test_an_address_by_another_things_id_is_not_the_entrys_own(): void
    {
        $this->assertFalse(EntityLink::addressed('https://videos.example/watch?v=TG5BuV3SmeU', ['Bob Invests']));
        $this->assertFalse(EntityLink::addressed('https://bids.example/bids/116523', ['Integrated Electronic Security System Modernization']));
        $this->assertFalse(EntityLink::addressed('not a url', ['Bob Invests']));
    }

    public function test_an_address_that_writes_an_identifier_the_entry_holds_is_its_own(): void
    {
        $types = ['title' => 'string', 'doi' => 'string', 'year' => 'number'];
        $this->assertTrue(EntityLink::addressed('https://papers.example/article/10.1038/s41560-026-02090-x', ['Electronic conductivity of solid electrolytes'],
            ['doi' => 'https://doi.org/10.1038/s41560-026-02090-x'], $types), 'a DOI written as its link');
        $this->assertTrue(EntityLink::addressed('https://tenders.example/notice/5301-26-pf29-autodesk', ['Software maintenance'], ['ref' => '5301-26-Pf29'], ['ref' => 'string']));
        $this->assertFalse(EntityLink::addressed('https://papers.example/article/2026001', ['A study'], ['year' => '2026001'], $types), 'a number is no identifier');
    }
}
