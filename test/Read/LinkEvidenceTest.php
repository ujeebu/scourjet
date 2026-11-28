<?php
namespace Test\Read;

use App\Lib\Harvester\Read\LinkEvidence;
use PHPUnit\Framework\TestCase;

/**
 * A link the reader gave for an entry is kept only when the page it read holds it. Made-up pages, modelled on the comparison
 * study's lead-site listing: 50 real entry links, and the reader gave others whose ids and hashes ran in sequence.
 */
final class LinkEvidenceTest extends TestCase
{
    private const PAGE = '<html><body><table>'
        . '<tr><td><a href="/app/prospector/38552678/b1f0c3a9e2d4">Centre Dentaire Atlas</a></td></tr>'
        . '<tr><td><a href="https://leads.test/app/prospector/38552679/77aa01be">Clinique Les Pins</a></td></tr>'
        . '<tr><td>Site: www.cabinet-atlas.test</td></tr>'
        . '<tr><td><a href="https://www.example-dental.test/">site</a></td></tr>'
        . '</table></body></html>';
    private const URL = 'https://leads.test/app/view-leads/13169020/';

    public function test_a_link_the_page_holds_is_kept_in_any_spelling(): void
    {
        $this->assertTrue(LinkEvidence::onPage('https://leads.test/app/prospector/38552678/b1f0c3a9e2d4', self::PAGE, self::URL), 'a relative anchor resolved');
        $this->assertTrue(LinkEvidence::onPage('http://www.leads.test/app/prospector/38552679/77aa01be/', self::PAGE, self::URL), 'scheme, www and trailing slash aside');
        $this->assertTrue(LinkEvidence::onPage(self::URL, self::PAGE, self::URL), 'the page itself');
        $this->assertTrue(LinkEvidence::onPage('https://cabinet-atlas.test', self::PAGE, self::URL, true), 'a site the page writes as text');
        $this->assertTrue(LinkEvidence::onPage('https://example-dental.test/contact', self::PAGE, self::URL, true), 'a site compared by its host');
    }

    public function test_a_link_the_page_does_not_hold_is_not(): void
    {
        $this->assertFalse(LinkEvidence::onPage('https://leads.test/app/prospector/42551031/9bb6ed3e1a73e1f1f0d9e0c0d8e8f8f8', self::PAGE, self::URL), 'an invented entry link');
        $this->assertFalse(LinkEvidence::onPage('https://leads.test/app/prospector/38552678/b1f0c3a9e2d5', self::PAGE, self::URL), 'one character off');
        $this->assertFalse(LinkEvidence::onPage('https://www.clinique-les-pins.test', self::PAGE, self::URL, true), 'a website the page never names');
        $this->assertFalse(LinkEvidence::onPage('https://example-dental.test/contact', self::PAGE, self::URL), 'a page of a linked site is not the link');
    }

    public function test_markdown_pages_and_no_page_at_all(): void
    {
        $md = "## Centre Dentaire Atlas\n[See the profile](https://dir.test/profile/atlas)\n";
        $this->assertTrue(LinkEvidence::onPage('https://dir.test/profile/atlas', $md, 'https://dir.test/list'));
        $this->assertFalse(LinkEvidence::onPage('https://dir.test/profile/atlas-2', $md, 'https://dir.test/list'));
        $this->assertTrue(LinkEvidence::onPage('https://dir.test/anything', '', 'https://dir.test/list'), 'no page text: not this check\'s to judge (a search result)');
    }
}
