<?php

declare(strict_types=1);

namespace App\Test\Engine\Integrity;

use App\Lib\Engine\Integrity\Integrity;
use App\Lib\Engine\Integrity\Normalize;
use App\Lib\Engine\Integrity\PageSnapshot;
use PHPUnit\Framework\TestCase;

final class ProvenanceTest extends TestCase
{
    /** @param list<string> $links */
    private function page(string $url, string $text, array $links = []): PageSnapshot
    {
        return new PageSnapshot($url, 1700000000, md5($text), $text, $links);
    }

    /**
     * @covers-rule R1
     */
    public function test_an_arabic_digit_phone_matches_its_latin_form(): void
    {
        $p = $this->page('https://a.example/p', 'Tel: ٠٥٢٢٣٤٥٦٧٨');
        $this->assertTrue(Integrity::onPage('0522345678', 'phone', $p));
        $this->assertSame('0522345678', Normalize::value('٠٥٢٢٣٤٥٦٧٨', 'phone'));
        $this->assertSame('0123456789', Normalize::value('۰۱۲۳۴۵۶۷۸۹', 'phone'));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_phone_with_country_code_matches_the_local_form(): void
    {
        $p = $this->page('https://a.example/p', 'Appelez le 05 22 34 56 78 ou le (05).22-34-56-79');
        $this->assertTrue(Integrity::onPage('+212 522 34 56 78', 'phone', $p, 'MA'));
        $this->assertTrue(Integrity::onPage('+212 522 34 56 79', 'phone', $p, 'MA'));
        $this->assertFalse(Integrity::onPage('+212 522 34 56 70', 'phone', $p, 'MA'));
        $this->assertFalse(Integrity::onPage('+212 522 34 56 78', 'phone', $p), 'no region: the national form names no country');
    }

    /**
     * @covers-rule R1
     */
    public function test_a_national_value_matches_the_international_form_on_the_page(): void
    {
        $p = $this->page('https://a.example/p', 'Tel. (+212) 5 22 34 56 78 et +212 (0)5 22 34 56 79');
        $this->assertTrue(Integrity::onPage('05 22 34 56 78', 'phone', $p, 'MA'));
        $this->assertTrue(Integrity::onPage('0522345679', 'phone', $p, 'MA'));
    }

    /**
     * The last nine digits are not the line: an area code or a country code that differs is another number.
     *
     * @covers-rule R1
     */
    public function test_a_phone_differing_only_before_its_last_nine_digits_is_refused(): void
    {
        $this->assertFalse(Integrity::onPage('+1 212 555 0123', 'phone', $this->page('https://a.example/p', 'Call (312) 555-0123')));
        $this->assertFalse(Integrity::onPage('+1 212 555 0123', 'phone', $this->page('https://a.example/p', 'Call (312) 555-0123'), 'US'));
        $this->assertTrue(Integrity::onPage('+1 312 555 0123', 'phone', $this->page('https://a.example/p', 'Call (312) 555-0123'), 'US'));
        $this->assertFalse(Integrity::onPage('+44 30 7946 0123', 'phone', $this->page('https://a.example/p', 'Tel +44 20 7946 0123')));
        $morocco = $this->page('https://a.example/p', 'Tel 05 22 34 56 78');
        $this->assertFalse(Integrity::onPage('+33 5 22 34 56 78', 'phone', $morocco, 'MA'));
        $this->assertTrue(Integrity::onPage('+212 5 22 34 56 78', 'phone', $morocco, 'MA'));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_number_of_a_short_numbering_plan_is_found_in_national_form(): void
    {
        $this->assertTrue(Integrity::onPage('+47 55 12 34 56', 'phone', $this->page('https://a.example/p', 'Telefon 55 12 34 56'), 'NO'));
        $this->assertTrue(Integrity::onPage('+49 6321 1234', 'phone', $this->page('https://a.example/p', 'Tel. 06321 1234'), 'DE'));
    }

    /**
     * @covers-rule R1
     */
    public function test_fullwidth_digits_on_the_page_are_read_as_a_phone(): void
    {
        $p = $this->page('https://a.example/p', 'Tel ０５ ２２ ３４ ５６ ７８');
        $this->assertTrue(Integrity::onPage('+212 522 34 56 78', 'phone', $p, 'MA'));
        $this->assertTrue(Integrity::onPage('0522345678', 'phone', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_phones_that_do_not_parse_need_equal_digits(): void
    {
        $this->assertTrue(Normalize::samePhone('12-34', '1234'));
        $this->assertFalse(Normalize::samePhone('112345678', '212345678'));
        $this->assertFalse(Normalize::samePhone('', ''));
        $this->assertNull(Normalize::e164('12345', 'FR'));
        $this->assertNull(Normalize::e164('0522345678'));
        $this->assertSame('+212522345678', Normalize::e164('0522345678', 'ma'));
        $this->assertSame('+212522345678', Normalize::e164('＋２１２ ５２２ ３４ ５６ ７８'));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_short_phone_needs_equal_digits(): void
    {
        $p = $this->page('https://a.example/p', 'Poste 12345678');
        $this->assertTrue(Integrity::onPage('1234-5678', 'phone', $p));
        $this->assertFalse(Integrity::onPage('5678', 'phone', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_url_matches_without_www_scheme_slash_or_utm(): void
    {
        $p = $this->page('https://a.example/p', 'rien', ['http://x.example/a']);
        $this->assertTrue(Integrity::onPage('https://www.x.example/a/?utm_source=z', 'url', $p));
        $this->assertSame('x.example/a', Normalize::value('https://www.X.Example/a/?utm_source=z#top', 'url'));
        $this->assertSame('x.example/a?id=3', Normalize::value('http://x.example/a/?utm_x=1&id=3&gclid=9&fbclid=8', 'url'));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_url_written_in_the_page_text_counts(): void
    {
        $p = $this->page('https://a.example/p', 'Visitez https://www.x.example/a pour plus');
        $this->assertTrue(Integrity::onPage('x.example/a', 'url', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_value_not_on_its_page_is_refused(): void
    {
        $p = $this->page('https://a.example/p', 'Clinique Dentaire du Parc');
        $this->assertFalse(Integrity::onPage('Clinique Atlas', 'name', $p));
        $this->assertTrue(Integrity::onPage('Dentaire du parc', 'name', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_an_email_matches_ignoring_case(): void
    {
        $p = $this->page('https://a.example/p', 'Ecrire a Contact@Clinique.Example');
        $this->assertTrue(Integrity::onPage('contact@clinique.example', 'email', $p));
        $this->assertFalse(Integrity::onPage('autre@clinique.example', 'email', $p));
    }

    /**
     * @covers-rule R2
     */
    public function test_a_link_the_page_does_not_contain_is_refused(): void
    {
        $p = $this->page('https://a.example/p', 'texte', ['https://a.example/contact']);
        $this->assertTrue(Integrity::linkOnPage('http://www.a.example/contact/', $p));
        $this->assertFalse(Integrity::linkOnPage('https://a.example/invented', $p));
    }

    /**
     * @covers-rule R2
     */
    public function test_a_link_only_in_the_text_is_not_a_page_link(): void
    {
        $p = $this->page('https://a.example/p', 'voir https://a.example/contact', []);
        $this->assertFalse(Integrity::linkOnPage('https://a.example/contact', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_text_matches_across_accents_case_and_nbsp(): void
    {
        $p = $this->page('https://a.example/p', "CLINIQUE\u{00A0}DENTAIRE\u{202F}d'Été");
        $this->assertTrue(Integrity::onPage('Clinique  Dentaire', 'text', $p));
        $this->assertTrue(Integrity::onPage("d'été", 'text', $p));
        $this->assertFalse(Integrity::onPage("d'ete", 'text', $p));
        $this->assertNotSame(Normalize::value('é', 'text'), Normalize::value('e', 'text'));
        $this->assertSame('abc', Normalize::value('ＡＢＣ', 'text'));
    }

    /**
     * @covers-rule R1
     */
    public function test_the_row_source_is_the_page_holding_most_values(): void
    {
        $profile = $this->page('https://a.example/profile', 'Tel 05 22 34 56 78 site https://x.example/a', ['https://x.example/a']);
        $listing = $this->page('https://a.example/listing', 'Clinique Dentaire');
        $url = Integrity::rowSource([
            'name' => ['Clinique Dentaire', 'name', $listing],
            'phone' => ['0522345678', 'phone', $profile],
            'website' => ['https://x.example/a', 'url', $profile],
        ]);
        $this->assertSame('https://a.example/profile', $url);
    }

    /**
     * @covers-rule R1
     */
    public function test_a_tie_prefers_the_page_with_the_name(): void
    {
        $listing = $this->page('https://a.example/listing', 'Clinique Dentaire');
        $profile = $this->page('https://a.example/profile', 'Tel 05 22 34 56 78');
        $url = Integrity::rowSource([
            'phone' => ['0522345678', 'phone', $profile],
            'name' => ['Clinique Dentaire', 'name', $listing],
        ]);
        $this->assertSame('https://a.example/listing', $url);
    }

    /**
     * @covers-rule R1
     */
    public function test_a_value_missing_from_its_page_does_not_count_toward_the_source(): void
    {
        $a = $this->page('https://a.example/a', 'rien');
        $b = $this->page('https://a.example/b', 'Tel 05 22 34 56 78');
        $url = Integrity::rowSource([
            'name' => ['Clinique Atlas', 'name', $a],
            'email' => ['x@y.example', 'email', $a],
            'phone' => ['0522345678', 'phone', $b],
        ]);
        $this->assertSame('https://a.example/b', $url);
    }

    /**
     * @covers-rule R1
     */
    public function test_a_number_is_not_found_inside_a_longer_number(): void
    {
        $p = $this->page('https://a.example/p', 'Fondee en 2015, 15 salles');
        $this->assertTrue(Integrity::onPage('15', 'number', $p));
        $this->assertFalse(Integrity::onPage('15', 'number', $this->page('https://a.example/q', 'Fondee en 2015')));
    }

    /**
     * A dot or a comma between digits is part of the number: 15 is not shown by 3.15, 15,5 or 1,015.
     *
     * @covers-rule R1
     */
    public function test_a_number_is_not_found_inside_a_decimal_or_grouped_number(): void
    {
        foreach (['Note 3.15 sur 5', 'Taux 15,5 %', 'Total 1,015 salariés', 'Capital 15.000 EUR', 'v15.2'] as $text) {
            $this->assertFalse(Integrity::onPage('15', 'number', $this->page('https://a.example/p', $text)), $text);
        }
        foreach (['15 salariés.', 'Effectif: 15.', 'pages 15, 16 et 17', '(15)', '15'] as $text) {
            $this->assertTrue(Integrity::onPage('15', 'number', $this->page('https://a.example/p', $text)), $text);
        }
        $this->assertTrue(Integrity::onPage('3.15', 'number', $this->page('https://a.example/p', 'Note 3.15 sur 5')));
        $this->assertFalse(Integrity::onPage('3.1', 'number', $this->page('https://a.example/p', 'Note 3.15 sur 5')));
        $this->assertTrue(Integrity::onPage('15', 'text', $this->page('https://a.example/p', 'Note 3.15 sur 5')), 'the text rule is unchanged');
    }

    /**
     * @covers-rule R1
     */
    public function test_a_short_name_is_not_found_inside_a_longer_word(): void
    {
        $this->assertFalse(Integrity::onPage('A', 'name', $this->page('https://a.example/p', 'Banane')));
        $this->assertFalse(Integrity::onPage('Al', 'name', $this->page('https://a.example/p', 'Alpha Calme')));
        $this->assertTrue(Integrity::onPage('Al', 'name', $this->page('https://a.example/p', 'Dr Al, dentiste')));
    }

    /**
     * @covers-rule R1
     */
    public function test_an_email_is_not_found_inside_a_longer_address(): void
    {
        $this->assertFalse(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', 'noinfo@x.example')));
        $this->assertFalse(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', 'info@x.example.fr')));
        $this->assertFalse(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', 'a.info@x.example')));
        $this->assertFalse(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', 'info@x.example-2')));
    }

    /**
     * @covers-rule R1
     */
    public function test_an_email_ending_a_sentence_still_matches(): void
    {
        $this->assertTrue(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', 'Ecrire a info@x.example. Merci')));
        $this->assertTrue(Integrity::onPage('info@x.example', 'email', $this->page('https://a.example/p', '(info@x.example)')));
    }

    /**
     * @covers-rule R2
     */
    public function test_a_link_is_not_matched_by_a_longer_path(): void
    {
        $p = $this->page('https://a.example/p', 'texte', ['https://x.example/ab']);
        $this->assertFalse(Integrity::linkOnPage('x.example/a', $p));
    }

    /**
     * @covers-rule R1
     */
    public function test_a_url_in_text_is_not_matched_by_a_longer_path(): void
    {
        $p = $this->page('https://a.example/p', 'voir https://x.example/ab pour plus');
        $this->assertFalse(Integrity::onPage('x.example/a', 'url', $p));
    }
}
