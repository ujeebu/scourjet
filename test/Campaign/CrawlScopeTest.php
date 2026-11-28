<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\CrawlScope;
use App\Test\Eval\CrawlCases\CrawlCases;
use PHPUnit\Framework\TestCase;

/**
 * The crawl tool's address patterns and shapes (Campaign\CrawlScope), held to the crawl API's own
 * matching as Ujeebu's integration note and its addenda state it (CrawlCases::matches, written apart
 * from the engine): a pattern without a wildcard is exact, `*` stays in one segment, `**` covers any
 * depth, `?` decides whether the query counts. The addresses are of made-up hosts in the shapes the
 * crawl test set's sites write (test/regression/crawl-cases.json): no rule names a host or a word.
 */
final class CrawlScopeTest extends TestCase
{
    public function test_the_api_s_matching_as_the_note_states_it(): void
    {
        $this->assertTrue(CrawlCases::matches('/guides/', 'https://x.test/guides/'));
        $this->assertFalse(CrawlCases::matches('/guides/', 'https://x.test/guides'), 'no wildcard: that exact path');
        $this->assertFalse(CrawlCases::matches('/guides/', 'https://x.test/guides/intro'));
        $this->assertTrue(CrawlCases::matches('/guides/', 'https://x.test/guides/?page=2'), 'no "?": the query is ignored');
        $this->assertTrue(CrawlCases::matches('/guides/*', 'https://x.test/guides/intro'));
        $this->assertFalse(CrawlCases::matches('/guides/*', 'https://x.test/guides/intro/more'), '"*" stays in one segment');
        $this->assertFalse(CrawlCases::matches('/jobs/*/*', 'https://x.test/jobs/12/dev/'), 'a trailing slash is one more segment');
        $this->assertTrue(CrawlCases::matches('/guides/**', 'https://x.test/guides'), '"**" covers the section itself');
        $this->assertTrue(CrawlCases::matches('/guides/**', 'https://x.test/guides/a/b/c'));
        $this->assertTrue(CrawlCases::matches('/list/page-*.html', 'https://x.test/list/page-12.html'), '"*" as part of a segment (quoted live)');
        $this->assertTrue(CrawlCases::matches('/list?page=*', 'https://x.test/list?page=3'), 'with "?": path and query');
        $this->assertFalse(CrawlCases::matches('/list?page=*', 'https://x.test/list'));
        $this->assertFalse(CrawlCases::matches('/list?page=*', 'https://x.test/list?sort=name'));
        $this->assertFalse(CrawlCases::matches('/Jobs/*', 'https://x.test/jobs/1'), 'case-sensitive');
    }

    public function test_a_detail_page_s_pattern_keeps_its_trailing_slash_and_its_letter_case(): void
    {
        // As a careers site writes its job pages: PageLayout's key (/en/jobs/{id}/{slug}) dropped the slash and matched none.
        $job = 'https://careers.example.test/en/jobs/744000162031420/business-ai-platform-architect-integration-fmd/';
        $this->assertSame('/en/jobs/*/*/', CrawlScope::detail($job));
        $this->assertTrue(CrawlCases::matches('/en/jobs/*/*/', 'https://careers.example.test/en/jobs/744000161769663/solution-advisor-expert/'));
        $this->assertFalse(CrawlCases::matches('/en/jobs/*/*', $job), 'the pattern without its slash, as built before, matches no job page');
        $this->assertSame('/plugins/*/', CrawlScope::detail('https://dir.example.test/plugins/woocommerce-paypal-payments/'));
        $this->assertSame('/catalogue/*/index.html', CrawlScope::detail('https://shop.example.test/catalogue/a-light-in-the-attic_1000/index.html'));
        $this->assertSame('/Members/*', CrawlScope::detail('https://club.example.test/Members/ab282151-72d7-f011-8543-000d3a66b6cb'), 'as written: the API matches case');
        $this->assertSame('/p/*/*/*', CrawlScope::detail('https://shop.example.test/p/ekiden-one-men-s-shoes-grey/9713/c248c227m8351755'));
        $this->assertSame('/item.php?lang=en&id=*', CrawlScope::detail('https://old.example.test/item.php?lang=en&id=123&ref=home'), 'an entity named by the query');
        $this->assertNull(CrawlScope::detail('https://old.example.test/about'), 'an address that names no entity: no layout to list');
    }

