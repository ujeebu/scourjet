<?php

namespace App\Test;

use App\Lib\Harvester\XlsxWriter;
use PHPUnit\Framework\TestCase;

class XlsxWriterTest extends TestCase
{
    public function test_xlsx_opens_and_contains_header_and_utf8_cells(): void
    {
        $path = sys_get_temp_dir() . '/scourjet_xlsx_' . uniqid() . '.xlsx';
        try {
            XlsxWriter::write(['name', 'city'], [
                ['Café <Amal> & Co', 'الدار البيضاء'],
                ["bad\x01ctl", ''],
            ], $path);

            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path));
            foreach (['[Content_Types].xml', '_rels/.rels', 'xl/workbook.xml', 'xl/_rels/workbook.xml.rels'] as $part) {
                $this->assertNotFalse($zip->locateName($part), $part);
            }
            $xml = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            $this->assertNotFalse($xml, 'sheet1.xml is well-formed');

            $rows = [];
            foreach ($xml->sheetData->row as $row) {
                $cells = [];
                foreach ($row->c as $c) { $cells[(string) $c['r']] = (string) $c->is->t; }
                $rows[] = $cells;
            }
            $this->assertSame(['A1' => 'name', 'B1' => 'city'], $rows[0]);
            $this->assertSame('Café <Amal> & Co', $rows[1]['A2']);
            $this->assertSame('الدار البيضاء', $rows[1]['B2']);
            $this->assertSame('badctl', $rows[2]['A3']);
        } finally {
            @unlink($path);
        }
    }

    public function test_cells_over_the_excel_limit_are_truncated(): void
    {
        $path = sys_get_temp_dir() . '/scourjet_xlsx_' . uniqid() . '.xlsx';
        try {
            XlsxWriter::write(['notes'], [[str_repeat('é', 40000)]], $path);
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path));
            $xml = simplexml_load_string((string) $zip->getFromName('xl/worksheets/sheet1.xml'));
            $zip->close();
            $this->assertSame(XlsxWriter::MAX_CELL_CHARS, mb_strlen((string) $xml->sheetData->row[1]->c[0]->is->t));
            $this->assertSame(32767, XlsxWriter::MAX_CELL_CHARS);
        } finally {
            @unlink($path);
        }
    }

    public function test_without_ext_zip_write_throws_a_runtime_exception(): void
    {
        $prev = XlsxWriter::$zipClass;
        XlsxWriter::$zipClass = 'No\\Such\\ZipArchive';
        try {
            $this->assertFalse(XlsxWriter::available());
            $this->expectException(\RuntimeException::class);
            XlsxWriter::write(['a'], [], sys_get_temp_dir() . '/never.xlsx');
        } finally {
            XlsxWriter::$zipClass = $prev;
        }
    }

    /** @return array{0: \SimpleXMLElement, 1: string} the sheet and the styles of a written file */
    private static function written(array $header, array $rows, array $options): array
    {
        $path = sys_get_temp_dir() . '/scourjet_xlsx_' . uniqid() . '.xlsx';
        try {
            XlsxWriter::write($header, $rows, $path, $options);
            $zip = new \ZipArchive();
            self::assertTrue($zip->open($path));
            $sheet = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $styles = (string) $zip->getFromName('xl/styles.xml');
            self::assertStringContainsString('styles.xml', (string) $zip->getFromName('xl/_rels/workbook.xml.rels'));
            self::assertStringContainsString('/xl/styles.xml', (string) $zip->getFromName('[Content_Types].xml'));
            $zip->close();
            $xml = simplexml_load_string($sheet);
            self::assertNotFalse($xml, 'sheet1.xml is well-formed');
            self::assertNotFalse(simplexml_load_string($styles), 'styles.xml is well-formed');
            return [$xml, $sheet];
        } finally {
            @unlink($path);
        }
    }

    /** @return array<string, array{t: string, v: string, s: string}> each cell of the sheet by its reference */
    private static function cells(\SimpleXMLElement $xml): array
    {
        $out = [];
        foreach ($xml->sheetData->row as $row) {
            foreach ($row->c as $c) { $out[(string) $c['r']] = ['t' => (string) $c['t'], 'v' => isset($c->v) ? (string) $c->v : (string) $c->is->t, 's' => (string) $c['s']]; }
        }
        return $out;
    }

    public function test_an_arabic_dataset_reads_right_to_left_with_its_numbers_and_dates_typed(): void
    {
        $schema = [['name' => 'الاسم', 'type' => 'string'], ['name' => 'تاريخ_البدء', 'type' => 'date'], ['name' => 'سعر_الدخول', 'type' => 'price'], ['name' => 'الموقع', 'type' => 'url']];
        $header = ['الاسم', 'تاريخ_البدء', 'سعر_الدخول', 'الموقع', 'source_host', 'source_url'];
        $options = XlsxWriter::optionsFor($header, $schema, ['request_language' => 'ar', 'languages' => ['ar', 'fr']]);
        $this->assertTrue($options['rtl']);
        $this->assertSame(['string', 'date', 'number', 'string', 'string', 'string'], $options['types']);
        [$xml, $sheet] = self::written($header, [
            ['معرض الدار البيضاء للصناعات الغذائية', '١٥ مارس ٢٠٢٧', '١٢٣٠', 'https://maarid.test', 'maarid.test', 'https://maarid.test/2027'],
            ['معرض المعاريف للبناء', 'مارس 2027', '300 درهم', '', '', ''],
        ], $options);
        $this->assertStringContainsString('<sheetView rightToLeft="1"', $sheet);
        $c = self::cells($xml);
        $this->assertSame(['t' => '', 'v' => '46461', 's' => '1'], $c['B2'], '15 March 2027 is a date: Excel serial 46461, the date style');
        $this->assertSame(['t' => '', 'v' => '1230', 's' => ''], $c['C2'], 'Arabic-Indic digits are a number');
        $this->assertSame('inlineStr', $c['B3']['t'], 'a month without its day stays text');
        $this->assertSame('inlineStr', $c['C3']['t'], 'a number with words stays text');
        $this->assertSame(['t' => 'inlineStr', 'v' => 'الاسم', 's' => ''], $c['A1'], 'the header is text');
    }

    public function test_a_french_dataset_reads_left_to_right_with_its_dates_read_as_french_writes_them(): void
    {
        $schema = [['name' => 'nom', 'type' => 'string'], ['name' => 'date_de_début', 'type' => 'date'], ['name' => 'prix_d_entrée', 'type' => 'price'], ['name' => 'participants', 'type' => 'number']];
        $header = ['nom', 'date_de_début', 'prix_d_entrée', 'participants', 'source_host', 'source_url'];
        $options = XlsxWriter::optionsFor($header, $schema, ['request_language' => 'fr', 'languages' => ['fr']]);
        $this->assertFalse($options['rtl']);
        [$xml, $sheet] = self::written($header, [
            ['Salon Atlas Industrie', '25 mai 2027', '1250', '1200', 'salons.test', ''],
            ['Salon Côte Bâtiment', '12/06/2027', '45.50', 'environ 300', 'salons.test', ''],
        ], $options);
        $this->assertStringNotContainsString('rightToLeft', $sheet);
        $c = self::cells($xml);
        $this->assertSame(['t' => '', 'v' => '46532', 's' => '1'], $c['B2'], '25 mai 2027');
        $this->assertSame(['t' => '', 'v' => '46550', 's' => '1'], $c['B3'], '12/06/2027 is the 12th of June in French');
        $this->assertSame('45.50', $c['C3']['v']);
        $this->assertSame('', $c['C3']['t']);
        $this->assertSame('inlineStr', $c['D3']['t'], '"environ 300" stays text');
        $this->assertSame('Salon Côte Bâtiment', $c['A3']['v']);
    }

    public function test_without_options_every_cell_is_text_as_before(): void
    {
        [$xml, $sheet] = self::written(['n', 'd'], [['1250', '2027-03-15']], []);
        $this->assertStringNotContainsString('rightToLeft', $sheet);
        foreach (self::cells($xml) as $cell) { $this->assertSame('inlineStr', $cell['t']); }
    }
}
