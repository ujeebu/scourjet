<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, PageLayout};
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pages where a correct value must stay: a business's own site, a careers page, cards whose
 * number sits in a card footer or a "show number" menu, a hospital switchboard or a chain's
 * central number printed on each card, a page about one practice, a product or a job title
 * that the page's title repeats. Fixtures are made up, modelled on real pages.
 */
final class ReviewFixturesTest extends TestCase
{
    private const T = ['name' => 'string', 'phone' => 'phone', 'email' => 'email', 'website' => 'url'];

    private const HOME = '<html><body><header class="site-header"><a href="/"><img src="logo.png"></a><a href="tel:+212522123456">05 22 12 34 56</a></header>'
        . '<main><h1>Bienvenue</h1><p>Le Cabinet Dentaire Al Amal vous accueille.</p></main><footer>© 2025 Tous droits réservés</footer></body></html>';

    public function test_a_business_own_site_keeps_its_number_even_without_a_website_value(): void
    {
        $p = PageLayout::of(self::HOME, 'https://cabinet-alamal.ma/');
        $values = ['name' => 'Cabinet Dentaire Al Amal', 'phone' => '+212522123456'];
        $this->assertSame([], Attribution::single($p, $values, self::T, ['Cabinet Dentaire Al Amal'], 'cabinet-alamal.ma'), 'a host named after it is its own site');
        $this->assertSame([], Attribution::listing($p, [$values + ['website' => 'https://cabinet-alamal.ma']], self::T, 'name', 'cabinet-alamal.ma'));
        $inContent = PageLayout::of(str_replace('vous accueille.</p>', 'vous accueille. Appelez le 05 22 12 34 56.</p>', self::HOME), 'https://alamal-soins.ma/');
        $this->assertSame([], Attribution::single($inContent, $values, self::T, ['Cabinet Dentaire Al Amal'], 'alamal-soins.ma'), 'its content shows it: own wins over the header');
        $schema = PageLayout::of('<html><head><script type="application/ld+json">{"@type":"Organization","url":"https://soins.ma/","telephone":"+212522123456"}</script></head>'
            . '<body><main><h1>Cabinet Dentaire Al Amal</h1><p>Tél 05 22 12 34 56</p></main></body></html>', 'https://soins.ma/');
        $this->assertSame([], Attribution::single($schema, $values, self::T, ['Cabinet Dentaire Al Amal'], 'soins.ma'), 'its own structured data and its content agree');
    }

    public function test_a_careers_page_keeps_the_employers_email_shown_on_each_job(): void
    {
        $html = '<html><head><script type="application/ld+json">{"@type":"Organization","url":"https://acme.example","email":"jobs@acme.example"}</script></head><body><main>'
            . '<div class="job"><h3>Senior PHP Engineer</h3><p>Apply: jobs@acme.example</p></div><div class="job"><h3>Product Manager</h3><p>Apply: jobs@acme.example</p></div>'
            . '<div class="job"><h3>QA Lead</h3><p>Apply: jobs@acme.example</p></div></main></body></html>';
        $jobs = [['name' => 'Senior PHP Engineer', 'email' => 'jobs@acme.example'], ['name' => 'Product Manager', 'email' => 'jobs@acme.example'], ['name' => 'QA Lead', 'email' => 'jobs@acme.example']];
        $this->assertSame([], Attribution::listing(PageLayout::of($html, 'https://acme.example/careers'), $jobs, self::T, 'name', 'acme.example'));
    }

    /** @return iterable<string, array{0:string}> */
    public static function cardWrappers(): iterable
    {
        yield 'footer' => ['<footer>%s</footer>'];
        yield 'card footer' => ['<div class="card-footer">%s</div>'];
        yield 'show-number menu' => ['<div class="dropdown-menu">%s</div>'];
        yield 'card toolbar' => ['<div class="card-toolbar">%s</div>'];
        yield 'item header without the name' => ['<header class="item-header">%s</header>'];
    }

