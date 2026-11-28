<?php

declare(strict_types=1);

namespace App\Test\Engine\Evidence;

use App\Lib\Engine\Evidence\ValueMatch;
use PHPUnit\Framework\TestCase;

/**
 * The value checks' normalisation (the evidence gate's and the head-to-head's source check): a value found on a page whatever
 * its case, accents, spacing, number format, date form, link form, or the way the page writes people's names.
 */
final class ValueMatchTest extends TestCase
{
    private static function on(string $value, string $page, string $column = 'Name', string $url = 'https://page.example/list', string $type = ''): string
    {
        return ValueMatch::check($value, $column, ValueMatch::page($page, $url), $type)[0];
    }

    /** @return array{0: string, 1: string} */
    private static function rule(string $value, string $page, string $column, string $type = ''): array
    {
        return ValueMatch::check($value, $column, ValueMatch::page($page, 'https://page.example/x'), $type);
    }

    public function test_a_count_the_page_abbreviates_is_found_to_the_abbreviations_precision(): void
    {
        $this->assertSame('found', self::on('3900', '{"stars":"3.9k","forks":"551"}', 'Stars', type: 'number'), 'a GitHub counter: 3.9k is 3,850 to 3,950');
        $this->assertSame(['found', 'abbreviation'], self::rule('3,912', 'Star 3.9k', 'Stars'));
        $this->assertSame('missing', self::on('4,100', 'Star 3.9k', 'Stars'));
        $this->assertSame('found', self::on('1,234,000', '1.2M subscribers', 'Subscribers'));
        $this->assertSame('missing', self::on('1,300,000', '1.2M subscribers', 'Subscribers'));
        $this->assertSame('found', self::on('214', '"stars":"214"', 'Stars'), 'a plain count stays exact');
        $this->assertSame('missing', self::on('215', '"stars":"214"', 'Stars'));
    }

    public function test_an_iso_date_or_datetime_is_found_written_in_words_in_the_battery_languages_and_back(): void
    {
        $this->assertSame(['found', 'date'], self::rule('2025-11-29T12:14:11.000Z', 'Latest release v2.1 · Nov 29, 2025', 'Latest release', 'date'));
        $this->assertSame('found', self::on('2025-11-29', 'Veröffentlicht am 29. November 2025', 'Latest release'));
        $this->assertSame('found', self::on('29/11/2025', 'publié le 29 novembre 2025', 'Date'));
        $this->assertSame('found', self::on('2027-06-04', 'sábado, 4 de junho de 2027', 'Dates'));
        $this->assertSame('found', self::on('December 3, 2025', '{"updated":"2025-12-03T10:00:00.000Z"}', 'Latest release'));
        $this->assertSame('missing', self::on('2025-11-29T12:14:11.000Z', 'Latest release · Nov 30, 2025', 'Latest release'));
        $this->assertSame('found', self::on('2027-06-04 to 2027-06-06', 'Festival: 4-6 June 2027, Lisbon', 'Dates'), 'every day of a range the page writes with one month');
        $this->assertSame('found', self::on('2027-07-08', 'July 7-9, 2027 at the park', 'Dates'));
        $this->assertSame('missing', self::on('2027-07-10', 'July 7-9, 2027 at the park', 'Dates'));
    }

    public function test_a_list_of_authors_is_found_by_their_surnames_however_the_page_writes_the_given_names(): void
    {
        $this->assertSame(['found', 'names'], self::rule('Ziyu Gong, Yihua Huang, Chengcui Mai', 'by Z. Gong, Y. Huang and C. Mai (2025)', 'Authors'));
        $this->assertSame('found', self::on('Huang, Yizheng; Huang, Jimmy', 'Yizheng Huang and Jimmy X. Huang', 'Authors'), 'written surname first');
        $this->assertSame('found', self::on('Jiwoong Sohn, Yein Park, Chanwoong Yoon, Sihyeon Park, Hyeon Hwang', 'Sohn J, Park Y, Yoon C, Park S', 'Authors'), 'four of five');
        $this->assertSame('missing', self::on('Jiwoong Sohn, Yein Park, Chanwoong Yoon, Sihyeon Park, Hyeon Hwang', 'Sohn et al. (2025)', 'Authors'));
        $this->assertSame('missing', self::on('Ziyu Gong, Yihua Huang, Chengcui Mai', 'by Z. Gong and Y. Huang', 'Authors'), 'three or fewer: every one');
        $this->assertSame('missing', self::on('Arabic, Farsi', 'Beratung auf Arabisch', 'Languages'), 'a column of no people is no list of names');
    }

