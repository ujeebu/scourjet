<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, DataApis, RecordMapper};
use PHPUnit\Framework\TestCase;

/**
 * A data API's records as candidate rows (Engine\DataApi\RecordMapper), read from TED's recorded answers: each column of the search
 * gets the field its name says, of a type it can hold; every value comes from the record alone (multilingual: the request's
 * language, else English, else any; lot lists as the description says; codes as names); the row's provenance names the record as
 * each value's source, with its own page as the row's link.
 */
final class RecordMapperTest extends TestCase
{
    private const TENDERS = [['name' => 'tender_title', 'type' => 'text', 'required' => true, 'role' => 'identity'], ['name' => 'buyer', 'type' => 'text'],
        ['name' => 'estimated_value', 'type' => 'price'], ['name' => 'deadline', 'type' => 'date'], ['name' => 'link', 'type' => 'url']];

    private static function ted(): ApiDescription
    {
        return DataApis::installed()->get('ted');
    }

    /** One recorded notice by its publication number. @return array<string, mixed> */
    private static function notice(string $tape, string $number): array
    {
        foreach (self::ted()->records(TapeTransport::answer($tape)) as $r) {
            if (($r['publication-number'] ?? '') === $number) { return $r; }
        }
        self::fail("no notice $number in $tape");
    }

    public function test_the_search_s_columns_get_the_fields_their_names_say_in_any_of_the_buyers_languages(): void
    {
        $this->assertSame(['tender_title' => 'title', 'buyer' => 'buyer', 'estimated_value' => 'estimated_value', 'deadline' => 'deadline', 'link' => 'link'],
            (new RecordMapper(self::ted(), self::TENDERS))->columns());
        $es = [['name' => 'Licitación', 'type' => 'text'], ['name' => 'Organismo', 'type' => 'text'], ['name' => 'Fecha límite', 'type' => 'text'],
            ['name' => 'Presupuesto (EUR)', 'type' => 'number'], ['name' => 'Enlace', 'type' => 'text'], ['name' => 'País', 'type' => 'text']];
        $this->assertSame(['Licitación' => 'title', 'Organismo' => 'buyer', 'Fecha límite' => 'deadline', 'Presupuesto (EUR)' => 'estimated_value', 'Enlace' => 'link',
            'País' => 'buyer_country'], (new RecordMapper(self::ted(), $es, 'es'))->columns());
        $fr = [['name' => 'Objet', 'type' => 'text'], ['name' => 'Acheteur', 'type' => 'text'], ['name' => 'Date limite', 'type' => 'date'],
            ['name' => 'Valeur estimée', 'type' => 'price'], ['name' => 'Lien', 'type' => 'url'], ['name' => 'Notice number', 'type' => 'text'], ['name' => 'Buyer country', 'type' => 'text']];
        $this->assertSame(['Objet' => 'title', 'Acheteur' => 'buyer', 'Date limite' => 'deadline', 'Valeur estimée' => 'estimated_value', 'Lien' => 'link',
            'Notice number' => 'notice_number', 'Buyer country' => 'buyer_country'], (new RecordMapper(self::ted(), $fr, 'fr'))->columns(), 'the longest words win');
        // Types: a url column takes only a url, a date column only a day, a number column only an amount; a column no field fits stays empty.
        $typed = [['name' => 'name', 'type' => 'text', 'role' => 'identity'], ['name' => 'title_url', 'type' => 'url'], ['name' => 'deadline', 'type' => 'number'],
            ['name' => 'phone', 'type' => 'phone']];
        $this->assertSame(['name' => 'title', 'title_url' => 'link'], (new RecordMapper(self::ted(), $typed))->columns(), 'the identity column takes the record\'s name');
    }

    public function test_an_english_notice_s_values_and_its_record_as_each_value_s_source(): void
    {
        $row = (new RecordMapper(self::ted(), self::TENDERS))->candidate(self::notice('it-eu-p1', '666560-2023'), 'TED: classification 72', 1);
        $this->assertSame(['tender_title' => 'DPS for the Provision of Library Databases and Online Resources for Technological Universities',
            'buyer' => 'Education Procurement Service (EPS)', 'estimated_value' => '14000000 EUR', 'deadline' => '2028-08-30',
            'link' => 'https://ted.europa.eu/en/notice/-/detail/666560-2023'], $row['data'], 'the procedure\'s value, not its 14 lots that repeat it summed');
        $p = $row['provenance'];
        $this->assertSame(['data_api', 'ted', '666560-2023', 'https://ted.europa.eu/en/notice/-/detail/666560-2023', false],
            [$p['source'], $p['api'], $p['record_id'], $p['url'], $p['readable']], 'its own page is its link, never read');
        $this->assertSame(['api' => 'ted', 'version' => '1.0.0', 'id' => '666560-2023', 'url' => 'https://ted.europa.eu/en/notice/-/detail/666560-2023'],
            array_diff_key($p['record'], ['fields' => true]));
        $this->assertSame(['eng' => ['Education Procurement Service (EPS)']], $p['record']['fields']['buyer-name'], 'a multilingual field kept in the language taken');
        $this->assertSame(['tender_title' => ['title-proc'], 'buyer' => ['buyer-name'], 'estimated_value' => ['estimated-value-proc', 'estimated-value-cur-proc'],
            'deadline' => ['deadline-receipt-tender-date-lot'], 'link' => ['publication-number']], $p['record_fields']);
        $this->assertSame(['deadline' => '2028-08-30Z'], $p['raw'], 'the record\'s own writing of a value that is not it');
        $this->assertSame([['IE'], 'Limerick, Ireland'], [$p['page_countries'], $p['address']], 'its place, for the usual checks');
    }

