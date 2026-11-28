<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, PageLayout};
use PHPUnit\Framework\TestCase;

/**
 * Whose a value read from a page is: the site's own contact details are no listed entity's, a
 * value outside an entity's block on a page of several entities is not its own, and a page's own
 * label is no entity. Fixtures are made up, modelled on real pages.
 */
final class AttributionTest extends TestCase
{
    private const TYPES = ['name' => 'string', 'phone' => 'phone', 'email' => 'email', 'website' => 'url'];

    /** A medical-travel directory's profile page: its toll-free number in its footer, its floating button and its Organization node, even in the profile's own structured data. */
    private const DIRECTORY_PROFILE = '<html><head><title>Smile Care at Clinique Les Pins in Rabat | TripMed</title>'
        . '<script type="application/ld+json">{"@type":"Dentist","name":"Clinique Les Pins","telephone":"+18005550199"}</script>'
        . '<script type="application/ld+json">{"@type":"Organization","url":"https://www.tripmed.example","contactPoint":[{"@type":"ContactPoint","telephone":"+18005550199"}]}</script></head>'
        . '<body><div class="site-topbar"><a href="https://www.tripmed.example/">TripMed</a></div>'
        . '<main><h1>Clinique Les Pins</h1><p>Implants and crowns in Rabat. 12 rue des Pins.</p></main>'
        . '<div class="floating-button"><a href="https://wa.me/18005550199">Chat</a></div>'
        . '<footer class="tm-footer"><a href="tel:+18005550199"><small>Call toll free</small><b>+1-800-555-0199</b></a> <a href="mailto:info@tripmed.example">info@tripmed.example</a></footer>'
        . '</body></html>';

    public function test_the_sites_own_number_on_a_profile_page_is_the_sites(): void
    {
        $page = PageLayout::of(self::DIRECTORY_PROFILE, 'https://www.tripmed.example/profile/1/clinique-les-pins');
        $this->assertSame(['phone' => Attribution::SITE_CONTACT, 'email' => Attribution::SITE_CONTACT],
            Attribution::single($page, ['phone' => '+1 800 555 0199', 'email' => 'info@tripmed.example', 'name' => 'Clinique Les Pins'], self::TYPES, ['Clinique Les Pins']));
    }

    public function test_a_number_the_profile_shows_in_its_content_is_the_entitys(): void
    {
        $html = str_replace('<p>Implants', '<p>Call the clinic: <a href="tel:+212537700112">05 37 70 01 12</a></p><p>Implants', self::DIRECTORY_PROFILE);
        $page = PageLayout::of($html, 'https://www.tripmed.example/profile/1/clinique-les-pins');
        $this->assertSame([], Attribution::single($page, ['phone' => '+212537700112'], self::TYPES, ['Clinique Les Pins']));
    }

    public function test_a_card_header_that_names_the_entity_is_content_not_chrome(): void
    {
        $html = '<html><body><div class="card-header"><h2>Atelier Benali</h2><a href="tel:0522360890">05 22 36 08 90</a></div>'
            . '<footer><a href="tel:0522999999">Annuaire 05 22 99 99 99</a></footer></body></html>';
        $page = PageLayout::of($html, 'https://annuaire.example/atelier-benali');
        $this->assertSame([], Attribution::single($page, ['phone' => '0522360890'], self::TYPES, ['Atelier Benali']));
        $this->assertSame(['phone' => Attribution::SITE_CONTACT], Attribution::single($page, ['phone' => '0522999999'], self::TYPES, ['Atelier Benali']));
    }

    public function test_the_entitys_own_site_shows_its_own_number_in_its_footer(): void
    {
        $html = '<html><body><h1>Clinique Les Pins</h1><footer><a href="tel:+212537700112">05 37 70 01 12</a></footer></body></html>';
        $page = PageLayout::of($html, 'https://clinique-lespins.example/');
        $entities = [['name' => 'Dr Amal Idrissi', 'phone' => '+212537700112', 'website' => 'https://clinique-lespins.example'],
            ['name' => 'Dr Karim Idrissi', 'phone' => '+212537700112', 'website' => 'https://clinique-lespins.example']];
        $out = Attribution::listing($page, $entities, self::TYPES, 'name', 'clinique-lespins.example');
        $this->assertNotContains(Attribution::SITE_CONTACT, array_merge(...array_values($out ?: [[]])), 'its own site: never the site contact rule');
    }

