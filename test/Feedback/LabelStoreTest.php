<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\LabelStore;
use PHPUnit\Framework\TestCase;

class LabelStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_labels_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->dir);
    }

    public function test_labels_append_per_workspace_with_a_version(): void
    {
        $s = new LabelStore($this->dir);
        $a = $s->append('ws1', ['dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut', 'code' => 'duplicate']);
        $s->append('ws2', ['dataset' => 'd', 'row' => 'r9', 'column' => null, 'mark' => 'keep', 'code' => null]);

        $this->assertSame(LabelStore::VERSION, $a['v']);
        $this->assertNotEmpty($a['id']);
        $this->assertCount(1, $s->all('ws1'));
        $this->assertSame('r9', $s->all('ws2')[0]['row'], 'another workspace never sees these labels');
        $this->assertFileExists($this->dir . '/ws1.jsonl');
        // A workspace id never escapes the directory.
        $s->append('../evil', ['dataset' => 'd', 'row' => 'r', 'column' => null, 'mark' => 'keep']);
        $this->assertFileExists($this->dir . '/evil.jsonl');
    }

    public function test_the_latest_label_of_a_row_or_cell_stands_and_a_clear_removes_it(): void
    {
        $s = new LabelStore($this->dir);
        $s->append('w', ['dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut', 'code' => 'other']);
        $s->append('w', ['dataset' => 'd', 'row' => 'r1', 'column' => 'phone', 'mark' => 'cell', 'code' => 'wrong_value']);
        $s->append('w', ['dataset' => 'd', 'row' => 'r2', 'column' => null, 'mark' => 'keep', 'code' => 'verified']);
        $s->append('w', ['dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut', 'code' => 'duplicate']);
        $s->append('w', ['dataset' => 'd', 'row' => 'r2', 'column' => null, 'mark' => 'clear', 'code' => null]);

        $now = $s->current('w');
        $this->assertSame(['d/r1/phone', 'd/r1/'], array_map([LabelStore::class, 'key'], $now));
        $this->assertSame('duplicate', $now[1]['code']);
        $this->assertCount(5, $s->all('w'), 'nothing is ever rewritten');
    }

    public function test_a_label_appended_again_keeps_its_own_id_and_time(): void
    {
        $s = new LabelStore($this->dir);
        $l = $s->append('w', ['id' => 'abc', 'at' => '2026-01-01T00:00:00Z', 'dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut']);
        $this->assertSame(['abc', '2026-01-01T00:00:00Z', 1], [$l['id'], $l['at'], $l['v']]);
    }

    public function test_a_torn_last_line_is_skipped(): void
    {
        $s = new LabelStore($this->dir);
        $s->append('w', ['dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut']);
        file_put_contents($this->dir . '/w.jsonl', '{"dataset":"d","ro', FILE_APPEND);
        $this->assertCount(1, $s->all('w'));
    }

    public function test_without_a_directory_labels_stay_in_memory(): void
    {
        $s = new LabelStore();
        $s->append('w', ['dataset' => 'd', 'row' => 'r1', 'column' => null, 'mark' => 'cut']);
        $this->assertCount(1, $s->current('w'));
    }
}
