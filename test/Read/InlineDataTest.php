<?php
namespace App\Test\Read;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Read\HtmlText;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Read\{InlineData, InlineKeys};
use PHPUnit\Framework\TestCase;

/**
 * Data a page holds only in its inline scripts reaches the reading LLM's text view, when its keys
 * name a field the schema wants and the value fits the field's type. The fixture is shaped like a
 * listing page a search read (all data fictional): its entries' phones are in an app-state object
 * assigned in script, nowhere in the page text.
 */
final class InlineDataTest extends TestCase
{
    private static function fixture(): string
    {
        return (string) file_get_contents(__DIR__ . '/../fixtures/inline_data/listing_app_state.html');
    }

    /** @return list<Field> */
    private static function contactSchema(): array
    {
        return [new Field('name', 'string', role: 'identity'), new Field('phone', 'phone', role: 'contact'), new Field('website', 'url', role: 'contact')];
    }

    public function test_phones_held_in_an_app_state_object_reach_the_html_text_view(): void
    {
        $html = self::fixture();
        $this->assertStringNotContainsString('+212500000101', strip_tags(preg_replace('#<script\b.*?</script>#is', '', $html)), 'not in the page text');

        $text = HtmlText::from($html, 'https://dir.example/list', schema: self::contactSchema());

        $this->assertStringContainsString('full_name: Dr. Alma Testa | phone_number: +212500000101 | profile_url: https://www.directory.example/en/specialist/sampleville/alma-testa', $text, 'with its entry');
        $this->assertStringContainsString('full_name: Dr. Bruno Fictif | phone_number: +212500000202', $text);
        $this->assertStringContainsString('full_name: Clinique Exemple Nord | phone_number: +212600000303', $text);
        $this->assertStringNotContainsString('picture', $text, 'only wanted, identity and link keys');
        $this->assertStringNotContainsString('full_address', $text, 'no field of the schema wants it');
        $this->assertStringContainsString('+212500000101', LlmExtractor::htmlToText($html, '', self::contactSchema()), 'the HTML fallback without markdown too');
        $this->assertStringContainsString('full_address: Residence Exemple', HtmlText::from($html, schema: [...self::contactSchema(), new Field('address', 'string', role: 'contact')]), 'an address field wants it');
    }

    public function test_a_price_held_in_an_app_state_object_is_kept_with_its_currency(): void
    {
        $schema = [new Field('product_name', 'string', role: 'identity'), new Field('price', 'price')];
        $html = '<html><body><div id="app"></div><script>window.__STATE__ = {"catalog":{"items":['
            . '{"id":"x1","product_name":"Widget One","price":129.99,"currency":"EUR","thumb":"w1.png"},'
            . '{"id":"x2","product_name":"Widget Two","salePrice":"89,00 €"},'
            . '{"id":"x3","product_name":"Widget Three","price":"on request"},'
            . '{"id":"x4","product_name":"Widget Four","amount":12}'
            . ']},"cart":{"count":0}};</script></body></html>';

        $this->assertSame([
            'product_name: Widget One | price: 129.99 | currency: EUR',
            'product_name: Widget Two | salePrice: 89,00 €',
        ], InlineData::lines($html, $schema), 'a price has a number and a currency, in the value or beside it');
    }

    public function test_a_captcha_site_key_and_an_api_url_are_not_kept(): void
    {
        // Shaped like a page's framework state: settings with generic words (site, url, web) only.
        $html = '<script id="__NEXT_DATA__" type="application/json">{"props":{"settings":{'
            . '"system__friendlyCaptchaSiteKey":"FCMK0000000TEST0","siteKey":"6Lc0000000000000000000000000000000000000",'
            . '"apiUrl":"https://api.captcha.example/v1/verify","web":"https://cdn.example.net/","site_name":"Example Directory"}},'
            . '"page":"/list","query":{"page":"8"}}</script>'
            . '<script>window.cfg = {"url":"https://www.directory.example/list","site":"main","name":"Example Directory"};</script>';

        $this->assertSame([], InlineData::lines($html, self::contactSchema()));
        $this->assertSame([], InlineData::lines($html), 'nor without a schema');
    }