    public function test_a_directory_listing_never_gives_its_own_number_to_its_entries(): void
    {
        $html = '<html><body><nav class="main-nav"><a href="/">Home</a></nav>'
            . '<div class="result"><h3>Clinique Les Pins</h3><p>Rabat</p></div>'
            . '<div class="result"><h3>Centre Dentaire Atlas</h3><p>Fes</p></div>'
            . '<footer><a href="tel:+18005550199">+1-800-555-0199</a></footer></body></html>';
        $page = PageLayout::of($html, 'https://www.tripmed.example/search/dentistry/morocco');
        $entities = [['name' => 'Clinique Les Pins', 'phone' => '+18005550199'], ['name' => 'Centre Dentaire Atlas', 'phone' => '+18005550199']];
        $this->assertSame([0 => ['phone' => Attribution::SITE_CONTACT], 1 => ['phone' => Attribution::SITE_CONTACT]],
            Attribution::listing($page, $entities, self::TYPES, 'name', 'www.tripmed.example'));
    }

    /** A practice's home page lists its two practitioners; the practice's number is in its FAQ, in neither card. */
    private const PRACTICE_HOME = "# Votre sourire mérite l'excellence\n\nDes soins dentaires à Rabat.\n\n## Duo de spécialistes\n\nDr Amal et Dr Karim Idrissi soignent depuis 2011.\n\n"
        . "## Vos Praticiens\n\n### Dr. Amal Idrissi\n\nSpécialisée en esthétique dentaire et pédodontie. 15 ans d'expérience.\n\n"
        . "### Dr. Karim Idrissi\n\nExpert en implantologie et chirurgie orale.\n\n## Prêt à sourire ?\n\nConsultez nos spécialistes et obtenez un devis gratuit.\n\n"
        . "## Le coin des enfants\n\nDécouvrez comment la visite devient un jeu pour vos enfants, avec des histoires et des dessins.\n\n"
        . "## Vos Questions\n\nLa clinique est située au 12 rue des Pins, Agdal, Rabat. Facilement accessible en tramway.\n\n"
        . "Vous pouvez prendre rendez-vous en appelant le 06 61 22 33 44, via WhatsApp, ou en ligne.\n\n## Nous trouver\n\n12 rue des Pins, Agdal — Rabat\n";

    public function test_a_practices_number_on_its_own_page_is_each_practitioners_practice_contact(): void
    {
        $page = PageLayout::of(self::PRACTICE_HOME, 'https://clinique-lespins.example/');
        $entities = [['name' => 'Dr. Amal Idrissi', 'phone' => '+212661223344'], ['name' => 'Dr. Karim Idrissi', 'phone' => '+212661223344']];
        $this->assertSame([0 => ['phone' => Attribution::PRACTICE], 1 => ['phone' => Attribution::PRACTICE]],
            Attribution::listingVerdicts($page, $entities, self::TYPES, 'name', 'clinique-lespins.example'), 'kept on each, flagged');
        $this->assertSame([], Attribution::listing($page, $entities, self::TYPES, 'name', 'clinique-lespins.example'));
    }

