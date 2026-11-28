<?php
namespace Test\Service;

use App\Lib\Harvester\Service\QueryOrder;
use PHPUnit\Framework\TestCase;

/** A search over several places reads each place's searches in turn, so a pass cut short by its deadline still covers every place. */
final class QueryOrderTest extends TestCase
{
    public function test_the_searches_of_each_place_the_request_names_take_turns(): void
    {
        $q = ['phone price USA', 'phone price United States', 'phone buy online USA', 'phone Best Buy',
            'phone price UK', 'phone price United Kingdom', 'phone Argos'];
        $this->assertSame(['phone price USA', 'phone price UK', 'phone Best Buy', 'phone price United States', 'phone price United Kingdom', 'phone Argos', 'phone buy online USA'],
            QueryOrder::interleave($q, ['United States', 'United Kingdom']));
    }

    public function test_a_location_written_as_one_list_of_places_takes_turns_too(): void
    {
        // The iphone canary's plan on f5e62b9 (serp_location "US,UK"): the UK was searched fifth and its pages never read before the deadline.
        $q = ['iPhone 17 Pro 256GB price', 'iPhone 17 Pro 256 GB buy', 'iPhone 17 Pro 256GB retailers', 'iPhone 17 Pro 256GB US price', 'iPhone 17 Pro 256GB UK price'];
        $this->assertSame(['iPhone 17 Pro 256GB US price', 'iPhone 17 Pro 256GB UK price', 'iPhone 17 Pro 256GB price', 'iPhone 17 Pro 256 GB buy', 'iPhone 17 Pro 256GB retailers'],
            QueryOrder::interleave($q, 'US,UK'));
        $this->assertSame(['US' => 'US', 'GB' => 'UK'], QueryOrder::places('US,UK'));
        $this->assertSame(['FR' => 'France', 'BE' => 'Belgium'], QueryOrder::places(['France; Belgium']));
        $this->assertSame([], QueryOrder::places('Europe'), 'a region is no one place');
    }

    public function test_a_place_the_location_names_that_no_search_names_gets_one(): void
    {
        $q = ['phone price', 'phone price USA', 'site:shop.test phone'];
        $this->assertSame(['phone price UK'], QueryOrder::missingPlaces($q, 'US,UK'));
        $this->assertSame([], QueryOrder::missingPlaces([...$q, 'phone price UK'], 'US,UK'), 'every place has its search');
        $this->assertSame([], QueryOrder::missingPlaces($q, 'United States'), 'one place: the plan stands');
        $this->assertSame([], QueryOrder::missingPlaces(['phone price USA'], 'US,UK'), 'no search naming no place to build on');
    }

    public function test_one_place_or_none_keeps_the_order(): void
    {
        $q = ['a USA', 'b UK', 'c'];
        $this->assertSame($q, QueryOrder::interleave($q, 'United States'));
        $this->assertSame($q, QueryOrder::interleave($q, null));
        $this->assertSame($q, QueryOrder::interleave($q, 'Europe'));
    }
}
