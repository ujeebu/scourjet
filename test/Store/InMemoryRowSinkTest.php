<?php
namespace App\Test\Store;

use App\Lib\Harvester\Row;
use App\Lib\Harvester\Store\InMemoryRowSink;
use PHPUnit\Framework\TestCase;

class InMemoryRowSinkTest extends TestCase
{
    public function test_inserts_dedups_and_excludes(): void
    {
        $sink = new InMemoryRowSink();
        $this->assertSame('inserted', $sink->upsert(new Row(data: ['n' => 'A'], dedupKey: 'k1'), 1));
        $this->assertSame('duplicate', $sink->upsert(new Row(data: ['n' => 'A2'], dedupKey: 'k1'), 1));
        $this->assertSame('inserted', $sink->upsert(new Row(data: ['n' => 'B'], dedupKey: 'k2'), 1));
        $this->assertSame(2, $sink->countForRun(1));
        $this->assertTrue($sink->exists('k1'));
        $this->assertFalse($sink->exists('nope'));

        $sink->upsert(new Row(dedupKey: 'kx', status: 'excluded'), 1);
        $this->assertTrue($sink->isExcluded('kx'));
        $this->assertSame('excluded', $sink->upsert(new Row(dedupKey: 'kx'), 2));
    }
}
