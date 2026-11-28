<?php
namespace Test\Read;

use App\Lib\Harvester\Read\Traceability;
use PHPUnit\Framework\TestCase;

/** A value read from a page must be found in that page's text: phones by digits, emails and sites by their text, names by their words. */
final class TraceabilityTest extends TestCase
{
    private const TYPES = ['name' => 'string', 'phone' => 'phone', 'email' => 'email', 'website' => 'url', 'note' => 'string'];

    private const PAGE = '<html><body><h1>Atelier B&eacute;nali &amp; Fils</h1><p>T&eacute;l : 05 22 36-08 90</p>'
        . '<a href="tel:+212661234567">Call</a><a href="mailto:contact@benali.example">mail</a>'
        . '<a href="https://www.benali-atelier.example/">site</a></body></html>';

    public function test_values_the_page_shows_are_traceable_whatever_their_form(): void
    {
        $values = ['name' => 'Atelier Benali et Fils', 'phone' => '+212522360890', 'email' => 'Contact@Benali.example', 'website' => 'http://benali-atelier.example', 'note' => 'anything'];
        $this->assertSame([], Traceability::untraced($values, self::TYPES, 'name', self::PAGE));
        $this->assertSame([], Traceability::untraced(['phone' => '06 61 23 45 67'], self::TYPES, 'name', self::PAGE), 'a tel: link counts');
    }

    public function test_values_the_page_does_not_show_are_untraced(): void
    {
        $values = ['name' => 'Clinique Horizon Sud', 'phone' => '+212 5 37 76 01 76', 'email' => 'info@other.example', 'website' => 'https://other.example'];
        $this->assertSame(['name', 'phone', 'email', 'website'], Traceability::untraced($values, self::TYPES, 'name', self::PAGE));
    }

    public function test_an_empty_page_traces_nothing_and_says_so(): void
    {
        $this->assertNull(Traceability::untraced(['phone' => '0522360890'], self::TYPES, 'name', ''), 'no page text: not checked');
    }

    public function test_a_stub_page_is_told_apart(): void
    {
        $this->assertTrue(Traceability::isStub('<html><body><p>Nous utilisons des cookies. Accepter</p></body></html>'));
        $this->assertFalse(Traceability::isStub(str_repeat('<p>Atelier Benali, 12 rue X, Casablanca. Horaires du lundi au samedi.</p>', 20)));
    }

    public function test_text_is_compared_as_read_whatever_the_markup_digits_or_email_protection(): void
    {
        $types = ['name' => 'string', 'phone' => 'phone', 'email' => 'email'];
        $split = '<p>T&eacute;l : <span>05</span><span>22</span> <b>12 34</b><i>56</i></p>';
        $this->assertSame([], Traceability::untraced(['phone' => '+212522123456'], $types, 'name', $split), 'a number split by tags');
        $this->assertSame([], Traceability::untraced(['phone' => '0522123456'], $types, 'name', '<p>هاتف: ٠٥٢٢١٢٣٤٥٦</p>'), 'Arabic-Indic digits');
        $this->assertSame([], Traceability::untraced(['phone' => '0522123456'], $types, 'name', '<p>تلفن: ۰۵۲۲۱۲۳۴۵۶</p>'), 'Extended Arabic-Indic digits');
        // Cloudflare email protection: the first byte is the key every other byte is XOR-ed with.
        $mail = 'info@benali.example';
        $key = 0x5a;
        $hex = sprintf('%02x', $key) . implode('', array_map(static fn(string $ch): string => sprintf('%02x', ord($ch) ^ $key), str_split($mail)));
        $cf = '<a href="/cdn-cgi/l/email-protection" class="__cf_email__" data-cfemail="' . $hex . '">[email&#160;protected]</a>';
        $this->assertSame([], Traceability::untraced(['email' => 'Info@Benali.example'], $types, 'name', $cf), 'a protected email decoded');
    }