    public function test_multilingual_values_take_the_request_s_language_else_english_else_any(): void
    {
        $swedish = self::notice('it-eu-p1', '673057-2023');
        $row = (new RecordMapper(self::ted(), self::TENDERS))->candidate($swedish, 'q', 1);
        $this->assertSame(['FK IT Konsultavtal ITP 2024', 'Försäkringskassan', '450000000 SEK'], [$row['data']['tender_title'], $row['data']['buyer'], $row['data']['estimated_value']],
            'its own title in Swedish (the only one it has), its currency');
        $this->assertSame('Stockholm, Sweden', $row['provenance']['address']);
        $old = self::ted()->records(TapeTransport::answer('ft-cloud'))[0];
        $en = (new RecordMapper(self::ted(), self::TENDERS))->candidate($old, 'q', 1);
        $fr = (new RecordMapper(self::ted(), self::TENDERS, 'fr'))->candidate($old, 'q', 1);
        $this->assertSame('Ireland-Cork: Compliance software development services', $en['data']['tender_title'], 'a notice of 2017 with no procedure title: TED\'s own title');
        $this->assertSame('Irlande-Cork: Services de développement de logiciels de vérification de conformité', $fr['data']['tender_title'], 'in French for a French request');
        $this->assertSame(['notice-title'], $fr['provenance']['record_fields']['tender_title']);
        $es = (new RecordMapper(self::ted(), [['name' => 'Licitación', 'type' => 'text'], ['name' => 'País', 'type' => 'text']], 'es'))->candidate(self::notice('it-eu-p1', '666560-2023'), 'q', 1);
        $this->assertSame(['Licitación' => 'DPS for the Provision of Library Databases and Online Resources for Technological Universities', 'País' => 'Irlanda'], $es['data'],
            'no Spanish title: the English; the country\'s name in Spanish');
        $this->assertSame('IRL', $es['provenance']['raw']['País']);
    }

    public function test_lots_are_summed_when_the_notice_gives_no_value_of_its_own_and_its_latest_deadline_is_taken(): void
    {
        $m = new RecordMapper(self::ted(), self::TENDERS, 'fr');
        $row = $m->candidate(self::notice('fr-medical-p1', '771313-2026'), 'q', 1);
        $this->assertSame(['Fourniture de consommables biomédicaux pour les services du GHT REUNION (CHU-CHOR-EPSMR-GHER) Vague2', '4024800 EUR', '2026-12-14'],
            [$row['data']['tender_title'], $row['data']['estimated_value'], $row['data']['deadline']], 'its 19 lots summed');
        $this->assertStringStartsWith('320000 + 160000 + 80000', $row['provenance']['raw']['estimated_value']);
        $this->assertSame(['estimated-value-lot', 'estimated-value-cur-lot'], $row['provenance']['record_fields']['estimated_value']);
        $relaunch = $m->candidate(self::notice('fr-medical-p1', '740171-2025'), 'q', 1);
        $this->assertSame('2026-12-12', $relaunch['data']['deadline'], 'two lots\' deadlines, the latest');
        $this->assertSame('2026-12-12Z, 2025-12-12Z', $relaunch['provenance']['raw']['deadline']);
        $this->assertArrayNotHasKey('estimated_value', $relaunch['data'], 'no value given: none made up');
    }

    public function test_a_record_with_no_name_or_no_id_is_no_row(): void
    {
        $m = new RecordMapper(self::ted(), self::TENDERS);
        $n = self::notice('it-eu-p1', '666560-2023');
        $this->assertNull($m->candidate(array_diff_key($n, ['title-proc' => true, 'notice-title' => true]), 'q', 1));
        $this->assertNull($m->candidate(array_diff_key($n, ['publication-number' => true]), 'q', 1));
    }
}
