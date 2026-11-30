<?php
namespace App\Test\Service\Usage;

use App\Lib\Harvester\Service\Usage\StorageFormat;
use App\Lib\I18n\Lang;
use PHPUnit\Framework\TestCase;

/** The Storage tab's sizes and days: binary units, one decimal under 10, never broken across lines; French and Spanish their own. */
final class StorageFormatTest extends TestCase
{
    protected function tearDown(): void
    {
        Lang::set(Lang::SOURCE);
    }

    private static function plain(string $s): string
    {
        return str_replace("\u{00A0}", ' ', $s);
    }

    public function test_sizes(): void
    {
        $cases = [0 => '0 B', 512 => '512 B', 1023 => '1,023 B', 1024 => '1 KB', 1536 => '1.5 KB', 3 * 1048576 - 20000 => '3 MB',
            (int) (9.96 * 1048576) => '10 MB', 120 * 1048576 => '120 MB', (int) (1.2 * 1073741824) => '1.2 GB', -5 => '0 B'];
        foreach ($cases as $bytes => $said) {
            $this->assertSame($said, self::plain(StorageFormat::size($bytes)), (string) $bytes);
        }
        $this->assertSame("1.2\u{00A0}MB", StorageFormat::size((int) (1.2 * 1048576)), 'the number and its unit stay together');
    }

    public function test_days(): void
    {
        $t = gmmktime(23, 30, 0, 12, 3, 2026);
        $this->assertSame("3\u{00A0}Dec\u{00A0}2026", StorageFormat::day($t), 'the UTC day, as the share dialog says it');
    }

    public function test_in_french_and_spanish(): void
    {
        Lang::set('fr');
        $this->assertSame('1,2 Mo', self::plain(StorageFormat::size((int) (1.2 * 1048576))));
        $this->assertSame('512 o', self::plain(StorageFormat::size(512)));
        $this->assertStringContainsString('déc', StorageFormat::day(gmmktime(12, 0, 0, 12, 3, 2026)));
        Lang::set('es');
        $this->assertSame('1,2 MB', self::plain(StorageFormat::size((int) (1.2 * 1048576))));
        $this->assertStringContainsString('dic', StorageFormat::day(gmmktime(12, 0, 0, 12, 3, 2026)));
    }
}
