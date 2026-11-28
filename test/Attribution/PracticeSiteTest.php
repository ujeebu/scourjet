<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, PageLayout};
use PHPUnit\Framework\TestCase;

/**
 * A practice's own site is recognised wherever its people are listed: through a search engine's
 * redirect link, on its team pages, on any page of the host one of its entries gives as its
 * website. There its phone stays each practitioner's practice contact. Made-up fixtures,
 * modelled on real pages.
 */
final class PracticeSiteTest extends TestCase
{
    private const T = ['name' => 'string', 'phone' => 'phone', 'website' => 'url'];

    private const PRACTICE = '<html><head><title>Dentiste Casablanca | Smile Center</title><link rel="canonical" href="https://smile-center.example/"></head><body>'
        . '<header class="top"><a href="tel:0717680671">07 17 68 06 71</a></header><main>'
        . '<div class="doc"><h3>Dr Samia Benali</h3><p>Orthodontie</p></div><div class="doc"><h3>Dr Ismael Benali</h3><p>Implants</p></div></main></body></html>';

    public function test_a_redirect_links_page_is_read_under_its_own_address(): void
    {
        $this->assertSame('https://clinic.example/team', PageLayout::unwrap('https://www.google.com/url?q=https://clinic.example/team&sa=U'));
        $this->assertSame('https://clinic.example/', PageLayout::unwrap('https://l.facebook.com/l.php?u=https%3A%2F%2Fclinic.example%2F'));
        $page = PageLayout::of(self::PRACTICE, 'https://www.google.com/goto?url=CAESWgHEIkXXM8MzzWTi&gsessionid=4Ti0x');
        $this->assertSame('smile-center.example', $page->host(), 'an opaque redirect: the page\'s canonical address');
        $this->assertSame('https://www.dir.example/p', PageLayout::of('<html><body>x</body></html>', 'https://www.dir.example/p')->url(), 'no redirect: as read');
    }

    public function test_practitioners_listed_on_a_practice_page_reached_through_a_redirect_keep_its_phone(): void
    {
        $ents = [['name' => 'Dr Samia Benali', 'phone' => '+212717680671'], ['name' => 'Dr Ismael Benali', 'phone' => '+212717680671']];
        $page = PageLayout::of(self::PRACTICE, 'https://www.google.com/goto?url=CAESWgHEIkXXM8MzzWTi&gsessionid=4Ti0x');
        $this->assertSame([0 => ['phone' => Attribution::PRACTICE], 1 => ['phone' => Attribution::PRACTICE]],
            Attribution::listingVerdicts($page, $ents, self::T, 'name', 'www.google.com'));
    }

    public function test_a_team_page_or_any_page_of_a_listed_website_is_the_practices_own(): void
    {
        $ents = [['name' => 'Dr Samia Benali', 'phone' => '+212717680671'], ['name' => 'Dr Ismael Benali', 'phone' => '+212717680671']];
        $team = PageLayout::of(str_replace('https://smile-center.example/', 'https://smile-center.example/fr/notre-equipe', self::PRACTICE), 'https://smile-center.example/fr/notre-equipe');
        $this->assertSame([0 => ['phone' => Attribution::PRACTICE], 1 => ['phone' => Attribution::PRACTICE]], Attribution::listingVerdicts($team, $ents, self::T, 'name', 'smile-center.example'));

        $deep = PageLayout::of(str_replace('https://smile-center.example/', 'https://smile-center.example/soins/orthodontie', self::PRACTICE), 'https://smile-center.example/soins/orthodontie');
        $withSite = [$ents[0] + ['website' => 'https://smile-center.example'], $ents[1]];
        $this->assertSame(Attribution::PRACTICE, Attribution::listingVerdicts($deep, $withSite, self::T, 'name', 'smile-center.example')[1]['phone'], 'a host an entry gives as its website');
        $this->assertSame([0 => ['phone' => Attribution::SITE_CONTACT], 1 => ['phone' => Attribution::SITE_CONTACT]],
            Attribution::listingVerdicts($deep, $ents, self::T, 'name', 'smile-center.example'), 'nothing says it is the practice: still the site\'s');
    }

    public function test_a_practitioners_own_page_on_the_practice_site_keeps_the_practice_phone(): void
    {
        $html = '<html><body><header class="top"><a href="tel:0717680671">07 17 68 06 71</a></header><main><h1>Dr Samia Benali</h1><p>Orthodontie</p></main></body></html>';
        $page = PageLayout::of($html, 'https://smile-center.example/nos-praticiens/dr-samia-benali');
        $practice = Attribution::practicePage($page, 'smile-center.example', ['Dr Samia Benali']);
        $this->assertTrue($practice);
        $this->assertSame(['phone' => Attribution::PRACTICE], Attribution::singleVerdicts($page, ['phone' => '+212717680671'], self::T, ['Dr Samia Benali'], 'smile-center.example', $practice));
        $this->assertSame([], Attribution::single($page, ['phone' => '+212717680671'], self::T, ['Dr Samia Benali'], 'smile-center.example'), 'never removed');
        $dir = PageLayout::of($html, 'https://www.dir.example/dentiste/casablanca/dr-samia-benali');
        $this->assertFalse(Attribution::practicePage($dir, 'www.dir.example', ['Dr Samia Benali']));
    }
}