    public function test_a_walk_s_pattern_is_the_number_that_varies_between_the_pages_it_followed_whatever_its_form(): void
    {
        $forms = [
            // listing, its page n, its next page (the walk's cap), the pattern
            ['https://shop.example.test/catalogue/category/books_1/index.html', 'https://shop.example.test/catalogue/category/books_1/page-%d.html', '/catalogue/category/books_1/page-*.html'],
            ['https://dir.example.test/registrars', 'https://dir.example.test/registrars?page=%d', '/registrars?page=*'],
            ['https://dir.example.test/plugins/tags/shop/', 'https://dir.example.test/plugins/tags/shop/page/%d/', '/plugins/tags/shop/page/*/'],
            ['https://dir.example.test/list/', 'https://dir.example.test/list/p/%d/', '/list/p/*/'],
            ['https://dir.example.test/search?q=php', 'https://dir.example.test/search?q=php&start=%d', '/search?q=php&start=*'],
        ];
        foreach ($forms as [$listing, $form, $pattern]) {
            $followed = [$listing];
            for ($n = 2; $n <= 10; $n++) { $followed[] = sprintf($form, $n * (str_contains($form, 'start=') ? 10 : 1)); }
            $next = sprintf($form, 11 * (str_contains($form, 'start=') ? 10 : 1));
            $this->assertSame([[$pattern], true], CrawlScope::walk($listing, [$next], $followed), $form);
            $this->assertTrue(CrawlCases::matches($pattern, sprintf($form, 37 * (str_contains($form, 'start=') ? 10 : 1))), "$pattern covers a later page");
            $this->assertFalse(CrawlCases::matches($pattern, $listing), "$pattern leaves page 1 (read already)");
        }
        // Two numbers in the address: only the one that varies between the pages followed is the page's.
        $l = 'https://shop.example.test/sports/running-shoes';
        $followed = [$l];
        for ($k = 2; $k <= 10; $k++) { $followed[] = $l . '?from=' . (40 * ($k - 1)) . '&size=40'; }
        $this->assertSame([['/sports/running-shoes?from=*&size=40'], true], CrawlScope::walk($l, [$l . '?from=400&size=40'], $followed));
        $this->assertFalse(CrawlCases::matches('/catalogue/category/books_1/page-*.html', 'https://shop.example.test/catalogue/a-light-in-the-attic_1000/index.html'), 'no detail page');
    }

    public function test_with_no_page_followed_the_number_that_sets_the_next_page_apart_from_the_listing_tells(): void
    {
        $this->assertSame([['/catalogue/category/books_1/page-*.html'], true],
            CrawlScope::walk('https://shop.example.test/catalogue/category/books_1/index.html', ['https://shop.example.test/catalogue/category/books_1/page-11.html'], []));
        $this->assertSame([['/plugins/tags/shop/page/*/'], true], CrawlScope::walk('https://d.example.test/plugins/tags/shop/', ['https://d.example.test/plugins/tags/shop/page/11/'], []));
        $this->assertSame([['/firms/lyon?page=*'], true], CrawlScope::walk('https://d.example.test/firms/lyon', ['https://d.example.test/firms/lyon?page=2', 'https://d.example.test/firms/lyon?page=3'], []));
        // Two numbers and no page followed to tell which is the page's: the page itself, exactly.
        $this->assertSame([['/sports/running-shoes?from=400&size=40'], false], CrawlScope::walk('https://shop.example.test/sports/running-shoes', ['https://shop.example.test/sports/running-shoes?from=400&size=40'], []));
    }

