<?php
namespace App\Test;

use App\Lib\Harvester\StatusWriter;
use PHPUnit\Framework\TestCase;

class StatusWriterTest extends TestCase
{
    public function test_write_read_roundtrip_stamps_updated_at(): void
    {
        $path = sys_get_temp_dir() . '/harvester_status_' . uniqid() . '.json';
        (new StatusWriter($path))->write(['job' => 'x', 'rows' => 5, 'phase' => 'harvesting']);

        $s = StatusWriter::read($path);
        @unlink($path);

        $this->assertSame('x', $s['job']);
        $this->assertSame(5, $s['rows']);
        $this->assertArrayHasKey('updated_at', $s);
    }

    public function test_path_for(): void
    {
        $this->assertSame('/runs/dentists.status.json', StatusWriter::pathFor('dentists', '/runs'));
        $this->assertSame('/runs/dentists.status.json', StatusWriter::pathFor('dentists', '/runs/'));
    }

    public function test_read_missing_returns_null(): void
    {
        $this->assertNull(StatusWriter::read(sys_get_temp_dir() . '/nope_' . uniqid() . '.json'));
    }
}
