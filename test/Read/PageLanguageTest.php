<?php
namespace Test\Read;

use App\Lib\Harvester\Read\PageLanguage;
use PHPUnit\Framework\TestCase;

/**
 * A page's language and its own versions, read only from what the page and its address declare
 * (Read\PageLanguage). Pages are made up, in the shape of a blog that serves each article under a
 * language segment and declares its versions with hreflang links.
 */
final class PageLanguageTest extends TestCase
{
    private const ES = 'https://vendor-a.test/es/blog/best-reseller-programs/';

    private const HTML = '<!doctype html><html dir="ltr" lang="es-ES"><head><title>Programas</title>'
        . '<link rel="canonical" href="https://vendor-a.test/es/blog/best-reseller-programs/">'
        . '<link rel="alternate" hreflang="es" href="https://vendor-a.test/es/blog/best-reseller-programs/">'
        . '<link rel="alternate" hreflang="en-US" href="https://vendor-a.test/us/blog/best-reseller-programs/">'
        . '<link hreflang="en" rel="alternate" href="/blog/best-reseller-programs/">'
        . '<link rel="alternate" hreflang="x-default" href="/blog/best-reseller-programs/">'
        . '<link rel="alternate" type="application/rss+xml" href="/feed/">'
        . '</head><body>Programa de revendedores</body></html>';

    public function test_the_language_an_address_names_is_its_first_segment_when_it_is_a_language(): void
    {
        $this->assertSame('es', PageLanguage::ofAddress(self::ES));
        $this->assertSame('pt', PageLanguage::ofAddress('https://shop.test/pt-br/produtos/'));
        $this->assertSame('es', PageLanguage::ofAddress('https://shop.test/es_ES/blog'));
        // A country, a region in capitals, a word or a deeper segment is no language of the address.
        foreach (['https://shop.test/us/iphone', 'https://dev.test/EU/GB/London', 'https://shop.test/sp/item.html', 'https://shop.test/blog/es/',
            'https://shop.test/', 'https://shop.test/poi/123'] as $url) {
            $this->assertNull(PageLanguage::ofAddress($url), $url);
        }
        $this->assertSame('https://vendor-a.test/blog/best-reseller-programs/', PageLanguage::withoutAddressLanguage(self::ES));
        $this->assertSame('https://shop.test/?p=1', PageLanguage::withoutAddressLanguage('https://shop.test/de?p=1'));
        $this->assertNull(PageLanguage::withoutAddressLanguage('https://shop.test/us/iphone'));
    }

    public function test_the_language_and_the_versions_a_page_declares(): void
    {
        $this->assertSame('es', PageLanguage::ofHtml(self::HTML));
        $this->assertSame('de', PageLanguage::ofHtml('<html><head><meta http-equiv="Content-Language" content="de-DE, en"></head></html>'));
        $this->assertNull(PageLanguage::ofHtml('<html><head></head><body lang="fr"></body></html>'));
        $alternates = PageLanguage::alternates(self::HTML, self::ES);
        $this->assertSame([
            ['es', 'https://vendor-a.test/es/blog/best-reseller-programs/'],
            ['en-us', 'https://vendor-a.test/us/blog/best-reseller-programs/'],
            ['en', 'https://vendor-a.test/blog/best-reseller-programs/'],
        ], $alternates);
        // The search's first language with a version: that language exactly before one of its regions; never the page itself.
        $this->assertSame(['en', 'https://vendor-a.test/blog/best-reseller-programs/'], PageLanguage::pick($alternates, ['en'], self::ES));
        $this->assertSame(['en', 'https://vendor-a.test/us/blog/best-reseller-programs/'], PageLanguage::pick([$alternates[1]], ['en'], self::ES));
        $this->assertNull(PageLanguage::pick($alternates, ['es'], self::ES));
        $this->assertNull(PageLanguage::pick($alternates, ['fr'], self::ES));
    }

    public function test_the_recorded_spanish_page_of_the_production_search_declares_its_english_version(): void
    {
        \App\Test\Support\PrivateData::need('test/fixtures/pages');
        $url = 'https://dataimpulse.com/es/blog/best-proxy-reseller-programs/';
        $html = (string) file_get_contents(dirname(__DIR__) . '/fixtures/pages/dataimpulse-es-head.html');
        $this->assertSame('es', PageLanguage::ofAddress($url));
        $this->assertSame('es', PageLanguage::ofHtml($html));
        $this->assertSame(['en', 'https://dataimpulse.com/blog/best-proxy-reseller-programs/'], PageLanguage::pick(PageLanguage::alternates($html, $url), ['en'], $url));
        // A search in Japanese and English reads the Japanese one; in Spanish, the page itself.
        $this->assertSame(['ja', 'https://dataimpulse.com/ja-jp/blog/best-proxy-reseller-programs/'], PageLanguage::pick(PageLanguage::alternates($html, $url), ['ja', 'en'], $url));
        $this->assertNull(PageLanguage::pick(PageLanguage::alternates($html, $url), ['es'], $url));
    }

    public function test_a_search_s_languages(): void
    {
        $this->assertSame(['en', 'fr'], PageLanguage::ofSearch(['languages' => ['en', 'fr-FR'], 'request_language' => 'en']));
        $this->assertSame(['ja'], PageLanguage::ofSearch(['request_language' => 'ja']));
        $this->assertSame([], PageLanguage::ofSearch(['mode' => 'search']));
    }
}
