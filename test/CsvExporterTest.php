<?php
namespace App\Test;

use App\Lib\Harvester\CsvExporter;
use PHPUnit\Framework\TestCase;

class CsvExporterTest extends TestCase
{
    public function test_writes_row_id_plus_schema_columns_in_order(): void
    {
        $rows = [
            ['id' => 7, 'data' => ['name' => 'Austin Dental', 'phone' => '+15125550142', 'email' => '']],
            ['id' => 8, 'data' => ['name' => 'Smile Dental', 'phone' => '+15125550188']],
        ];
        $file = tempnam(sys_get_temp_dir(), 'csv');
        CsvExporter::write($file, $rows, ['name', 'phone', 'email']);
        $out = file_get_contents($file);
        unlink($file);

        $this->assertStringStartsWith(CsvExporter::BOM, $out);
        $lines = array_values(array_filter(explode("\n", trim(substr($out, strlen(CsvExporter::BOM))))));
        $this->assertSame('row_id,name,phone,email', $lines[0]);
        $this->assertSame('7,"Austin Dental",+15125550142,', $lines[1]);
        $this->assertSame('8,"Smile Dental",+15125550188,', $lines[2]);
    }

    public function test_a_csv_starts_with_the_utf8_byte_order_mark_so_spreadsheets_read_accents_and_other_scripts(): void
    {
        $rows = [['id' => 1, 'data' => ['name' => 'Café de la Gare', 'city' => 'Montréal']],
            ['id' => 2, 'data' => ['name' => 'عيادة النور لطب الأسنان', 'city' => 'الدار البيضاء']],
            ['id' => 3, 'data' => ['name' => '渋谷デンタルクリニック', 'city' => '東京']]];
        $file = tempnam(sys_get_temp_dir(), 'csv');
        CsvExporter::write($file, $rows, ['name', 'city']);
        $out = (string) file_get_contents($file);
        unlink($file);

        $this->assertSame("\xEF\xBB\xBF", substr($out, 0, 3), 'the UTF-8 byte-order mark first, once');
        $this->assertSame(1, substr_count($out, "\xEF\xBB\xBF"));
        $lines = explode("\n", trim(substr($out, 3)));
        $this->assertSame('row_id,name,city', $lines[0]);
        $this->assertSame('1,"Café de la Gare",Montréal', $lines[1]);
        $this->assertSame('2,"عيادة النور لطب الأسنان","الدار البيضاء"', $lines[2]);
        $this->assertSame('3,渋谷デンタルクリニック,東京', $lines[3]);
        $this->assertTrue(mb_check_encoding(substr($out, 3), 'UTF-8'));
    }
}