    public function test_a_link_is_another_page_of_the_listing_only_by_a_page_s_number(): void
    {
        $l = 'https://shop.example.test/catalogue/category/books_1/index.html';
        $this->assertTrue(CrawlScope::pageOf($l, 'https://shop.example.test/catalogue/category/books_1/page-2.html'));
        $this->assertFalse(CrawlScope::pageOf($l, 'https://shop.example.test/catalogue/category/books/travel_2/index.html'), 'another listing');
        $this->assertFalse(CrawlScope::pageOf($l, 'https://shop.example.test/catalogue/a-light-in-the-attic_1000/index.html'), 'a detail page');
        $d = 'https://dir.example.test/firms/lyon';
        $this->assertTrue(CrawlScope::pageOf($d, $d . '?page=2'));
        $this->assertTrue(CrawlScope::pageOf($d, $d . '/2'));
        $this->assertTrue(CrawlScope::pageOf($d, $d . '/page/3/'));
        $this->assertFalse(CrawlScope::pageOf($d, $d . '?sort=name'), 'the same listing sorted is no page of it');
        $this->assertFalse(CrawlScope::pageOf($d, $d . '/firm-23'), 'an entry');
        $this->assertFalse(CrawlScope::pageOf($d, $d . '/2027'), 'a year is no page');
        $this->assertFalse(CrawlScope::pageOf($d, 'https://other.example.test/firms/lyon?page=2'), 'another host');
        // The pages the walk followed decide: a link of their form in the page's number only.
        $followed = [$l];
        for ($n = 2; $n <= 4; $n++) { $followed[] = "https://shop.example.test/catalogue/category/books_1/page-$n.html"; }
        $this->assertTrue(CrawlScope::pageOf($l, 'https://shop.example.test/catalogue/category/books_1/page-12.html', $followed));
        $this->assertFalse(CrawlScope::pageOf($l, 'https://shop.example.test/catalogue/category/books_2/page-2.html', $followed), 'the same form, another listing\'s number');
        $this->assertFalse(CrawlScope::pageOf($d, $d . '?cat=15', [$d, $d . '?page=2', $d . '?page=3']), 'a form the walk did not follow');
    }

    public function test_a_sitemap_address_has_the_detail_pages_shape_by_its_segments_not_its_words(): void
    {
        $member = 'https://club.example.test/membership/members/ab282151-72d7-f011-8543-000d3a66b6cb';
        $this->assertTrue(CrawlScope::sameShape($member, 'https://www.club.example.test/membership/members/003138ad-be3b-ec11-b6e5-00224899db6e'), 'an id: what it says does not count');
        $this->assertTrue(CrawlScope::sameShape($member, 'https://club.example.test/membership/members/dbe5cafe-0001-f011-8543-000d3a66b6cb'), 'an id with letters in it');
        $this->assertFalse(CrawlScope::sameShape($member, 'https://club.example.test/membership/members'), 'the listing');
        $this->assertFalse(CrawlScope::sameShape($member, 'https://club.example.test/membership/join/ab282151-72d7'), 'another section');
        $ex = 'https://fair.example.test/exhibitors/digital-planet';
        $this->assertTrue(CrawlScope::sameShape($ex, 'https://fair.example.test/exhibitors/acme-mobile-networks'), 'a name');
        $this->assertFalse(CrawlScope::sameShape($ex, 'https://fair.example.test/exhibitors/pavilions'), 'a plain word names a section, not an entry');
        $s = 'https://fair.example.test/sessions/68327';
        $this->assertTrue(CrawlScope::sameShape($s, 'https://fair.example.test/sessions/70707'));
        $this->assertFalse(CrawlScope::sameShape($s, 'https://fair.example.test/sessions/live-stream-schedule'), 'a number where the page read has a number');
        $j = 'https://careers.example.test/en/jobs/744000162031420/architect-integration/';
        $this->assertTrue(CrawlScope::sameShape($j, 'https://careers.example.test/en/jobs/744000161769663/solution-advisor/'));
        $this->assertFalse(CrawlScope::sameShape($j, 'https://careers.example.test/en/jobs/744000161769663/solution-advisor'), 'its trailing slash is its shape');
        $this->assertFalse(CrawlScope::sameShape($s, 'https://other.example.test/sessions/70707'));
    }

    public function test_detail_pages_belong_to_a_listing_when_they_sit_right_under_it(): void
    {
        $this->assertTrue(CrawlScope::under('https://club.example.test/membership/members/ab282151-72d7', 'https://www.club.example.test/membership/members'));
        $this->assertTrue(CrawlScope::under('https://careers.example.test/en/jobs/744000162031420/architect/', 'https://careers.example.test/en/jobs/'));
        $this->assertTrue(CrawlScope::under('https://fair.example.test/sessions/68327', 'https://fair.example.test/sessions?day=2'));
        $this->assertFalse(CrawlScope::under('https://shop.example.test/p/ekiden-shoes/9713/c248', 'https://shop.example.test/sports/running/mens-running-shoes'), 'a shop\'s product pages are not one category\'s');
        $this->assertFalse(CrawlScope::under('https://store.example.test/klaviyo-email-marketing', 'https://store.example.test/'), 'the site\'s root is no listing of its pages');
        $this->assertFalse(CrawlScope::under('https://dir.example.test/plugins/woo-payments/', 'https://dir.example.test/plugins/tags/woo/'), 'a tag is a part of the plugins');
    }
}
