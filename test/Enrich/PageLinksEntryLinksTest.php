<?php
namespace App\Test\Enrich;

use App\Lib\Harvester\Enrich\PageLinks;
use PHPUnit\Framework\TestCase;

/**
 * Entry-like links on a listing page: links to other pages on its own host that repeat in one
 * section of the site, outside the page's header, menus and footer. Fixtures are fictional,
 * shaped like the directory pages a search read.
 */
final class PageLinksEntryLinksTest extends TestCase
{
    private const URL = 'https://dir.example/pros/dentist/city?p=2';

    public function test_entries_linking_their_own_pages_are_counted_once_each(): void
    {
        $html = '<html><body><header><a href="/">Home</a><a href="/login-user">Log in</a></header>'
            . '<main><ul>'
            . '<li><a href="/firm/Alpha-Office-dentist/5001"><img src="a.png"></a><a href="/firm/Alpha-Office-dentist/5001">Alpha Office</a></li>'
            . '<li><a href="/firm/Beta-Practice-dentist/5002">Beta Practice</a></li>'
            . '<li><a href="/firm/Gamma-Care/5003">Gamma Care</a></li>'
            . '</ul><a href="/pros/dentist/city?p=1">1</a><a href="/pros/dentist/city?p=3">3</a>'
            . '<a href="/pros/dentist/other-city">Other city</a></main>'
            . '<footer><a href="/contact">Contact</a><a href="/legal">Legal</a></footer></body></html>';

        $this->assertSame(3, PageLinks::entryLinks($html, self::URL));
    }

    public function test_navigation_root_pages_ancestors_and_pagination_are_not_entry_links(): void
    {
        $html = '<html><body><nav><a href="/firm/x/1">X</a><a href="/firm/y/2">Y</a><a href="/firm/z/3">Z</a></nav>'
            . '<div role="navigation"><a href="/firm/w/4">W</a><a href="/firm/v/5">V</a></div>'
            . '<main><a href="/">Home</a><a href="/pros">Pros</a><a href="/pros/dentist">Dentists</a>'
            . '<a href="/about">About</a><a href="/help">Help</a><a href="/blog">Blog</a>'
            . '<a href="/pros/dentist/city?p=1">1</a><a href="/pros/dentist/city?p=3#top">3</a>'
            . '<a href="https://other.example/firm/a/1">Elsewhere</a></main></body></html>';

        $this->assertSame(1, PageLinks::entryLinks($html, self::URL), 'root pages count one each');
    }

    public function test_markdown_entry_links_count_too(): void
    {
        $md = "# Dentists\n- [Alpha](https://dir.example/firm/alpha/1)\n- [Beta](https://dir.example/firm/beta/2)\n[About](https://dir.example/about)";

        $this->assertSame(2, PageLinks::entryLinks($md, self::URL));
        $this->assertSame(0, PageLinks::entryLinks("# Dentists\n- Alpha\n- Beta", self::URL));
    }

    public function test_pages_of_the_listing_numbered_in_the_path_are_pagination(): void
    {
        $url = 'https://dir.example/list/17';
        $html = '<main><a href="/list/1">1</a><a href="/list/16">16</a><a href="/list/18">18</a><a href="/list/19">19</a><a href="/list/40">Last</a>'
            . '<ul><li><a href="/firm/alpha/1">Alpha</a></li><li><a href="/firm/beta/2">Beta</a></li></ul></main>';

        $this->assertSame(2, PageLinks::entryLinks($html, $url));
    }

    public function test_an_entry_card_header_keeps_its_link_and_the_page_header_does_not(): void
    {
        $card = static fn(string $slug, int $id): string => '<article class="card"><header><h2><a href="/firm/' . $slug . '/' . $id . '">' . $slug . '</a></h2></header><p>Details</p></article>';
        $html = '<body><header class="site"><a href="/firm/featured/9">Featured</a><a href="/firm/promo/8">Promo</a><a href="/firm/ad/7">Ad</a><a href="/firm/top/6">Top</a></header>'
            . '<main>' . $card('alpha', 1) . $card('beta', 2) . $card('gamma', 3) . '</main>'
            . '<div role="contentinfo"><a href="/firm/x/5">X</a></div><footer><a href="/firm/y/4">Y</a></footer></body>';

        $this->assertSame(3, PageLinks::entryLinks($html, self::URL));
    }

    public function test_entries_numbered_like_pages_are_kept_unless_they_are_pagination(): void
    {
        // A listing whose entries are /category/<id>: far-apart numbers are no pagination.
        $html = '<main><a href="/category/101">A</a><a href="/category/205">B</a><a href="/category/318">C</a></main>';
        $this->assertSame(3, PageLinks::entryLinks($html, 'https://dir.example/category'));

        // After a pagination word every number is a page; without one, only the run around the page's own.
        $paged = '<main><a href="/list/page/1">1</a><a href="/list/page/16">16</a><a href="/list/page/18">18</a><a href="/list/page/40">40</a>'
            . '<a href="/firm/a/1">A</a><a href="/firm/b/2">B</a></main>';
        $this->assertSame(2, PageLinks::entryLinks($paged, 'https://dir.example/list/page/17'));
    }
}
