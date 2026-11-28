<?php
namespace App\Test\Entity;

use App\Lib\Harvester\Entity\ItemQualifiers;
use PHPUnit\Framework\TestCase;

/** The one item a request names, and whether an offer is of it. Fixtures are made up. */
final class ItemQualifiersTest extends TestCase
{
    public function test_the_item_and_its_qualifiers_are_kept_as_columns(): void
    {
        $item = ItemQualifiers::of(['name' => 'Phone X Pro', 'qualifiers' => [['name' => 'Storage capacity', 'value' => '256 GB'], ['name' => 'condition', 'value' => 'new'], ['name' => 'x', 'value' => '']]]);
        $this->assertSame(['name' => 'Phone X Pro', 'qualifiers' => ['storage_capacity' => '256 GB', 'condition' => 'new']], $item);
        $this->assertSame($item, ItemQualifiers::of($item), 'the kept form reads back');
        $this->assertSame(['condition'], array_column(ItemQualifiers::columns($item, [['name' => 'retailer'], ['name' => 'Storage_Capacity']]), 'name'));
        $this->assertNull(ItemQualifiers::of(null));
        $this->assertSame('Phone X Pro (storage capacity 256 GB, condition new)', ItemQualifiers::phrase($item));
    }

    public function test_an_offer_lacking_a_word_of_the_wanted_value_is_another_item(): void
    {
        $this->assertTrue(ItemQualifiers::differs('Renewed', 'new'));
        $this->assertTrue(ItemQualifiers::differs('512GB', '256 GB'));
        $this->assertFalse(ItemQualifiers::differs('256GB', '256 GB'), 'the same value written another way');
        $this->assertFalse(ItemQualifiers::differs('New', 'new'));
        $this->assertNull(ItemQualifiers::differs('Phone X Pro Max', 'Phone X Pro'), 'more words: maybe another variant, flagged not cut');
    }

    public function test_a_number_the_request_names_is_compared_as_a_number_however_the_value_writes_it(): void
    {
        foreach (['65"', '65 Inch', '65', '65-inch', '65 inches', '48" 55" 65" 77" 83"', '55, 65, 77, 83 inches'] as $v) {
            $this->assertFalse(ItemQualifiers::differs($v, '65 inches'), "$v is 65 inches, or sold in it");
        }
        $this->assertTrue(ItemQualifiers::differs('55"', '65 inches'), 'another size');
        $this->assertTrue(ItemQualifiers::differs('55 Inch, 77 Inch', '65 inches'), 'sizes that all exclude it');
        $this->assertTrue(ItemQualifiers::differs('1 TB', '256 GB'));
        $this->assertNull(ItemQualifiers::differs('', '65 inches'), 'an unknown value never cuts');
        $this->assertNull(ItemQualifiers::differs('Phone 17 Pro Max', 'Phone 17 Pro'), 'a number with other words is no measure: as before');
        $this->assertNull(ItemQualifiers::differs('QD-OLED', 'OLED'), 'a sub-type or marketing name of the type is never cut');
        $this->assertNull(ItemQualifiers::differs('OLED evo', 'OLED'));
    }

