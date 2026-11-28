<?php
namespace Test\Entity;

use App\Lib\Harvester\Entity\ItemQualifiers;
use App\Lib\Harvester\Language\Vocabulary;
use PHPUnit\Framework\TestCase;

/**
 * A used item's grade and a phone bound to one network are another item than the plain product
 * (app/Config/offer_conditions.json, grades and locks): the iPhone 17 Pro canaries of 2026-11-16
 * kept marketplace listings graded "Excellent", "Very Good", "Good Condition", "93% Battery",
 * "T-Mobile Only", "CRICKET ONLY" and "UnlockedOpen Box" as offers of the new phone, most of two
 * runs' rows. A seller's name is never read for a grade (a shop called "The Good Guys").
 */
final class OfferGradesTest extends TestCase
{
    private const ASK = 'Collect iPhone 17 Pro 256GB prices from US retailers with retailer name, price, condition, and product link';

    protected function tearDown(): void
    {
        Vocabulary::reset();
    }

    /** @return iterable<string, array{string, string}> the product names the live runs kept, and the word that makes each another item */
    public static function liveListings(): iterable
    {
        yield 'grade after a dash' => ['Apple iPhone 17 Pro 256GB Unlocked - Excellent -- 90%+ Battery', 'excellent'];
        yield 'grade mid-name' => ['Apple iPhone 17 Pro 256GB Unlocked Very Good All Colors', 'very good'];
        yield 'grade with condition' => ['Apple iPhone 17 Pro 256GB Unlocked Very Good Condition - All Colors', 'very good condition'];
        yield 'excellent condition' => ['Apple iPhone 17 Pro 256GB Unlocked Excellent Condition - All Colors', 'excellent condition'];
        yield 'good condition, battery' => ['Apple iPhone 17 Pro 256GB Silver Unlocked A3256 93% Battery - Good Condition', 'good condition'];
        yield 'grade last' => ['Apple iPhone 17 Pro A3256 256GB T-Mobile Locked Deep Blue Excellent', 'excellent'];
        yield 'battery health' => ['Apple iPhone 17 Pro A3256 256GB Cosmic Orange Unlocked 97% battery health', 'battery health'];
        yield 'network only' => ['Apple iPhone 17 Pro T-Mobile Only 256GB Cosmic Orange', 'mobile only'];
        yield 'network only, capitals' => ['Apple iPhone 17 Pro A3256 256GB | Deep Blue | CRICKET ONLY', 'cricket only'];
        yield 'words run together' => ['Apple iPhone 17 Pro 256GB UnlockedOpen Box All Colors', 'open box'];
        yield 'French grade' => ['iPhone 17 Pro 256 Go - Très bon état', 'tres bon etat'];
        yield 'Spanish grade' => ['iPhone 17 Pro 256 GB como nuevo', 'como nuevo'];
        yield 'German grade' => ['iPhone 17 Pro 256 GB – wie neu', 'wie neu'];
        yield 'Arabic grade' => ['ايفون 17 برو 256 جيجا حالة ممتازة', 'حالة ممتازة'];
        yield 'Japanese grade' => ['iPhone 17 Pro 256GB 美品', '美品'];
    }

    /** @dataProvider liveListings */
    #[\PHPUnit\Framework\Attributes\DataProvider('liveListings')]
    public function test_a_graded_or_network_bound_listing_is_another_item(string $name, string $word): void
    {
        $this->assertSame($word, ItemQualifiers::condition($name, self::ASK));
    }

    public function test_the_plain_product_is_no_other_item(): void
    {
        foreach (['Apple - iPhone 17 Pro 256GB - Deep Blue (Unlocked)', 'Apple iPhone 17 Pro 256GB Silver Factory Unlocked', 'iPhone 17 Pro 256GB (Unlocked)',
            'New T-Mobile Apple iPhone 17 Pro 256GB Deep Blue MG7M4LL/A', 'Apple iPhone 17 Pro, US Version, 256GB, eSIM', 'iPhone 17 Pro 256GB - Online Only deal',
            'iPhone 17 Pro 256GB, in store only', 'iPhone 17 Pro 256GB - limited time only', 'iPhone 17 Pro 256GB Mint Green'] as $plain) {
            $this->assertNull(ItemQualifiers::condition($plain, self::ASK), $plain);
        }
    }

    public function test_a_sellers_name_is_never_read_for_a_grade_or_a_lock(): void
    {
        $this->assertNull(ItemQualifiers::condition('The Good Guys', self::ASK, true));
        $this->assertSame('good', ItemQualifiers::condition('The Good Guys', self::ASK), 'the same words in a listing are its grade');
        $this->assertSame('renewed', ItemQualifiers::condition('Amazon Renewed', self::ASK, true), 'a seller named after a condition still says it');
        $this->assertSame([], ItemQualifiers::conditionsOf(['retailer' => 'The Good Guys', 'condition' => 'New'], self::ASK, 'retailer'));
        $this->assertSame(['good'], ItemQualifiers::conditionsOf(['retailer' => 'eBay', 'condition' => 'Good'], self::ASK, 'retailer'));
    }

    public function test_a_grade_the_request_asks_for_is_no_other_item(): void
    {
        $this->assertNull(ItemQualifiers::condition('Apple iPhone 17 Pro 256GB Unlocked Good Condition', 'used iPhone 17 Pro 256GB in good condition'));
        $this->assertNull(ItemQualifiers::condition('Apple iPhone 17 Pro T-Mobile Only', 'iPhone 17 Pro for T-Mobile only'));
    }

    public function test_grades_and_locks_hold_the_six_languages(): void
    {
        foreach (['grades', 'locks'] as $c) {
            foreach (Vocabulary::LANGUAGES as $lang) {
                $this->assertNotSame([], Vocabulary::words('offer_conditions', $c, [$lang]), "$c: $lang");
            }
        }
    }
}
