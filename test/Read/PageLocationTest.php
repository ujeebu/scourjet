<?php
namespace Test\Read;

use App\Lib\Harvester\Read\PageLocation;
use PHPUnit\Framework\TestCase;

/** Where a page places itself: its own entity and its own text, never its publisher's office. */
final class PageLocationTest extends TestCase
{
    public function test_a_directorys_site_organization_and_footer_line_place_nothing(): void
    {
        $html = '<html><head><script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"Guide","url":"https://guide.example.com/",'
            . '"address":{"@type":"PostalAddress","addressLocality":"Port Louis","addressCountry":"MU"},"contactPoint":{"@type":"ContactPoint","telephone":"+230 213 4982"}}</script></head>'
            . '<body><ul><li>Cabinet A <span>+212 5 22 12 34 56</span></li><li>Cabinet B <span>+212 6 61 23 45 67</span></li></ul>'
            . '<footer>Guide Ltd, Port Louis. Call +230 213 4982</footer></body></html>';
        $this->assertSame(['MA'], PageLocation::countriesOf($html));
        $this->assertSame([], PageLocation::of($html)['countries']);
    }

    public function test_the_web_pages_main_entity_is_the_one_read(): void
    {
        $html = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":['
            . '{"@type":"ProfilePage","mainEntity":{"@id":"#doc"},"publisher":{"@id":"#org"}},'
            . '{"@type":"Organization","@id":"#org","name":"Guide","address":{"addressCountry":"IE"}},'
            . '{"@type":"Physician","@id":"#doc","name":"Dr X","address":{"@type":"PostalAddress","addressLocality":"Rabat","addressCountry":"MA"}}]}</script>';
        $this->assertSame(['MA'], PageLocation::of($html)['countries']);
    }

    public function test_the_rows_own_entity_is_chosen_among_several(): void
    {
        $html = '<script type="application/ld+json">[{"@type":"Dentist","name":"Cabinet Atlas","address":{"addressCountry":"FR"}},'
            . '{"@type":"Dentist","name":"Dr Amina Benali","address":{"addressCountry":"MA"}}]</script>';
        $this->assertSame(['MA'], PageLocation::of($html, 'Cabinet Dentaire Dr Amina Benali')['countries']);
        $this->assertSame(['FR', 'MA'], PageLocation::of($html)['countries']);
    }

    public function test_publishers_named_by_any_node_string_references_and_unrelated_organizations(): void
    {
        $ld = static fn(string $j): string => '<script type="application/ld+json">' . $j . '</script>';
        $this->assertSame([], PageLocation::of($ld('{"@graph":[{"@type":"Article","publisher":{"@id":"#o"}},{"@type":"Organization","@id":"#o","url":"https://g.example.com/about","address":{"addressCountry":"IE"}}]}'))['countries']);
        $this->assertSame([], PageLocation::of($ld('{"@type":"Organization","name":"Guide","address":{"addressCountry":"MU"}}'), 'Dr X')['countries'], 'an organization that is not the row');
        $this->assertSame(['MA'], PageLocation::of($ld('{"@graph":[{"@type":"WebPage","mainEntity":"#d"},{"@type":"Organization","@id":"#o","name":"G","address":{"addressCountry":"IE"}},{"@type":"Physician","@id":"#d","name":"Dr X","address":{"addressCountry":"MA"}}]}'))['countries'], 'a mainEntity given as a string');
        $this->assertSame(['MA'], PageLocation::of($ld('{"@type":"Organization","name":"Clinique Atlas","address":{"addressCountry":"MA"}}'), 'Clinique Atlas')['countries'], 'an organization that is the row');
    }

    public function test_only_the_pages_own_header_and_footer_are_left_out(): void
    {
        $cards = '<html><body><header>Guide +230 213 4982</header><article><header><h3>Cabinet A</h3><span>+33 1 42 68 53 00</span></header></article>'
            . '<article><header><h3>Cabinet B</h3><span>+33 4 78 94 58 29</span></header></article><div role="contentinfo">+230 213 4982</div></body></html>';
        $this->assertSame(['FR'], PageLocation::countriesOf($cards));
    }
}