    public function test_a_value_is_another_item_only_on_evidence(): void
    {
        // One defining word, a measure: a value that lacks it, or another size, is another value (as differs() reads them).
        foreach ([['Mini LED', 'OLED'], ['LCD', 'OLED'], ['Renewed', 'new'], ['Hybrid', 'remote'], ['Cerrada', 'abierta'], ['512 GB', '256 GB'],
            ['55"', '65 inches'], ['55-inch', '65-inch'], ['1 TB', '256 GB']] as [$v, $w]) {
            $this->assertTrue(ItemQualifiers::otherValue($v, $w), "$v for $w");
        }
        foreach ([['New', 'new'], ['256GB', '256 GB'], ['65 Inch', '65 inches'], ['Remote', 'remote']] as [$v, $w]) {
            $this->assertFalse(ItemQualifiers::otherValue($v, $w), "$v for $w");
        }
        $this->assertNull(ItemQualifiers::otherValue('QD-OLED', 'OLED'), 'more words: maybe a variant, flagged');
        // Alternatives: any one of them is the value asked (the battery's Michelin request, 2026-11-24: "1, 2 or 3").
        foreach (['3', 'Three', 'Two', '1', '2 stars'] as $v) { $this->assertFalse(ItemQualifiers::otherValue($v, '1, 2 or 3'), $v); }
        $this->assertTrue(ItemQualifiers::otherValue('0', '1, 2 or 3'), 'a number alone outside them');
        $this->assertNull(ItemQualifiers::otherValue('Bib Gourmand', '1, 2 or 3'), 'words that write no number cannot tell');
        foreach (['Go', 'Golang'] as $v) { $this->assertFalse(ItemQualifiers::otherValue($v, 'Go (Golang)'), $v); }
        $this->assertTrue(ItemQualifiers::otherValue('Python', 'Go (Golang)'));
        // A year asked: a number alone that is another year differs, another number beside words ("Cohort 18") cannot tell.
        $this->assertTrue(ItemQualifiers::otherValue('2026', '2027'));
        $this->assertFalse(ItemQualifiers::otherValue('Spring 2027', '2027'));
        $this->assertNull(ItemQualifiers::otherValue('Cohort 18', '2027'));
        // A phrase that describes the kind: a value that writes it otherwise (a Maps category, an archive's subject) is no evidence.
        foreach ([['Teeladen', 'specialty tea'], ['Gemeinnützige Organisation', 'free legal advice for refugees'],
            ['Information Retrieval', 'retrieval-augmented generation for question answering'], ['Computation and Language (cs.CL)', 'retrieval-augmented generation for question answering'],
            ['Open', 'open for applications'], ['Limpieza', 'limpieza de edificios públicos'], ['big screen', '65 inches']] as [$v, $w]) {
            $this->assertNull(ItemQualifiers::otherValue($v, $w), "$v for $w");
        }
        $this->assertFalse(ItemQualifiers::otherValue('Specialty Tea', 'specialty tea'));
        $this->assertNull(ItemQualifiers::otherValue('', 'OLED'), 'an unknown value never cuts');
    }

    public function test_a_link_or_title_naming_the_lines_other_model_is_another_item(): void
    {
        $pro = ['name' => 'iPhone 17 Pro', 'qualifiers' => ['storage_capacity' => '256 GB']];
        // The iphone canary 5f551e073753ab39's Best Buy row: its link names the non-Pro model.
        $this->assertSame('iphone 17', ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://www.bestbuy.com/product/apple-iphone-17-256gb-mist-blue-verizon/JCQ6HHJ5QW'), $pro));
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://www.att.com/buy/phones/apple-iphone-17-pro-256gb-deep-blue.html'), $pro), 'the Pro itself');
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://www.currys.co.uk/products/apple-iphone-17-pro-256-gb-deep-blue-10290121.html'), $pro));
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://shop.test/p/iphone-17-pro-max-256gb'), $pro), 'the whole name, whatever follows it: not judged here');
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://www.apple.com/shop/buy-iphone/carrier-offers'), $pro), 'no run of the line');
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://shop.test/item/93847'), $pro), 'an id names no model');
        $this->assertSame('iphone 17', ItemQualifiers::otherModel('Apple iPhone 17 256GB Lavender | Shop', $pro), 'a page title');
        $this->assertSame('pixel', ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://shop.test/pixel-8-pro-128gb'), ['name' => 'Pixel 9', 'qualifiers' => []]));
        // A kind, not one model: the line is the qualifiers' values, or a missing word is one.
        $tv = ['name' => '65-inch OLED TV', 'qualifiers' => ['screen_size' => '65 inches', 'display_technology' => 'OLED']];
        $this->assertNull(ItemQualifiers::otherModel(ItemQualifiers::linkWords('https://shop.test/lg-65-inch-oled-c4'), $tv));
        $this->assertNull(ItemQualifiers::otherModel('Galaxy S25', ['name' => 'Galaxy S25 Ultra', 'qualifiers' => ['edition' => 'Ultra']]));
        $this->assertNull(ItemQualifiers::otherModel('iphone 16', ['name' => 'iPhone', 'qualifiers' => []]), 'one word tells nothing');
        $this->assertSame('', ItemQualifiers::linkWords('not a link'));
        $this->assertSame('Nova 7 256GB Midnight | Shop C', ItemQualifiers::pageTitle("# Nova 7 256GB Midnight | Shop C\n\nbody"));
        $this->assertSame('A & B', ItemQualifiers::pageTitle('<html><head><title>A &amp; B</title></head></html>'));
        $this->assertSame('', ItemQualifiers::pageTitle("Menu\nNova 7 Pro"), 'a first line is no title');
    }
}

