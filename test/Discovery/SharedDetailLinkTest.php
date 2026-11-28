<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\CandidateRows;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Frontier\Cursor;
use PHPUnit\Framework\TestCase;

/**
 * A detail link several entries of one page share (the fragment aside) is no entry's own page. Battery run 1
 * (saas-free-plan-europe, search 9db4b3118c00b3a0): the reader gave each of the 25 companies of a Medium article its table
 * of contents' anchor ("https://medium.com/?source=post_page-----1ace4d55d2e1----#1022"), and the gap fill read Medium's home
 * page 25 times (125 credits, 149 characters each) for websites it never holds.
 */
final class SharedDetailLinkTest extends TestCase
{
    private const ANCHOR = 'https://medium.com/?source=post_page-----1ace4d55d2e1------------------------------------------';

    public function test_entries_sharing_one_link_but_their_fragment_keep_no_detail_link(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('Company', role: 'identity'), new Field('Country')]);
        $c = new Cursor(Cursor::LISTING, 'https://medium.com/@axeleo_capital/25-leading-saas-scale-up-to-watch-in-europe-1ace4d55d2e1', 'medium.com');
        [$datas] = $rows->entries([
            ['Company' => 'Adjust', 'Country' => 'Germany', '_detail_url' => self::ANCHOR . '#1022'],
            ['Company' => 'Beekeeper', 'Country' => 'Swiss', '_detail_url' => self::ANCHOR . '#2b7c'],
            ['Company' => 'ComplyAdvantage', 'Country' => 'UK', '_detail_url' => self::ANCHOR . '#409c'],
        ]);
        [$page] = $rows->pageRows($datas, $c, $c->value, 'q', 1, 'markdown-llm');
        foreach ($page as $r) {
            $this->assertArrayNotHasKey('detail_url', $r['provenance'], $r['data']['Company']);
        }
    }

    public function test_entries_linking_pages_of_their_own_keep_them_and_a_repeated_entry_keeps_its_own(): void
    {
        $rows = new CandidateRows(static function (): void {});
        $rows->useSchema([new Field('Company', role: 'identity'), new Field('Cheapest paid plan', 'price')]);
        $c = new Cursor(Cursor::LISTING, 'https://www.saasradar.fr/en/gdpr?page=15', 'www.saasradar.fr');
        [$datas] = $rows->entries([
            ['Company' => 'Stripe', '_detail_url' => 'https://www.saasradar.fr/en/stripe'],
            ['Company' => 'Shopify', 'Cheapest paid plan' => '$39', '_detail_url' => 'https://www.saasradar.fr/en/shopify'],
            ['Company' => 'Shopify', '_detail_url' => 'https://www.saasradar.fr/en/shopify#plans'],
        ]);
        [$page] = $rows->pageRows($datas, $c, $c->value, 'q', 1, 'html-llm');
        $this->assertSame('https://www.saasradar.fr/en/stripe', $page[0]['provenance']['detail_url'] ?? null);
        $this->assertSame('https://www.saasradar.fr/en/shopify', $page[1]['provenance']['detail_url'] ?? null);
        $this->assertSame('https://www.saasradar.fr/en/shopify#plans', $page[2]['provenance']['detail_url'] ?? null, 'one entry, shown twice');
    }
}