    public function test_a_price_is_found_by_its_figures_whatever_words_say_its_basis(): void
    {
        $this->assertSame(['found', 'price'], self::rule('€29/month, billed annually', 'Pro plan: €29 per month', 'Cheapest paid plan (per month)'));
        $this->assertSame('found', self::on('ab 4,90 € pro 100 g', 'Sencha Bio 100g 4,90 €', 'Price of 100 g green tea (EUR)'));
        $this->assertSame('found', self::on('from $9 per seat, excl. VAT', 'Starter $9', 'Price', type: 'price'));
        $this->assertSame('missing', self::on('€31/month, billed annually', 'Pro plan: €29 per month', 'Cheapest paid plan (per month)'));
        $this->assertSame('found', self::on('$164K–$230K a year', 'Salary: 164,000 - 230,000 USD per year', 'Salary range'));
    }

    public function test_a_table_whose_cells_run_together_is_read_with_its_figures_and_words_apart(): void
    {
        // testbericht.de's comparison as read (battery run 3): its rank against the brand, "ab" against the price.
        $page = '| 1Roborock S7 Pro Ultra | 1,7 | ab564,00 |' . "\n" . '| 2Dreame L20 Ultra | 1,8 | ab599,00 |';
        $this->assertSame('found', self::on('Dreame', $page, 'Brand'));
        $this->assertSame('found', self::on('L20 Ultra', $page, 'Model'));
        $this->assertSame('found', self::on('599.00', $page, 'Price (EUR)'));
        $this->assertSame('missing', self::on('Ecovacs', $page, 'Brand'));
    }

    public function test_a_country_or_a_city_is_found_in_any_of_its_names(): void
    {
        $this->assertSame(['found', 'place'], self::rule('Germany', 'Ihr Teeladen in Deutschland seit 1982', 'Country'));
        $this->assertSame('found', self::on('Copenhagen', 'Refshalevej 173C, 1432 København K', 'City'));
        $this->assertSame('found', self::on('Lisbon', 'Festival em Lisboa, 4 a 6 de junho', 'Town'));
        $this->assertSame('found', self::on('United States', 'only one U.S. restaurant is recognized', 'Country'), 'a dotted abbreviation names it');
        $this->assertSame('missing', self::on('United States', 'tell us about your favourite restaurant', 'Country'), 'the word "us" does not');
        $this->assertSame('missing', self::on('India', 'Airmeet: the virtual events platform for hosts everywhere', 'Country'));
    }

    public function test_a_link_is_found_by_its_site_whatever_its_scheme_www_and_path(): void
    {
        $this->assertSame('found', self::on('http://www.teespeicher.de/', 'website: https://teespeicher.de/shop/', 'Website'));
        $this->assertSame('found', self::on('teespeicher.de/kontakt', 'see https://www.teespeicher.de', 'Shop site', type: 'url'), 'a url column whatever its name');
        $this->assertSame('missing', self::on('https://alchemist.dk', 'Alchemist, Refshalevej 173C (two stars)', 'Website'));
    }

    public function test_a_phrase_whatever_its_case_accents_spacing_and_marks(): void
    {
        $this->assertSame('found', self::on('Kødbyens Fiskebar', "## KODBYENS   fiskebar\nFlæsketorvet 100"));
        $this->assertSame('found', self::on('Café de Flore', 'the cafe de flore, Paris'));
        $this->assertSame('found', self::on("Restaurant  Barr", '**Restaurant Barr** (1 star)'));
        $this->assertSame('missing', self::on('Geranium', 'Noma, Alchemist, Jordnær'));
    }