    public function test_a_kept_value_must_fit_its_field_type(): void
    {
        $schema = [...self::contactSchema(), new Field('email', 'email'), new Field('opened', 'date')];
        $html = '<script type="application/json">[' . implode(',', [
            '{"name":"A","phone":"call us"}',
            '{"name":"B","email":"not-an-email"}',
            '{"name":"C","website":"/relative/page"}',
            '{"name":"D","opened":"soon"}',
            '{"name":"E","phone":"0522-000000","email":"e@mail.example","website":"https://e.example","opened":"2024-03-01"}',
        ]) . ']</script>';

        $this->assertSame(['name: E | phone: 0522-000000 | email: e@mail.example | website: https://e.example | opened: 2024-03-01'], InlineData::lines($html, $schema));
    }

    public function test_json_ld_and_json_blocks_are_read_and_other_scripts_skipped(): void
    {
        $html = '<html><body><p>Clinic</p>'
            . '<script type="application/ld+json">{"@type":"Dentist","name":"Clinic One","telephone":"+1 555 0100","image":"x.png"}</script>'
            . '<script type="application/json" id="state">{"props":{"items":[{"nombre":"Clínica Dos","telefono":"+34 600 000 000"}]}}</script>'
            . '<script>var x = {tel: false}; if (a == {}) {} window.cfg = {"theme":"dark"};</script>'
            . '</body></html>';

        $this->assertSame(['name: Clinic One | telephone: +1 555 0100', 'nombre: Clínica Dos | telefono: +34 600 000 000'], InlineData::lines($html, self::contactSchema()));
        $keys = new InlineKeys(self::contactSchema());
        $this->assertSame('phone', $keys->check('mobilePhone'));
        $this->assertSame('url', $keys->check('websiteUrl'));
        $this->assertNull($keys->check('apiUrl'));
        $this->assertNull($keys->check('picture'));
        $this->assertSame('email', (new InlineKeys())->check('e-mail'));
        $this->assertNull((new InlineKeys([new Field('name', 'string', role: 'identity'), new Field('phone', 'phone')]))->check('e-mail'), 'only the fields the schema wants');
        $this->assertSame('', InlineData::text('<p>no scripts</p>'));
    }

    public function test_a_product_offer_keeps_its_price_with_the_currency_and_the_product_name(): void
    {
        $schema = [new Field('product_name', 'string', role: 'identity'), new Field('price', 'price')];
        $html = '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Product","name":"Laptop One","sku":"L1",'
            . '"offers":{"@type":"Offer","price":"999.00","priceCurrency":"EUR","availability":"https://schema.org/InStock"}}</script>';

        $this->assertSame(['name: Laptop One | price: 999.00 | priceCurrency: EUR'], InlineData::lines($html, $schema),
            'priceCurrency is the price\'s companion, and the Offer carries its product\'s name');
    }

    public function test_a_music_event_keeps_its_date_and_its_offer_under_its_name(): void
    {
        $schema = [new Field('event_name', 'string', role: 'identity'), new Field('start_date', 'date'), new Field('ticket_price', 'price')];
        $html = '<script type="application/ld+json">{"@type":"MusicEvent","name":"Night Concert","startDate":"2025-07-01T20:00",'
            . '"location":{"@type":"Place","name":"Sample Hall","address":"1 Test Street"},'
            . '"organizer":{"@type":"Organization","name":"Sample Promotions","url":"https://promo.example"},'
            . '"offers":[{"@type":"Offer","price":"25","priceCurrency":"GBP"}]}</script>';

        $this->assertSame([
            'name: Night Concert | startDate: 2025-07-01T20:00',
            'name: Night Concert | price: 25 | priceCurrency: GBP',
        ], InlineData::lines($html, $schema));
    }

