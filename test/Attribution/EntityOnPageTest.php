<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{EntityOnPage, PageLayout};
use PHPUnit\Framework\TestCase;

/** A page read for one entity names it, however its name is written there. Made-up pages. */
final class EntityOnPageTest extends TestCase
{
    private const TYPES = ['phone' => 'phone'];

    public function test_a_one_word_name_the_page_repeats_all_over_is_named_there(): void
    {
        $body = str_repeat('<p>Acmescrape makes scraping easy. Acmescrape handles proxies.</p>', 12);
        $page = PageLayout::of("<html><body><main>$body</main></body></html>", 'https://www.reviews.example/acmescrape');
        $this->assertSame([], EntityOnPage::check($page, 'Acmescrape', ['price' => '49 USD'], self::TYPES));
    }

    public function test_a_products_model_code_is_named_in_a_longer_sku_or_title(): void
    {
        $page = PageLayout::of('<html><head><title>Téléviseur 65 pouces OLED evo C3 | Shop</title></head><body><main><h1>Téléviseur OLED evo 65"</h1>'
            . '<p>Référence : OLED65C3PSA</p><p>Marque : LG</p></main></body></html>', 'https://www.shop.example/tv/123');
        $this->assertSame([], EntityOnPage::check($page, 'LG OLED65C3', ['price' => '19 990 MAD'], self::TYPES));
    }

    public function test_a_page_about_someone_else_names_nothing_of_the_entity(): void
    {
        $page = PageLayout::of('<html><body><main><h1>Bob Stone Studio</h1><p>Call 020 7946 0958</p></main></body></html>', 'https://www.dir.example/p/1');
        $this->assertSame(['phone' => EntityOnPage::NOT_ON_PAGE], EntityOnPage::check($page, 'Ann Lee Dental', ['phone' => '+442079460958'], self::TYPES));
    }
}
