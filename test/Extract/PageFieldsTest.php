<?php
namespace App\Test\Extract;

use App\Lib\Harvester\Extract\PageFields;
use PHPUnit\Framework\TestCase;

class PageFieldsTest extends TestCase
{
    public function test_name_prefers_og_then_h1_then_title_and_cleans_taglines(): void
    {
        $this->assertSame('Smile Dental Austin',
            PageFields::name('<meta property="og:site_name" content="Smile Dental Austin"><title>x</title>'));
        $this->assertSame('Dr Smith',
            PageFields::name('<title>Dr Smith - Dental Office Austin</title>'));
        $this->assertSame('Austin Dental Clinic',
            PageFields::name('<h1>Austin Dental Clinic</h1><title>Accueil</title>'));
    }

    public function test_name_rejects_generic_and_too_short_titles(): void
    {
        $this->assertNull(PageFields::name('<title>Accueil</title>'));
        $this->assertNull(PageFields::name('<title>Home | Whatever</title>'));
        $this->assertNull(PageFields::name('<title>x</title>'));
        $this->assertNull(PageFields::name('<p>no title here</p>'));
    }

    public function test_extracts_phone_email_address_from_markers(): void
    {
        $html = '<a href="tel:+15125550142">call</a> '
            . '<a href="mailto:dr@clinic.example">email</a> '
            . '<address>100 Oak Street, Austin</address>';
        $this->assertStringStartsWith('+1', (string) PageFields::phone($html));
        $this->assertSame('dr@clinic.example', PageFields::email($html));
        $this->assertStringContainsString('Oak Street', (string) PageFields::address($html));
    }

    public function test_returns_null_when_markers_absent(): void
    {
        $html = '<html><body>just some words, nothing structured</body></html>';
        $this->assertNull(PageFields::phone($html));
        $this->assertNull(PageFields::email($html));
        $this->assertNull(PageFields::address($html));
    }

    public function test_phone_plain_text_label_anchored_extracts_number(): void
    {
        // Medicalis-style: "Téléphone : 0522 93 05 71" with no tel: link or itemprop
        $html = '<div>Téléphone : 0522 93 05 71</div>';
        $result = PageFields::phone($html);
        $this->assertNotNull($result, 'Expected a non-null phone from label-anchored plain text');
        // Strip all non-digits and confirm they match 0522930571
        $digits = preg_replace('/\D/', '', $result);
        $this->assertSame('0522930571', $digits);
    }

    public function test_phone_tel_link_takes_precedence_over_plain_text(): void
    {
        // Page has a tel: link for one number AND a plain-text label with a different number;
        // the tel: link must win (higher confidence).
        $html = '<a href="tel:+212522930571">call</a>'
            . '<div>Téléphone : 0600 11 22 33</div>';
        $result = PageFields::phone($html);
        $this->assertNotNull($result);
        // Must start with +212522... (the tel: number), not the plain-text one
        $this->assertStringStartsWith('+212522', $result);
    }

    public function test_phone_no_false_positive_for_label_less_bare_numbers(): void
    {
        // A postal code and a price — no phone label nearby; must return null
        $html = '<p>Code postal 20100</p><p>Prix : 1500 DH</p>';
        $this->assertNull(PageFields::phone($html));
    }

    public function test_phone_returns_null_when_no_phone_at_all(): void
    {
        $html = '<html><body><h1>Cabinet dentaire</h1><p>Bienvenue sur notre site.</p></body></html>';
        $this->assertNull(PageFields::phone($html));
    }
}