    public function test_the_practices_own_card_number_is_its_practitioners_practice_contact_on_its_own_page(): void
    {
        $html = '<html><head><title>Clinique Les Pins | Rabat</title></head><body><div class="b"><h2>Clinique Les Pins</h2><p>La Clinique Les Pins vous accueille.</p><a href="tel:0537700112">05 37 70 01 12</a></div>'
            . '<div class="b"><h3>Dr. Amal Idrissi</h3><p>Implants</p></div><div class="b"><h3>Dr. Karim Benali</h3><p>Orthodontie</p></div></body></html>';
        $ents = [['name' => 'Clinique Les Pins', 'phone' => '0537700112'], ['name' => 'Dr. Amal Idrissi', 'phone' => '0537700112'], ['name' => 'Dr. Karim Benali', 'phone' => '0537700112']];
        $this->assertSame([0 => ['phone' => Attribution::OWN], 1 => ['phone' => Attribution::PRACTICE], 2 => ['phone' => Attribution::PRACTICE]],
            Attribution::listingVerdicts(PageLayout::of($html, 'https://clinique-lespins.example/'), $ents, self::TYPES, 'name', 'clinique-lespins.example'));
        $this->assertSame([1 => ['phone' => Attribution::OUTSIDE_BLOCK], 2 => ['phone' => Attribution::OUTSIDE_BLOCK]],
            Attribution::listing(PageLayout::of($html, 'https://annuaire.example/rabat/cliniques'), $ents, self::TYPES, 'name', 'annuaire.example'), 'on a directory it stays the clinic\'s');
    }

    public function test_on_a_directory_page_a_number_in_no_card_is_still_no_entrys(): void
    {
        $page = PageLayout::of(self::PRACTICE_HOME, 'https://annuaire.example/rabat/dentistes');
        $entities = [['name' => 'Dr. Amal Idrissi', 'phone' => '+212661223344'], ['name' => 'Dr. Karim Idrissi', 'phone' => '+212661223344']];
        $this->assertSame([0 => ['phone' => Attribution::OUTSIDE_BLOCK], 1 => ['phone' => Attribution::OUTSIDE_BLOCK]],
            Attribution::listing($page, $entities, self::TYPES, 'name', 'annuaire.example'));
    }

    public function test_a_number_in_one_practitioners_own_card_is_kept_and_never_given_to_the_other(): void
    {
        $md = str_replace("15 ans d'expérience.", "15 ans d'expérience. Tél. 06 61 55 66 77.", self::PRACTICE_HOME);
        $page = PageLayout::of($md, 'https://clinique-lespins.example/');
        $entities = [['name' => 'Dr. Amal Idrissi', 'phone' => '0661556677'], ['name' => 'Dr. Karim Idrissi', 'phone' => '0661556677']];
        $this->assertSame([1 => ['phone' => Attribution::OUTSIDE_BLOCK]], Attribution::listing($page, $entities, self::TYPES, 'name', 'clinique-lespins.example'),
            'another practitioner\'s own number is not his practice\'s');
    }

    public function test_cards_that_show_the_number_before_the_name_are_read_that_way(): void
    {
        $html = '<html><body>'
            . '<div class="card"><a href="tel:0522111111">05 22 11 11 11</a><h3>Atelier Nord</h3></div>'
            . '<div class="card"><a href="tel:0522222222">05 22 22 22 22</a><h3>Atelier Sud</h3></div>'
            . '<div class="card"><a href="tel:0522333333">05 22 33 33 33</a><h3>Atelier Est</h3></div></body></html>';
        $page = PageLayout::of($html, 'https://annuaire.example/ateliers');
        $entities = [['name' => 'Atelier Nord', 'phone' => '0522111111'], ['name' => 'Atelier Sud', 'phone' => '0522222222'], ['name' => 'Atelier Est', 'phone' => '0522111111']];
        $this->assertSame([2 => ['phone' => Attribution::OUTSIDE_BLOCK]], Attribution::listing($page, $entities, self::TYPES, 'name', 'annuaire.example'),
            'each card own number is its own; the third entry was given the first card number');
    }

    public function test_a_group_site_shown_in_an_entitys_own_card_stays_its_own(): void
    {
        $html = '<html><body>'
            . '<div class="card"><h3>Paul DURAND</h3><a href="tel:0472448805">0472448805</a><a href="https://www.groupe-sante.example/">Découvrir</a></div>'
            . '<div class="card"><h3>Marie LEROY</h3><a href="tel:0472448806">0472448806</a></div></body></html>';
        $page = PageLayout::of($html, 'https://www.reseau.example/annuaire?page=5');
        $entities = [['name' => 'Paul DURAND', 'website' => 'https://www.groupe-sante.example'], ['name' => 'Marie LEROY', 'website' => 'https://www.groupe-sante.example']];
        $this->assertSame([1 => ['website' => Attribution::OUTSIDE_BLOCK]], Attribution::listing($page, $entities, self::TYPES, 'name', 'www.reseau.example'));
    }