    #[DataProvider('cardWrappers')]
    public function test_a_number_in_a_cards_own_footer_or_menu_is_the_cards(string $wrap): void
    {
        $card = static fn(string $n, string $t): string => "<li class=\"result\"><h3>$n</h3><p>Rabat</p>" . sprintf($wrap, "<a href=\"tel:$t\">$t</a>") . '</li>';
        $html = '<html><body><ul>' . $card('Atelier Benali', '0522111111') . $card('Garage Idrissi', '0522222222') . $card('Auto Fes Service', '0535333333') . '</ul></body></html>';
        $ents = [['name' => 'Atelier Benali', 'phone' => '0522111111'], ['name' => 'Garage Idrissi', 'phone' => '0522222222'], ['name' => 'Auto Fes Service', 'phone' => '0535333333']];
        $this->assertSame([], Attribution::listing(PageLayout::of($html, 'https://annuaire.example/rabat'), $ents, self::T, 'name', 'annuaire.example'));
    }

    public function test_a_switchboard_or_central_number_on_each_card_stays_each_cards(): void
    {
        $html = '<html><body><header><a href="tel:0522000000">Standard 05 22 00 00 00</a></header><div class="list">';
        foreach (['Dr Amal Idrissi', 'Dr Karim Benali', 'Dr Sara Tazi'] as $n) { $html .= "<div class=\"doc\"><h3>$n</h3><p>Standard: 05 22 00 00 00</p></div>"; }
        $html .= '</div></body></html>';
        $ents = array_map(static fn(string $n): array => ['name' => $n, 'phone' => '0522000000'], ['Dr Amal Idrissi', 'Dr Karim Benali', 'Dr Sara Tazi']);
        $this->assertSame([], Attribution::listing(PageLayout::of($html, 'https://hopital.example/medecins'), $ents, self::T, 'name', 'hopital.example'));

        $chain = '<html><body><nav><a href="tel:0800100200">0800 100 200</a></nav><div class="branches">';
        foreach (['Agence Rabat Agdal', 'Agence Fes Centre', 'Agence Tanger Ville'] as $n) { $chain .= "<div class=\"branch\"><h3>$n</h3><p>Contact: 0800 100 200</p></div>"; }
        $chain .= '</div></body></html>';
        $ents = array_map(static fn(string $n): array => ['name' => $n, 'phone' => '0800100200'], ['Agence Rabat Agdal', 'Agence Fes Centre', 'Agence Tanger Ville']);
        $this->assertSame([], Attribution::listing(PageLayout::of($chain, 'https://chain.example/agences'), $ents, self::T, 'name', 'chain.example'));
    }

    public function test_the_page_own_subject_is_an_entity_and_keeps_the_sites_number_its_practitioners_do_not(): void
    {
        $html = '<html><head><title>Clinique Dentaire Internationale Casablanca | Depuis 2005</title></head><body>'
            . '<header class="top"><a href="tel:0522825151">05 22 82 51 51</a></header><main><h1>Bienvenue</h1>'
            . '<p>La Clinique Dentaire Internationale Casablanca vous accueille depuis 2005.</p>'
            . '<div class="team"><div class="doc"><h3>Dr. Jalil Berrada</h3><p>Implantologie</p></div><div class="doc"><h3>Dr. Saad Essalki</h3><p>Orthodontie</p></div></div></main></body></html>';
        $page = PageLayout::of($html, 'https://www.dentaire-centre.example/');
        $names = ['Clinique Dentaire Internationale Casablanca', 'Dr. Jalil Berrada', 'Dr. Saad Essalki'];
        $this->assertNull(Attribution::notAnEntity($names[0], $page, false, $names), 'the page is about it: its title, shown again in its body');
        $ents = array_map(static fn(string $n): array => ['name' => $n, 'phone' => '0522825151'], $names);
        $this->assertSame([0 => ['phone' => Attribution::UNKNOWN], 1 => ['phone' => Attribution::PRACTICE], 2 => ['phone' => Attribution::PRACTICE]],
            Attribution::listingVerdicts($page, $ents, self::T, 'name', 'www.dentaire-centre.example'), 'the practice keeps its number; its practitioners keep it as their practice\'s');
        $profile = PageLayout::of($html, 'https://www.tripmed.example/clinics/casablanca');
        $this->assertSame([1 => ['phone' => Attribution::SITE_CONTACT], 2 => ['phone' => Attribution::SITE_CONTACT]],
            Attribution::listing($profile, $ents, self::T, 'name', 'www.tripmed.example'), 'on a directory, the site\'s own number goes');

        $atlas = PageLayout::of('<html><head><title>Clinique Atlas | Rabat</title></head><body><h1>Clinique Atlas</h1><div class="doc"><h3>Clinique Atlas</h3></div>'
            . '<div class="doc"><h3>Dr Sara Tazi</h3></div></body></html>', 'https://cliniqueatlas.ma/');
        $this->assertNull(Attribution::notAnEntity('Clinique Atlas', $atlas, false, ['Clinique Atlas', 'Dr Sara Tazi']));
        $this->assertNull(Attribution::notAnEntity('Dr Sara Tazi', $atlas, false, ['Clinique Atlas', 'Dr Sara Tazi']));
    }

