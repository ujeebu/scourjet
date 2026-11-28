<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityIndex;
use App\Lib\Harvester\Entity\EntityKeys;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

/**
 * A one-word name (a brand, a product) read twice: from one article that names it in its summary
 * and in its own section, from the same article under a page parameter it ignores, or from two
 * listings of one site. The very same name on the site whose domain is that name or that no other
 * name carries, or on the same card link to its own page (one link's parameters a part of the
 * other's), is one entity; anything short of that keeps the thin-name rule.
 * Fixtures are made up.
 */
final class SameNameOwnSiteTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'tool_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'required' => false],
        ['name' => 'description', 'type' => 'string', 'role' => 'value', 'required' => false],
    ];

    private const PLACED = [
        ['name' => 'shop_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'required' => false],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'required' => false],
        ['name' => 'city', 'type' => 'string', 'role' => 'locality', 'required' => false],
    ];

    private static function row(string $id, array $fields, string $url, ?string $detail = null): DatasetRow
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $seen = ['host' => $host, 'url' => $url, 'at' => '2026-11-10T09:00:00Z'] + ($detail !== null ? ['detail_url' => $detail] : []);
        $sources = [];
        foreach ($fields as $f => $v) {
            if ($v !== '') { $sources[$f] = [['value' => $v, 'host' => $host, 'url' => $url, 'at' => $seen['at']]]; }
        }
        return new DatasetRow($id, 'd1', 1, $fields, ['source' => 'extract', 'host' => $host, 'url' => $url] + ($detail !== null ? ['detail_url' => $detail] : []), [], 60, 'pending', null,
            'raw:' . $id, $sources, [$seen]);
    }

    /** @param list<DatasetRow> $rows */
    private static function index(array $rows, array $schema = self::SCHEMA): EntityIndex
    {
        return EntityIndex::fromRows($rows, $schema, null);
    }

    private static function match(EntityIndex $index, array $fields, string $url, ?string $detail = null): MatchResult
    {
        return $index->match($fields, [['url' => $url] + ($detail !== null ? ['detail_url' => $detail] : [])]);
    }

    public function test_the_same_one_word_name_on_the_site_named_after_it_is_one_entity(): void
    {
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://www.quillpad.dev/', 'description' => 'Hosted crawler API.'], 'https://reviews-a.test/best-tools')]);
        // The article's own section names it again, in other words.
        $m = self::match($index, ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev', 'description' => 'Best hosted tool, free tier.'], 'https://reviews-a.test/best-tools');
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        $this->assertSame('website', $m->via);
        // Case and a subdomain of its site aside.
        $index = self::index([self::row('r1', ['tool_name' => 'Crawlkit4AI', 'website' => 'https://docs.crawlkit4ai.org'], 'https://reviews-a.test/best-tools')]);
        $this->assertSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'crawlkit4ai', 'website' => 'https://docs.crawlkit4ai.org/'], 'https://reviews-b.test/top')->kind);
    }

    public function test_a_shared_site_another_name_carries_keeps_the_thin_name_rule(): void
    {
        // A hub hosting several tools' pages, a site merely carrying a word of the name: another tool is seen on it too.
        foreach (['https://tools-hub.example/quillpad', 'https://quillpad-tools.example'] as $site) {
            $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => $site], 'https://reviews-a.test/best-tools'),
                self::row('r2', ['tool_name' => 'Gridscope', 'website' => $site . '/gridscope'], 'https://reviews-a.test/best-tools')]);
            $m = self::match($index, ['tool_name' => 'Quillpad', 'website' => $site, 'description' => 'Another write-up.'], 'https://reviews-b.test/top');
            $this->assertSame(MatchResult::SEPARATE, $m->kind, $site);
            $this->assertSame('website', $m->notes()['shared_key'][0]['key']);
        }
    }

    public function test_a_site_no_other_name_carries_is_the_names_own(): void
    {
        // A brand's site not named after it (an abbreviation, its parent's after an acquisition): only it is seen on it.
        foreach (['https://www.nq-data.example/', 'https://parentco.example', 'https://quillpad-tools.example'] as $site) {
            $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => $site, 'description' => 'Consumer intelligence.'], 'https://dir-a.test/list')]);
            $m = self::match($index, ['tool_name' => 'Quillpad', 'website' => $site, 'description' => 'Leading platform.'], 'https://dir-a.test/list');
            $this->assertSame(MatchResult::MERGE, $m->kind, $site);
            $this->assertSame('website', $m->via, $site);
        }
        // Still never across a place, a variant word, or another name.
        $index = self::index([self::row('r1', ['shop_name' => 'Brewlane', 'website' => 'https://brew-group.example', 'city' => 'Leeds'], 'https://dir-a.test/cafes')], self::PLACED);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['shop_name' => 'Brewlane', 'website' => 'https://brew-group.example', 'city' => 'York'], 'https://dir-b.test/cafes')->kind);
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://parentco.example'], 'https://dir-a.test/list')]);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'Quillpad Pro', 'website' => 'https://parentco.example'], 'https://dir-a.test/list')->kind);
    }

    public function test_a_name_written_fuller_on_one_side_or_titled_names_stay_apart(): void
    {
        // A product of the brand is not the brand.
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev'], 'https://reviews-a.test/best-tools')]);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'Quillpad Store', 'website' => 'https://quillpad.dev'], 'https://reviews-b.test/top')->kind);
        // Two people may both be written so on their practice's site.
        $schema = [['name' => 'dentist', 'type' => 'string', 'role' => 'identity', 'required' => true], ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'required' => false]];
        $index = self::index([self::row('r1', ['dentist' => 'Dr Halvani', 'website' => 'https://drhalvani.example'], 'https://dir-a.test/dentists')], $schema);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['dentist' => 'Dr. Halvani', 'website' => 'https://drhalvani.example'], 'https://dir-b.test/list')->kind);
    }

    public function test_the_same_name_on_its_site_in_two_places_or_on_two_lines_stays_apart(): void
    {
        // Two branches of one brand: the places they name differ, or their phones do.
        $index = self::index([self::row('r1', ['shop_name' => 'Brewlane', 'website' => 'https://brewlane.example', 'phone' => '+44 20 7946 0001', 'city' => 'Leeds'], 'https://dir-a.test/cafes')], self::PLACED);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['shop_name' => 'Brewlane', 'website' => 'https://brewlane.example', 'city' => 'York'], 'https://dir-b.test/cafes')->kind);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['shop_name' => 'Brewlane', 'website' => 'https://brewlane.example', 'phone' => '+44 20 7946 0999'], 'https://dir-b.test/cafes')->kind);
        // The same place, or none on one side: one entity.
        $this->assertSame(MatchResult::MERGE, self::match($index, ['shop_name' => 'Brewlane', 'website' => 'https://brewlane.example', 'city' => 'Leeds'], 'https://dir-b.test/cafes')->kind);
    }

    public function test_a_word_two_hosts_urls_carry_is_no_place_against_its_own_site(): void
    {
        // Find duplicates knows the whole dataset: "blog" and "software" are path words of two
        // hosts' urls (weak place hints for a name alone), no places that tell one tool apart.
        $rows = [
            self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev', 'description' => 'Hosted API.'], 'https://reviews-a.test/blog/best-apis'),
            self::row('r2', ['tool_name' => 'Gridscope', 'website' => 'https://gridscope.net'], 'https://catalog.test/blog/top'),
            self::row('r3', ['tool_name' => 'Lumenparse', 'website' => 'https://lumenparse.com'], 'https://reviews-a.test/software/list'),
            self::row('r4', ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev', 'description' => 'A scraping API.'], 'https://catalog.test/software/compare/'),
        ];
        $index = EntityIndex::emptyFor($rows, self::SCHEMA, null);
        foreach (array_slice($rows, 0, 3) as $r) { $index->addRow($r); }
        $m = $index->match($rows[3]->fields, $rows[3]->sources, $rows[3]->fieldSources);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        // A place both name, and they differ, still does (EntityKeys::placesConflict).
        $a = new EntityKeys([], ['quillpad'], ['leeds']);
        $this->assertTrue($a->placesConflict(new EntityKeys([], ['quillpad'], ['york'])));
        $this->assertFalse($a->placesConflict(new EntityKeys([], ['quillpad'], [], [], [], [], [], [], [], [], false, [], ['blog'])));
    }

    public function test_a_shared_phone_alone_still_needs_a_second_signal(): void
    {
        // (Identical values all through would be the exact path: nothing tells such listings apart.)
        $index = self::index([self::row('r1', ['shop_name' => 'Brewlane', 'phone' => '+44 20 7946 0001', 'website' => 'https://brewlane.example'], 'https://dir-a.test/cafes')], self::PLACED);
        $this->assertSame(MatchResult::SEPARATE, self::match($index, ['shop_name' => 'Brewlane', 'phone' => '+44 20 7946 0001'], 'https://dir-b.test/cafes')->kind);
    }

    public function test_the_domain_is_the_name_written_together(): void
    {
        $keys = static fn(string $name): EntityKeys => EntityKeys::of(['tool_name' => $name], self::SCHEMA, new Normalizer());
        $this->assertTrue($keys('Bright Plume')->nameIsDomainOf('brightplume.com'));
        $this->assertTrue($keys('Quill.io')->nameIsDomainOf('quill.io'));          // a last word repeating the domain's ending
        $this->assertTrue($keys('Quillpad')->nameIsDomainOf('quillpad.co.uk'));    // a two-part public suffix
        $this->assertTrue($keys('Quillpad')->nameIsDomainOf('app.quillpad.dev'));
        $this->assertFalse($keys('Quillpad')->nameIsDomainOf('quillpadhq.dev'));
        $this->assertFalse($keys('Quill')->nameIsDomainOf('quillpad.dev'));
        $this->assertFalse($keys('Quillpad')->nameIsDomainOf('github.com'));
    }

    public function test_the_same_name_on_the_same_card_link_is_one_entity_without_any_key(): void
    {
        // One site's two listings link the entry's profile on that site; the second gives no website.
        $profile = 'https://catalog.test/software/product/Quillpad/';
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev'], 'https://catalog.test/compare/Quillpad-vs-Other/', $profile)]);
        $m = self::match($index, ['tool_name' => 'Quillpad', 'description' => 'Scraping API.'], 'https://catalog.test/software/data-extraction/?page=2', 'https://catalog.test/software/product/Quillpad');
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('r1', $m->rowId);
        $this->assertSame(EntityResolver::CARD, $m->via);
        // A repository linked from an article's summary and its own section.
        $repo = 'https://code-host.test/someone/autoscrape';
        $index = self::index([self::row('r1', ['tool_name' => 'AutoScrape'], 'https://reviews-a.test/best-tools', $repo)]);
        $this->assertSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'AutoScrape', 'description' => 'Open source.'], 'https://reviews-a.test/best-tools', $repo)->kind);
    }

    public function test_a_card_link_joins_nothing_but_the_same_name_and_never_against_a_conflict(): void
    {
        $page = 'https://dir-a.test/practice/atlas-12';
        // Two people on their practice's page.
        $index = self::index([self::row('r1', ['tool_name' => 'Karim Benali'], 'https://dir-a.test/list', $page)]);
        $this->assertSame(MatchResult::NEW, self::match($index, ['tool_name' => 'Sara Haddad'], 'https://dir-a.test/list', $page)->kind);
        // The same name on another card link, or on the same one with another website.
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'website' => 'https://quillpad.dev'], 'https://dir-a.test/list', $page)]);
        $this->assertSame(MatchResult::NEW, self::match($index, ['tool_name' => 'Quillpad'], 'https://dir-a.test/list', 'https://dir-a.test/practice/other-13')->kind);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'Quillpad', 'website' => 'https://quillpad-other.example'], 'https://dir-a.test/list', $page)->kind);
    }

    public function test_two_profiles_of_one_name_on_a_hub_sites_deep_pages_stay_apart(): void
    {
        // Two different "Atlas" listed on one hub: each website is a page below the hub's home, never the name's own site.
        $index = self::index([self::row('r1', ['tool_name' => 'Atlas', 'website' => 'https://hub.example/profiles/atlas-maps', 'description' => 'Map tiles.'], 'https://dir-a.test/list')]);
        $m = self::match($index, ['tool_name' => 'Atlas', 'website' => 'https://hub.example/profiles/atlas-hr', 'description' => 'HR software.'], 'https://dir-b.test/list');
        $this->assertNotSame(MatchResult::MERGE, $m->kind);
        // One home page and one deep page: not the name's own either.
        $index = self::index([self::row('r1', ['tool_name' => 'Atlas', 'website' => 'https://hub.example/'], 'https://dir-a.test/list')]);
        $this->assertNotSame(MatchResult::MERGE, self::match($index, ['tool_name' => 'Atlas', 'website' => 'https://hub.example/profiles/atlas-hr'], 'https://dir-b.test/list')->kind);
    }

    public function test_two_links_of_one_page_one_with_a_parameter_more_are_one_card(): void
    {
        // A listing read twice in overlapping parts: its second part adds where the card sat to the same link.
        $card = 'https://app.dir-a.test/profile?v=1&f=domain%3Aquillpad.example&tab=results';
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'description' => 'Consumer intelligence company.'], 'https://dir-a.test/list', $card)]);
        $m = self::match($index, ['tool_name' => 'Quillpad', 'description' => 'Leading platform.'], 'https://dir-a.test/list', $card . '&rb_page=list-us');
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame(EntityResolver::CARD, $m->via);
        // Another value of one of its parameters is another page: two entries.
        $this->assertSame(MatchResult::NEW, self::match($index, ['tool_name' => 'Quillpad'], 'https://dir-a.test/list',
            'https://app.dir-a.test/profile?v=1&f=domain%3Aother.example&tab=results')->kind);
        $this->assertTrue(EntityResolver::cardsAgree('dir-a.test/p?id=7', 'dir-a.test/p?id=7&ref=list'));
        $this->assertTrue(EntityResolver::cardsAgree('dir-a.test/p?ref=list&id=7', 'dir-a.test/p?id=7'));
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/p?id=7', 'dir-a.test/p?id=8'));
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/p?id=7&a=1', 'dir-a.test/p?id=7&b=2'));
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/p?id=7', 'dir-a.test/q?id=7'));
        // A link with no parameters is the path's own page: a list, a digest's first page.
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/jobs', 'dir-a.test/jobs?id=5'));
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/jobs?id=5', 'dir-a.test/jobs?id=6'));
        $this->assertFalse(EntityResolver::cardsAgree('dir-a.test/digest', 'dir-a.test/digest?page=2'));
        $this->assertTrue(EntityResolver::cardsAgree('dir-a.test/digest', 'dir-a.test/digest'));
    }

    public function test_a_link_back_to_the_listing_or_its_site_is_no_card(): void
    {
        $this->assertSame([], EntityIndex::cardLinks([['url' => 'https://dir-a.test/list', 'detail_url' => 'https://dir-a.test/list/']]));
        $this->assertSame([], EntityIndex::cardLinks([['url' => 'https://dir-a.test/list', 'detail_url' => 'https://dir-a.test/']]));
        $this->assertSame(['https://quillpad.dev/'], EntityIndex::cardLinks([['url' => 'https://dir-a.test/list', 'detail_url' => 'https://quillpad.dev/']]));
        // So the same name on a page's link back to the site is not joined by it.
        $index = self::index([self::row('r1', ['tool_name' => 'Quillpad', 'description' => 'Scraping API.'], 'https://dir-a.test/list', 'https://dir-a.test/')]);
        $this->assertSame(MatchResult::NEW, self::match($index, ['tool_name' => 'Quillpad', 'description' => 'Crawler.'], 'https://dir-a.test/other', 'https://dir-a.test/')->kind);
    }
}