    public function test_a_shorter_name_inside_another_entrys_name_does_not_cut_its_card(): void
    {
        $html = '<html><body><div class="card"><span>Dr Chafik</span><div>Dr Chafik</div><a href="tel:0522111111">0522111111</a></div>'
            . '<div class="card"><span>Cabinet Dr Chafik Mounir</span><p>23 rue Khattabi, Casablanca</p><a href="tel:0522838103">0522838103</a></div></body></html>';
        $page = PageLayout::of($html, 'https://www.expats.example/dentistes/');
        $entities = [['name' => 'Dr Chafik', 'phone' => '0522111111'], ['name' => 'Cabinet Dr Chafik Mounir', 'phone' => '0522838103']];
        $this->assertSame([], Attribution::listing($page, $entities, self::TYPES, 'name', 'www.expats.example'));
    }

    public function test_namesakes_on_one_page_keep_their_own_numbers(): void
    {
        $md = "- Atelier Nord | 12 rue A, Rabat | 05 37 11 11 11\n- Atelier Nord | 40 rue B, Rabat | 05 37 22 22 22\n- Atelier Sud | 3 rue C | 05 37 33 33 33\n";
        $page = PageLayout::of($md, 'https://annuaire.example/ateliers');
        $entities = [['name' => 'Atelier Nord', 'phone' => '0537111111'], ['name' => 'Atelier Nord', 'phone' => '0537222222'], ['name' => 'Atelier Sud', 'phone' => '0537333333']];
        $this->assertSame([], Attribution::listing($page, $entities, self::TYPES, 'name', 'annuaire.example'));
    }

    public function test_another_entrys_name_as_a_subtitle_in_a_card_does_not_split_it(): void
    {
        // An expatriates' directory: one practice listed twice, the first card's subtitle naming the
        // second entry; each card shows the number.
        $card = static fn(string $title, string $sub, string $addr, string $tel = '0520506165'): string => '<div class="default-card"><div class="card-infos"><div class="card-title"><span>' . $title . '</span></div>'
            . ($sub !== '' ? '<div class="card-subtitle">' . $sub . '</div>' : '') . '<div class="card-misc"><p>' . $addr . '</p><a href="tel:' . $tel . '">' . $tel . '</a></div></div></div>';
        $html = '<html><body><div class="list">' . $card('Mondentite', 'Mondentiste.ma', '203 bd Zerktouni, Casablanca')
            . $card('Mondentiste', '', '203 bd Zerktouni, Marrakech') . $card('Dr Chafik', '', '23 rue Khattabi', '0522838103') . '</div></body></html>';
        $page = PageLayout::of($html, 'https://www.expats.example/dentistes/');
        $entities = [['name' => 'Mondentite', 'phone' => '0520506165', 'website' => 'https://Mondentiste.ma'],
            ['name' => 'Mondentiste', 'phone' => '0520506165'], ['name' => 'Dr Chafik', 'phone' => '0520506165']];
        $this->assertSame([2 => ['phone' => Attribution::OUTSIDE_BLOCK]], Attribution::listing($page, $entities, self::TYPES, 'name', 'www.expats.example'),
            'each of the practice\'s two cards keeps its number and site; the third card shows another number');
    }

