<?php
namespace Test\Validators;

use App\Lib\Harvester\Validators\RequestRanges;
use App\Lib\Harvester\Validators\ValueCleaner;
use PHPUnit\Framework\TestCase;

final class ValueCleanerTest extends TestCase
{
    public function test_a_url_keeps_no_tracking_parameter(): void
    {
        $this->assertSame('https://www.example.test/', ValueCleaner::url('https://www.example.test/?utm_source=dir&utm_medium=referral&utm_campaign=x'));
        $this->assertSame('https://shop.test/item?id=7', ValueCleaner::url('https://shop.test/item?id=7&gclid=abc&fbclid=def'));
        $this->assertSame('https://shop.test/item?lang=en#reviews', ValueCleaner::url('https://shop.test/item?ref=list&lang=en#reviews'));
        $this->assertSame('https://shop.test/item?REFERENCE=4', ValueCleaner::url('https://shop.test/item?REFERENCE=4'), 'a name that only starts like one is kept');
        $this->assertSame('https://shop.test/item', ValueCleaner::url('https://shop.test/item'));
        $this->assertSame('not a url ? really', ValueCleaner::url('not a url ? really'));
    }

    public function test_an_own_page_link_keeps_no_trailing_sub_page(): void
    {
        $this->assertSame('https://video.test/@someone', ValueCleaner::profileRoot('https://video.test/@someone/videos'));
        $this->assertSame('https://video.test/channel/UC123', ValueCleaner::profileRoot('https://video.test/channel/UC123/about'));
        $this->assertSame('https://site.test/about', ValueCleaner::profileRoot('https://site.test/about'), 'the site home is no own page: one segment stays');
        $this->assertSame('https://site.test/papers/10.1/x2', ValueCleaner::profileRoot('https://site.test/papers/10.1/x2'));
        $this->assertSame('https://site.test/team/maria-lopez', ValueCleaner::profileRoot('https://site.test/team/maria-lopez'));
    }

    public function test_a_number_column_holds_the_number(): void
    {
        $this->assertSame('2400000', ValueCleaner::number('2.4M'));
        $this->assertSame('412000', ValueCleaner::number('approx. 412K'));
        $this->assertSame('1250000', ValueCleaner::number('1,250,000 subscribers'));
        $this->assertSame('2030000', ValueCleaner::number('2.03 million'));
        $this->assertSame('1490000', ValueCleaner::number('1.49M (as of January 2026)'));
        $this->assertSame('2000000', ValueCleaner::number('more than two million'));
        $this->assertSame('150000', ValueCleaner::number('one hundred and fifty thousand'));
        $this->assertSame('2025', ValueCleaner::number('2025'));
        $this->assertSame('3.5', ValueCleaner::number('3.5'));
        $this->assertNull(ValueCleaner::number('Not provided in page text'));
        $this->assertNull(ValueCleaner::number('a lot'));
    }

    public function test_a_number_written_in_words_is_found_in_a_text(): void
    {
        $found = ValueCleaner::spelledNumbers('Her channel boasts more than two million subscribers.');
        $this->assertCount(1, $found);
        $this->assertSame(2000000.0, $found[0][0]);
    }

    public function test_a_range_on_a_number_never_cuts_a_value_that_holds_none(): void
    {
        $ranges = ['subscriber_count' => ['min' => 100000]];
        $types = ['subscriber_count' => 'number'];
        $this->assertNull(RequestRanges::outside(['subscriber_count' => 'unknown audience'], $ranges, $types));
        $this->assertNull(RequestRanges::outside(['subscriber_count' => 'more than two million'], $ranges, $types));
        $this->assertNotNull(RequestRanges::outside(['subscriber_count' => '56K'], $ranges, $types));
    }
}