    public function test_a_job_posting_keeps_its_nested_salary_for_the_field_its_key_names(): void
    {
        $schema = [new Field('job_title', 'string', role: 'identity'), new Field('salary', 'price'), new Field('company', 'string')];
        $html = '<script type="application/ld+json">{"@type":"JobPosting","title":"Data Engineer","datePosted":"2025-01-02",'
            . '"baseSalary":{"@type":"MonetaryAmount","currency":"USD","value":{"@type":"QuantitativeValue","minValue":90000,"maxValue":120000,"unitText":"YEAR"}},'
            . '"hiringOrganization":{"@type":"Organization","name":"Acme Sample","sameAs":"https://acme.example"}}</script>';

        $this->assertSame(['title: Data Engineer | baseSalary: USD 90000 120000'], InlineData::lines($html, $schema), 'salary is the last word of baseSalary');
    }

    public function test_a_scholarly_article_keeps_its_authors_and_date(): void
    {
        $schema = [new Field('title', 'string', role: 'identity'), new Field('authors', 'string'), new Field('published', 'date')];
        $html = '<script type="application/ld+json">{"@type":"ScholarlyArticle","headline":"A Sample Study","datePublished":"2024-05-02",'
            . '"author":[{"@type":"Person","name":"Ana Sample"},{"@type":"Person","name":"Ben Example"}],'
            . '"publisher":{"@type":"Organization","name":"Sample Press"}}</script>';

        $this->assertSame(['headline: A Sample Study | datePublished: 2024-05-02 | author: Ana Sample; Ben Example'], InlineData::lines($html, $schema),
            'author names the authors field (singular), its people\'s names are its value');
    }

    public function test_type_checks_reject_dates_as_phones_unknown_currencies_and_loosely_named_text(): void
    {
        $schema = [new Field('name', 'string', role: 'identity'), new Field('phone', 'phone'), new Field('price', 'price'),
            new Field('address', 'string'), new Field('open_now', 'boolean')];
        $html = '<script type="application/json">[' . implode(',', [
            '{"name":"A","phone":"2024-03-01"}',
            '{"name":"B","tel":"1700000000"}',
            '{"name":"C","price":"10 ABC"}',
            '{"name":"D","streetName":"Long Road"}',
            '{"name":"E","price":"10 USD","address":"2 Short Road","openNow":"oui"}',
        ]) . ']</script>';

        $this->assertSame(['name: E | price: 10 USD | address: 2 Short Road | openNow: oui'], InlineData::lines($html, $schema));
    }

    public function test_data_attribute_and_yes_no_words_are_data(): void
    {
        $synonyms = json_decode((string) file_get_contents(__DIR__ . '/../../app/Config/field_synonyms.json'), true);
        $this->assertSame($synonyms['data_attributes'], InlineKeys::dataAttributeWords());
        $this->assertContains('whatsapp', $synonyms['data_attributes']);
        $this->assertStringContainsString('+1 555 0100', HtmlText::from('<a data-whatsapp-number="+1 555 0100">Chat</a>'));
        $this->assertTrue(InlineKeys::fits('boolean', 'nein'));
        $this->assertFalse(InlineKeys::fits('boolean', 'maybe'));
    }

    public function test_scanning_is_bounded_and_lines_are_capped(): void
    {
        // A bundled library-sized script is not scanned for assigned objects.
        $big = '<script>window.d = {"name":"A","phone":"+1 555 0101"};' . str_repeat('/* padding */', 40000) . '</script>';
        $this->assertGreaterThan(500000, strlen($big));
        $this->assertSame([], InlineData::lines($big));

        // An object with many long contact-like values makes one line of at most 600 characters.
        $many = [];
        foreach (['streetAddress', 'fullAddress', 'postalAddress', 'street', 'adresse', 'direccion'] as $k) { $many[$k] = str_repeat('x', 250); }
        $line = InlineData::lines('<script type="application/ld+json">' . json_encode($many) . '</script>')[0];
        $this->assertSame(600, mb_strlen($line));

        // A template literal's braces don't throw the object scan off.
        $tpl = '<script>var t = `}{`; window.d = {"name":"B","phone":"+1 555 0102","tpl":"`}`"};</script>';
        $this->assertSame(['name: B | phone: +1 555 0102'], InlineData::lines($tpl));
    }
}
