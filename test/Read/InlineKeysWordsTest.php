<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\InlineKeys;
use PHPUnit\Framework\TestCase;

final class InlineKeysWordsTest extends TestCase
{
    public function test_a_missing_synonyms_list_is_logged_and_gives_empty_sets(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'sj_log_');
        $old = ini_set('error_log', $log);
        try {
            $words = InlineKeys::wordsFrom(sys_get_temp_dir() . '/sj-no-such-dir/field_synonyms.json');
        } finally {
            ini_set('error_log', (string) $old);
        }
        $logged = (string) file_get_contents($log);
        unlink($log);

        $this->assertSame([], $words['types']);
        $this->assertSame([], $words['codes']);
        $this->assertStringContainsString('SJ field synonyms missing', $logged);
        $this->assertStringContainsString('field_synonyms.json', $logged);
    }

    public function test_the_shipped_list_loads_without_a_log_line(): void
    {
        $log = tempnam(sys_get_temp_dir(), 'sj_log_');
        $old = ini_set('error_log', $log);
        try {
            $words = InlineKeys::wordsFrom(dirname(__DIR__, 2) . '/app/Config/field_synonyms.json');
        } finally {
            ini_set('error_log', (string) $old);
        }
        $this->assertSame('', (string) file_get_contents($log));
        unlink($log);
        $this->assertNotSame([], $words['types']);
        $this->assertContains('EUR', $words['codes']);
    }
}
