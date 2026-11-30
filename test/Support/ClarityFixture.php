<?php
namespace App\Test\Support;

use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};

/**
 * The request that showed why a search must get its request right with the person (the operator, 2026-11-23: 11 rows mixing
 * carriers' monthly plans at $180, a refurbished seller and rows with no price), and a fake reading of it with the assumptions
 * a model lists, each with its stakes: the tests of the questions, the plan card's Assumed lines and the API share them. Its
 * open choices are asked, highest stakes first: the condition, the lock, which retailers count as major. No AI is called.
 */
final class ClarityFixture
{
    public const REQUEST = 'Prices of the iPhone 17 Pro 256 GB at major US and UK retailers, with retailer, price, condition, currency and product link';

    public const READING = [
        'named' => [['name' => 'iPhone 17 Pro', 'known' => true]], 'lookups' => [],
        'kind' => 'price listing', 'kind_plural' => 'price listings', 'criteria' => 'the iPhone 17 Pro 256 GB offered by a major US or UK retailer',
        'confidence' => 'medium', 'reason' => 'What counts as a price and which retailers are major are assumed.',
        'assumptions' => [
            ['about' => 'counts', 'label' => 'Condition', 'chose' => 'New', 'alternatives' => ['Refurbished', 'Used', 'Any condition', 'Open box'],
                'impact' => 'high', 'question' => 'Which condition should count?', 'stakes' => 'high'],
            ['about' => 'counts', 'label' => 'Lock', 'chose' => 'Unlocked', 'alternatives' => ['Carrier-locked deals too'], 'impact' => 'high',
                'question' => 'Unlocked phones only, or carrier deals too?', 'stakes' => 'high'],
            ['about' => 'counts', 'label' => 'Price', 'chose' => 'Outright price', 'alternatives' => ['Monthly plan price'], 'impact' => 'high',
                'question' => 'Outright prices only, or monthly plans too?', 'stakes' => 'medium'],
            ['about' => 'scope', 'label' => 'Retailers', 'chose' => 'National chains and the maker\'s own store', 'alternatives' => ['Any retailer', 'Marketplaces too'],
                'impact' => 'high', 'question' => 'Which retailers count as major?', 'stakes' => 'medium'],
            ['about' => 'time', 'label' => 'Prices as of', 'chose' => 'Today', 'alternatives' => ['Launch prices'], 'impact' => 'high', 'question' => 'Current or launch prices?', 'stakes' => 'low'],
            ['about' => 'place', 'label' => 'Countries', 'chose' => 'US and UK', 'alternatives' => ['US only'], 'impact' => 'high', 'question' => 'Which countries?', 'stakes' => 'medium'],
            ['about' => 'languages', 'label' => 'Languages', 'chose' => 'English', 'alternatives' => [], 'impact' => 'low', 'question' => '', 'stakes' => 'low'],
        ],
    ];

    /** The reading of $request as the Understander makes it from $reading (one fake call). */
    public static function read(array $reading = self::READING, string $request = self::REQUEST): Assignment
    {
        return (new Understander(new AssignmentReader((new FakeLlm())->pushExtract($reading), 'm')))->understand($request);
    }

    /** The reading of REQUEST with its three questions answered (New, Unlocked, the retailers named): settled. */
    public static function answered(): Assignment
    {
        return self::read()->answered(['counts-1' => 'New', 'counts-2' => 'Unlocked', 'scope-1' => 'Apple, Best Buy, Amazon, Currys, Argos']);
    }
}