    public function test_a_price_in_another_format(): void
    {
        $this->assertSame('found', self::on('€1,299.00', 'Preis: 1.299,00 €', 'Price (EUR)'));
        $this->assertSame('found', self::on('12,50 €', 'only €12.5 for 100g', 'Price of 100 g green tea (EUR)'));
        $this->assertSame('found', self::on('12.90 EUR', 'Sencha 100 g 12,90€', 'Price'));
        $this->assertSame('found', self::on('1 299 €', 'EUR 1299', 'Price'));
        $this->assertSame('missing', self::on('12.90 EUR', 'Sencha 100 g 13,90€', 'Price'));
        $this->assertSame('found', self::on('$8 per user per month', 'Plus: $8 / user / month, billed yearly', 'Starting price per user per month (USD)'));
    }

    public function test_a_count_to_the_precision_it_is_written_in(): void
    {
        $this->assertSame('found', self::on('1.2M', '1,234,567 subscribers', 'Subscribers'));
        $this->assertSame('found', self::on('1,200,000', 'James Hoffmann 1.2M subscribers', 'Subscribers'));
        $this->assertSame('found', self::on('350K', '350,000 abonnés', 'Subscribers'));
        $this->assertSame('found', self::on('3,100', 'Star 3.1k', 'Stars'));
        $this->assertSame('missing', self::on('2.5M', '1.2M subscribers', 'Subscribers'));
        $this->assertSame('found', self::on('1,5 Mio.', '1.5 million subscribers', 'Subscribers'));
    }

    public function test_dates_written_with_numbers_or_month_names_in_the_battery_languages(): void
    {
        $this->assertSame('found', self::on('2027-06-04', 'Saturday 4 June 2027', 'Dates'));
        $this->assertSame('found', self::on('04/06/2027', 'le 4 juin 2027', 'Dates'));
        $this->assertSame('found', self::on('June 4-6, 2027', '4 - 6 junho 2027, Lisboa', 'Dates'));
        $this->assertSame('missing', self::on('2027-07-04', 'Saturday 4 June 2027', 'Dates'));
    }

    public function test_a_link_by_its_site_or_on_a_platform_by_its_path(): void
    {
        $this->assertSame('found', self::on('https://www.teahouse.de/', 'Visit [TeaHouse](https://teahouse.de/shop)', 'Website'));
        $this->assertSame('found', self::on('teahouse.de', 'our shop', 'Website', 'https://www.teahouse.de/about'), 'the page is the site itself');
        $this->assertSame('found', self::on('https://acme.io', 'Contact: hello@acme.io', 'Website'), 'its domain written on the page');
        $this->assertSame('missing', self::on('https://other.de', 'Visit [TeaHouse](https://teahouse.de/shop)', 'Website'));
        $this->assertSame('found', self::on('https://github.com/camelot-dev/camelot', 'see [repo](https://github.com/camelot-dev/camelot/releases)', 'Repository'));
        $this->assertSame('found', self::on('https://github.com/camelot-dev/camelot', 'pip install camelot-dev/camelot', 'Repository'), 'owner/name written on the page');
        $this->assertSame('missing', self::on('https://github.com/camelot-dev/camelot', 'see [other](https://github.com/jsvine/pdfplumber)', 'Repository'), 'another repository of the platform');
        $this->assertSame('found', self::on('https://www.youtube.com/@jameshoffmann', 'James Hoffmann @jameshoffmann 2.3M subscribers', 'Channel link'));
        $this->assertSame('found', self::on('https://arxiv.org/abs/2312.10997v5', 'Retrieval-Augmented Generation for LLMs: A Survey arXiv:2312.10997', 'Link'));
    }

    public function test_an_address_by_its_number_and_street_and_a_long_text_by_most_of_its_words(): void
    {
        $this->assertSame('found', self::on('Strandgade 93, 1401 København K', 'Strandgade 93 · 1401 Copenhagen', 'Address'));
        $this->assertSame('missing', self::on('Strandgade 95, 1401 København K', 'Strandgade 93 · 1401 Copenhagen', 'Address'));
        $this->assertSame('found', self::on('Go, Kubernetes, PostgreSQL, gRPC, AWS', 'You know Go and Kubernetes; PostgreSQL and gRPC experience', 'Requirements'), 'four of five words');
        $this->assertSame('missing', self::on('Go, Kubernetes, Kafka, Rust', 'You know Go and Kubernetes', 'Requirements'), 'two of four');
    }

