<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\SiteContacts;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/** A host's own contact is remembered for later searches only once confirmed, for a month, and unlearned when an entry's block shows it. */
final class SiteContactsTest extends TestCase
{
    public function test_a_contact_seen_on_one_page_is_not_remembered_two_pages_or_the_sites_own_data_are(): void
    {
        $k = new HostKnowledge();
        $one = new SiteContacts($k);
        $one->noteSiteContact('www.dir.example', 'phone', '+18005550199', 'https://www.dir.example/a');
        $this->assertTrue($one->isSiteContact('dir.example', 'phone', '+1 800 555 0199'), 'this pass knows it');
        $this->assertFalse((new SiteContacts($k))->isSiteContact('dir.example', 'phone', '+18005550199'), 'one page: not for later searches');

        $one->noteSiteContact('www.dir.example', 'phone', '+18005550199', 'https://www.dir.example/b');
        $this->assertTrue((new SiteContacts($k))->isSiteContact('dir.example', 'phone', '+18005550199'), 'two pages: remembered');
        $this->assertSame(['https://www.dir.example/a', 'https://www.dir.example/b'], $k->all()['dir.example']['site_contacts']['phone:05550199']['pages']);

        (new SiteContacts($k))->noteSiteContact('dir.example', 'email', 'info@dir.example', 'https://www.dir.example/c', true);
        $this->assertTrue((new SiteContacts($k))->isSiteContact('dir.example', 'email', 'info@dir.example'), 'its own structured data: remembered at once');
    }

    public function test_a_remembered_contact_expires_and_an_entrys_block_unlearns_it(): void
    {
        $k = new HostKnowledge();
        $k->noteSiteContact('dir.example', 'phone:05550199', 'https://dir.example/a', true, time() - 31 * 86400);
        $this->assertSame([], $k->siteContacts('dir.example'), 'older than 30 days');
        $k->noteSiteContact('dir.example', 'phone:05550199', 'https://dir.example/b', true);
        $s = new SiteContacts($k);
        $this->assertTrue($s->isSiteContact('dir.example', 'phone', '+18005550199'));
        $s->forget('dir.example', 'phone', '+18005550199');
        $this->assertFalse($s->isSiteContact('dir.example', 'phone', '+18005550199'));
        $this->assertSame([], $k->siteContacts('dir.example'), 'unlearned for later searches too');
    }
}
