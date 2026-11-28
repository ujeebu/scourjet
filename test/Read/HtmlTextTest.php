<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\HtmlText;
use PHPUnit\Framework\TestCase;

class HtmlTextTest extends TestCase
{
    public function test_hidden_blocks_are_kept(): void
    {
        $html = '<div style="display:none" hidden class="d-none"><p>Dr Hidden</p></div><span aria-hidden="true">Visible too</span>';
        $text = HtmlText::from($html);
        $this->assertStringContainsString('Dr Hidden', $text);
        $this->assertStringContainsString('Visible too', $text);
    }

    public function test_scripts_styles_svg_noscript_and_comments_are_dropped(): void
    {
        $html = '<style>.a{color:red}</style><script>var phone="0000";</script><svg><title>icon</title></svg><noscript>enable js</noscript><!-- note --><p>Keep me</p>';
        $text = HtmlText::from($html);
        $this->assertSame('Keep me', $text);
    }

    public function test_tel_mailto_and_http_hrefs_are_surfaced(): void
    {
        $html = '<a href="tel:+212522000111">Call</a> <a href="mailto:a@b.test">Mail us</a> <a href="https://site.test/x">Site</a> <a href="/rel">Rel</a> <a href="#top">Top</a>';
        $text = HtmlText::from($html, 'https://dir.test/list');
        $this->assertStringContainsString('Call [tel:+212522000111]', $text);
        $this->assertStringContainsString('Mail us [mailto:a@b.test]', $text);
        $this->assertStringContainsString('Site [https://site.test/x]', $text);
        $this->assertStringContainsString('Rel [https://dir.test/rel]', $text);
        $this->assertStringNotContainsString('#top', $text);
    }

    public function test_an_embedded_page_with_a_title_is_surfaced_as_a_link(): void
    {
        $html = '<h1>SaaSiest London</h1><div><iframe title="embedded event\'s website" sandbox="allow-scripts" src="https://www.saasiestlondon.com"></iframe></div>'
            . '<iframe src="https://ads.example/slot"></iframe><iframe title="map" src="/map?x=1"></iframe>';
        $text = HtmlText::from($html, 'https://dev.events/conferences/saasiest');
        $this->assertStringContainsString("embedded event's website [https://www.saasiestlondon.com]", $text);
        $this->assertStringNotContainsString('ads.example', $text, 'an embed that says nothing of itself stays out');
        $this->assertStringContainsString('map [https://dev.events/map?x=1]', $text);
    }

    public function test_contact_data_attributes_are_surfaced(): void
    {
        $text = HtmlText::from('<button data-phone="+212 522 11 22 33" data-id="9">Show number</button>');
        $this->assertStringContainsString('+212 522 11 22 33', $text);
        $this->assertStringNotContainsString('data-id', $text);
    }

    public function test_whitespace_is_collapsed_and_entities_decoded(): void
    {
        $this->assertSame('A B &', HtmlText::from("<p>A\n\n  <b>B</b></p>\t<p>&amp;</p>"));
    }

    public function test_size_is_bounded(): void
    {
        $text = HtmlText::from('<p>' . str_repeat('abcdefghij ', 1000) . '</p>', '', 500);
        $this->assertLessThanOrEqual(500, mb_strlen($text));
        $this->assertNotSame('', $text);
    }
}