    /**
     * A currency column's code is on a page that writes its sign (the golden offers cases: "GBP" on a page of "£989.00"), or
     * its code for a sign; a bare "$" shows a dollar, whichever one (app/Config/currency_signs.json, shared). A name that only
     * holds a code is no currency.
     */
    public function test_a_currency_is_found_by_its_code_or_a_sign_that_names_it(): void
    {
        $this->assertSame(['found', 'currency'], self::rule('GBP', 'Offers: Mobile Mart | £989.00', 'currency'));
        $this->assertSame('found', self::on('EUR', 'Preis: 4,90 €', 'Währung'));
        $this->assertSame('found', self::on('gbp', 'Contract £44.50/mth', 'currency'), 'a value\'s code in any case');
        $this->assertSame('found', self::on('US$', 'Total 1,067.96 USD', 'currency'), 'a sign, the page its code');
        $this->assertSame('found', self::on('CAD', 'Price: C$1,299', 'currency'));
        $this->assertSame('found', self::on('USD', 'Nova 7 Pro 256GB Deep Blue. $1,099.99. In stock.', 'currency'), 'a bare $: a dollar');
        $this->assertSame('found', self::on('SEK', 'Pris: 1 299 kr', 'currency'));
        $this->assertSame('missing', self::on('GBP', 'Nova 7 Pro 256GB Deep Blue. $1,099.99. In stock.', 'currency'));
        $this->assertSame('missing', self::on('USD', 'Price: C$1,299', 'currency'), 'a Canadian dollar is not a bare $');
        $this->assertSame('missing', self::on('EUR', 'Contract £44.50/mth', 'currency'));
        $this->assertSame('missing', self::on('EUR Logistics', 'Shipping from 4,90 €', 'Company'), 'a name that holds a code is no currency');
    }

    /** A name in a script written without spaces (Japanese, Chinese, Thai) is on a page that runs it into its sentence. */
    public function test_a_name_in_a_script_without_spaces_is_found_run_into_its_sentence(): void
    {
        $page = "東京の展示会 2027年\n\n東京建材フェア — 2026年5月1日 — 東京\n東京精密機械展は2027年6月12日に東京で開催、入場料3,000円 — https://seimitsu-ten.test";
        $this->assertSame(['found', 'phrase'], self::rule('東京精密機械展', $page, '名前'));
        $this->assertSame('found', self::on('東京建材フェア', $page, '名前'));
        $this->assertSame('missing', self::on('東京国際食品産業展', $page, '名前'));
        $this->assertSame('missing', self::on('Robo', 'Tokyo Robotics Expo', 'Name'), 'a word of a script with spaces still needs its bounds');
    }

    public function test_a_yes_or_a_no_is_never_checked_and_an_empty_value_is_none(): void
    {
        $this->assertSame(['unchecked', 'yes or no'], ValueMatch::check('Yes', 'Free plan', ValueMatch::page('anything', 'https://a.example')));
        $this->assertSame('unchecked', self::on('nein', 'x', 'Free plan'));
        $this->assertSame('unchecked', self::on('n/a', 'x', 'Stand'));
    }

    public function test_numbers_are_read_in_either_decimal_form(): void
    {
        $values = static fn(string $t, bool $g): array => array_column(ValueMatch::numbers($t, $g), 'value');
        $this->assertSame([50.0, 0.005], array_column(ValueMatch::numbers('3.9k', true), 'tolerance'), 'an abbreviation is written to half its last digit');
        $this->assertSame([1299.0], $values('1.299,00 €', false));
        $this->assertSame([1299.0], $values('$1,299.00', false));
        $this->assertSame([1234.0, 1.234], $values('1.234', true), 'a page gives both readings of an ambiguous figure');
        $this->assertSame([1234.0], $values('1.234', false));
        $this->assertSame([2200.0, 2.2], $values('2.2k', true));
        $this->assertSame([1401.0], $values('1401 K', false), 'a one-letter unit only against its figure');
    }
}