    public function test_a_product_or_a_job_the_title_repeats_stays_an_entity(): void
    {
        $tv = PageLayout::of('<html><head><title>TV LG OLED 65 pouces | Electroplanet</title></head><body><h1>TV LG OLED 65 pouces</h1>'
            . '<div class="product"><img src="a.jpg" alt="LG OLED 65"><p>Prix: 14 999 DH</p></div></body></html>', 'https://electroplanet.example/tv-lg-oled-65');
        $this->assertNull(Attribution::notAnEntity('LG OLED 65', $tv, false, ['LG OLED 65']));
        $jobs = PageLayout::of('<html><head><title>Senior PHP Engineer jobs | Remote Board</title></head><body><h1>Senior PHP Engineer jobs</h1>'
            . '<div class="job"><h2>Senior PHP Engineer</h2><p>Acme</p></div><div class="job"><h2>Senior PHP Engineer</h2><p>Globex</p></div></body></html>', 'https://remote.example/php');
        $this->assertNull(Attribution::notAnEntity('Senior PHP Engineer', $jobs, false, ['Senior PHP Engineer']));
    }

    public function test_only_contact_fields_are_read(): void
    {
        $schema = [['name' => 'dentist_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'website', 'type' => 'url', 'role' => 'meta'], ['name' => 'source_url', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'application_url', 'type' => 'url', 'role' => 'meta'], ['name' => 'conference_url', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'profile', 'type' => 'url', 'role' => 'meta'], ['name' => 'url', 'type' => 'url', 'role' => 'meta']];
        $this->assertSame(['phone' => 'phone', 'website' => 'url'], Attribution::contactTypes($schema));

        $list = 'https://www.dabadoc.example/ma/dentiste/casablanca';
        $html = '<html><body><nav><a href="' . $list . '">Dentistes</a></nav><div class="c"><h3>Dr Imane Zarouky</h3></div><div class="c"><h3>Dr Meryem Guennouni</h3></div></body></html>';
        $ents = [['dentist_name' => 'Dr Imane Zarouky', 'source_url' => $list], ['dentist_name' => 'Dr Meryem Guennouni', 'source_url' => $list]];
        $this->assertSame([], Attribution::listing(PageLayout::of($html, $list), $ents, Attribution::contactTypes($schema), 'dentist_name', 'www.dabadoc.example'),
            'a link back to the source is no contact value');
    }

    public function test_a_website_named_after_the_entity_or_another_sites_link_in_the_frame_stays(): void
    {
        // A practice site lists its two dentists; its footer links one's own site; a blog's
        // footer links a tool it writes about.
        $html = '<html><body><main><div class="doc"><h3>Dr. Amal Idrissi</h3><p>Implants</p></div><div class="doc"><h3>Dr. Karim Benali</h3><p>Orthodontie</p></div></main>'
            . '<footer><a href="https://www.dramal-idrissi.example/">Dr Amal Idrissi</a> <a href="tel:0522111111">05 22 11 11 11</a></footer></body></html>';
        $ents = [['name' => 'Dr. Amal Idrissi', 'website' => 'https://www.dramal-idrissi.example'], ['name' => 'Dr. Karim Benali', 'phone' => '0522111111']];
        $this->assertSame([0 => ['website' => Attribution::OWN], 1 => ['phone' => Attribution::PRACTICE]],
            Attribution::listingVerdicts(PageLayout::of($html, 'https://cabinet.example/'), $ents, self::T, 'name', 'cabinet.example'), 'her own site; the practice number');

        $blog = '<html><body><nav><a href="https://scrape.example/">Scrape.example vs us</a></nav><main><article><h2>Scrape.example</h2><p>A scraping API.</p></article></main></body></html>';
        $this->assertSame([], Attribution::single(PageLayout::of($blog, 'https://blog.example/compare'), ['website' => 'https://scrape.example/'], self::T, ['Scrape.example'], 'blog.example'));
    }
}