    public function test_a_one_word_name_the_page_repeats_all_over_tells_no_block(): void
    {
        // An article that names tools in passing: "make" is also a word of its prose.
        $html = '<html><body><article><p>To make collection work, make a plan, make it simple, make it repeatable and make sure it runs.</p>'
            . '<p>Zapier <a href="https://zapier.example/">zapier.example</a> and Make <a href="https://www.make.example/">make.example</a> connect sources.</p>'
            . '<h2>Zapier pricing</h2><p>Plans start free.</p></article></body></html>';
        $page = PageLayout::of($html, 'https://blog.example/guide');
        $ents = [['name' => 'Zapier', 'website' => 'https://zapier.example'], ['name' => 'Make', 'website' => 'https://www.make.example/']];
        $this->assertSame([], Attribution::listing($page, $ents, self::TYPES, 'name', 'blog.example'));
    }

    /** A business directory's category page: its title, H1 and breadcrumb name the category. */
    private const CATEGORY_PAGE = '<html><head><title>Garages autos Maroc | Annuaire Pro - Référence des professionnels</title></head><body>'
        . '<ol class="breadcrumb"><li>Accueil</li><li>Maroc</li><li>Garages Autos</li></ol>'
        . '<h1><strong>Garages autos</strong> au <strong>Maroc</strong>, 145 résultats trouvés</h1>'
        . '<div><h2>Garage Auto Marina</h2></div><div><h2>Garage Auto</h2></div><div><h2>Garage Benali Frères</h2></div><div><h2>Atelier Mécanique Atlas</h2></div></body></html>';

    public function test_an_entry_named_as_the_page_category_is_no_entity(): void
    {
        $page = PageLayout::of(self::CATEGORY_PAGE, 'https://www.annuaire-pro.example/maroc/garages-autos.html');
        $names = ['Garage Auto Marina', 'Garage Auto', 'Garage Benali Frères', 'Atelier Mécanique Atlas'];
        $this->assertSame(Attribution::PAGE_LABEL, Attribution::notAnEntity('Garages Autos', $page, false, $names), 'named only by the breadcrumb and H1');
        $this->assertSame(Attribution::CATEGORY_WORDS, Attribution::notAnEntity('Garage Maroc', $page, false, $names), 'only words of the title');
        $this->assertNull(Attribution::notAnEntity('Garage Auto', $page, false, $names), 'a card of the body bears that name: an entity');
        $this->assertNull(Attribution::notAnEntity('Garage Auto Marina', $page, false, $names));
        $this->assertNull(Attribution::notAnEntity('Garage Benali Frères', $page, false, $names));
    }

    public function test_an_entry_made_only_of_the_page_labels_category_words_is_no_entity_unless_its_block_shows_its_values(): void
    {
        $html = '<html><head><title>Cabinets dentaires à Rabat | Annuaire Pro</title></head><body><h1>Cabinets dentaires à Rabat</h1>'
            . '<div class="r"><h2>Cabinet Dentaire Atlas</h2></div><div class="r"><h2>Cabinet Dentaire 3D (CD 3D)</h2></div></body></html>';
        $page = PageLayout::of($html, 'https://annuaire.example/rabat');
        $this->assertSame(Attribution::CATEGORY_WORDS, Attribution::notAnEntity('Cabinet Dentaire Rabat', $page));
        $this->assertNull(Attribution::notAnEntity('Cabinet Dentaire Rabat', $page, true), 'its own block shows its values: an entity');
        $this->assertNull(Attribution::notAnEntity('Cabinet Dentaire Atlas', $page));
        $this->assertNull(Attribution::notAnEntity('Cabinet Dentaire 3D (CD 3D)', $page), 'a short word or a number names one');
    }

    public function test_words_generic_to_the_dataset_alone_never_make_an_entry_no_entity(): void
    {
        $html = '<html><head><title>Dentures Dentistry in Morocco | TripMed</title></head><body><h1>Dentures Dentistry in Morocco</h1><div><h3>Centre Dentaire Casablanca</h3></div></body></html>';
        $this->assertNull(Attribution::notAnEntity('Centre Dentaire Casablanca', PageLayout::of($html, 'https://www.tripmed.example/s')));
        $this->assertNull(Attribution::notAnEntity('Cabinet Dentaire', PageLayout::of('<html><body><p>x</p></body></html>')), 'no label: nothing to compare with');
    }
}
