<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Knowledge\RulesStore;
use PHPUnit\Framework\TestCase;

/** bin/rules-export.php writes the learned recipes in Ujeebu's recipe schema to a file, reading the store only. */
final class RulesExportScriptTest extends TestCase
{
    public function test_the_export_is_written_to_the_file_named_and_the_store_is_only_read(): void
    {
        $dir = sys_get_temp_dir() . '/sj_rules_export_' . bin2hex(random_bytes(4));
        mkdir($dir . '/knowledge', 0777, true);
        (new RulesStore($dir . '/knowledge/rules.json'))->saveRecipe('a.test', '/p/*', 'record',
            ['rules' => ['phone' => ['selector' => 'span.tel', 'type' => 'text', 'field' => 'phone']]], ['https://a.test/p/1']);
        file_put_contents($dir . '/knowledge/hosts.json', '{}');
        $before = md5_file($dir . '/knowledge/rules.json');

        exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/rules-export.php') . ' --storage ' . escapeshellarg($dir) . ' --out ' . escapeshellarg($dir . '/export.json') . ' 2>&1', $out, $code);

        $this->assertSame(0, $code, implode("\n", $out));
        $export = json_decode((string) file_get_contents($dir . '/export.json'), true);
        $this->assertSame('ujb.recipes/v1', $export['version']);
        $this->assertSame(['phone' => ['selector' => 'span.tel', 'type' => 'text']], $export['recipes'][0]['extract_rules']);
        $this->assertSame($before, md5_file($dir . '/knowledge/rules.json'), 'the store is read, never changed');
        $this->assertFileExists($dir . '/knowledge/hosts.json', 'nor migrated');
        $this->assertStringContainsString('1 recipe', implode("\n", $out));
    }
}