    public function test_a_name_is_traced_by_its_own_words_not_its_generic_ones(): void
    {
        $types = ['name' => 'string'];
        $page = '<h2>Dr. Amina Benali</h2><p>Chirurgien-dentiste</p>';
        $this->assertSame([], Traceability::untraced(['name' => 'Cabinet Dentaire Dr Amina Benali'], $types, 'name', $page));
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Cabinet Dentaire Dr Karim Tazi'], $types, 'name', $page), 'another person');
        $listing = str_repeat('<li>Cabinet Dentaire Atlas</li>', 6) . '<li>Cabinet Dentaire Nour</li>';
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Cabinet Dentaire Horizon'], $types, 'name', $listing), "the page's own repeated words are not enough");
    }

    public function test_a_name_is_traced_only_as_written_or_by_words_that_stand_together_on_the_page(): void
    {
        $types = ['name' => 'string'];
        $list = '<ul>';
        foreach (['Amina Tazi', 'Karim Benali', 'Youssef Alaoui', 'Amina Idrissi', 'Omar Benali', 'Amina Chraibi', 'Hassan Benali', 'Amina Fassi', 'Rachid Benali', 'Leila Benali'] as $n) {
            $list .= "<li>Cabinet Dentaire Dr $n - Casablanca</li>";
        }
        $list .= '</ul>';
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Cabinet Dentaire Dr Amina Benali'], $types, 'name', $list), 'words of two other entries');
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Cabinet Dentaire Casablanca'], $types, 'name', $list), 'the page words, not as written there');
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Dr Karim Alaoui'], $types, 'name', $list));
        $this->assertSame([], Traceability::untraced(['name' => 'Dr Karim Benali'], $types, 'name', $list));
        $this->assertSame([], Traceability::untraced(['name' => 'Benali Amina'], $types, 'name', '<h1>Dr. Amina Benali</h1>'), 'two words in either order');
        $this->assertSame([], Traceability::untraced(['name' => 'Benali'], $types, 'name', '<h1>Ben<b>ali</b></h1>'), 'a word split by an inline tag');
    }

    public function test_an_unquoted_attribute_value_counts(): void
    {
        $this->assertSame([], Traceability::untraced(['phone' => '+212522123456'], ['phone' => 'phone'], null, '<a href=tel:+212522123456>Call</a>'));
    }

    public function test_a_consent_wall_is_a_stub(): void
    {
        $this->assertTrue(Traceability::isStub('<html><body><h2>Your privacy</h2><p>' . str_repeat('We and our partners use cookies to store and access information on your device. ', 9) . '</p><button>Accept all</button><button>Reject all</button></body></html>'));
    }

    protected function tearDown(): void
    {
        \App\Lib\Harvester\Language\TextUnits::useIcu(null);
    }

    /** @return array<string, array{0: ?bool}> */
    public static function breakers(): array
    {
        return ['ICU word breaker' => [true], 'script-change fallback' => [false]];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('breakers')]
    public function test_a_name_written_with_no_spaces_is_traced_in_a_page_that_runs_it_into_its_sentence(bool $icu): void
    {
        \App\Lib\Harvester\Language\TextUnits::useIcu($icu);
        $types = ['name' => 'string'];
        $page = '<p>渋谷区の田中歯科医院です。電話：03-1234-5602</p>';
        $this->assertSame([], Traceability::untraced(['name' => '田中歯科医院'], $types, 'name', $page));
        $this->assertSame([], Traceability::untraced(['name' => '田中歯科'], $types, 'name', $page));
        $this->assertSame(['name'], Traceability::untraced(['name' => '山田歯科'], $types, 'name', $page), 'another clinic is not on the page');
        $this->assertSame(['name'], Traceability::untraced(['name' => '山田'], $types, 'name', $page), 'a two-character name is checked, not passed unseen');
    }

    public function test_arabic_and_accented_names_are_traced_as_before(): void
    {
        $types = ['name' => 'string'];
        $this->assertSame([], Traceability::untraced(['name' => 'الدكتور أحمد بنعلي'], $types, 'name', '<li>عيادة الدكتور أحمد بنعلي للأسنان</li>'));
        $this->assertSame([], Traceability::untraced(['name' => 'Café de la Gare'], $types, 'name', '<h2>Cafe de la Gare</h2>'));
        $this->assertSame(['name'], Traceability::untraced(['name' => 'Café du Port'], $types, 'name', '<h2>Cafe de la Gare</h2>'));
    }
}
