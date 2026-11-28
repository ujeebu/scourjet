<?php

declare(strict_types=1);

namespace App\Test\Engine\Log;

use App\Lib\Clock;
use App\Lib\Engine\Log\EventFields;
use App\Lib\Engine\Log\EventReader;
use App\Lib\Engine\Log\PlanningEvents;
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The planning log, read (bin/planning-log.php, App\Lib\Engine\Log\EventReader): a month's lines counted per type, per
 * source and per tool; exported as JSON lines of one source for training later; a gzipped day read as a plain one; a torn
 * line counted, never fatal.
 */
final class EventReaderTest extends TestCase
{
    private string $dir;
    private string $month;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_plogread_');
        $this->month = gmdate('Y-m', Clock::now());
        $own = new PlanningEvents($this->dir, EventFields::OWN, EventFields::installed());
        $customer = new PlanningEvents($this->dir, EventFields::CUSTOMER, EventFields::installed());
        $own->write('plan', ['actions' => [['tool' => 'web_search'], ['tool' => 'read_listing'], ['tool' => 'web_search']]]);
        $own->write('action', ['tool' => 'search:search', 'credits' => 1]);
        $own->write('action', ['tool' => 'page', 'credits' => 2]);
        $customer->write('action', ['tool' => 'page', 'credits' => 3]);
        $customer->write('label', ['label_type' => 'row_mark', 'label_value' => 'keep']);
        file_put_contents(PlanningEvents::fileFor($this->dir, Clock::now()), "{\"v\":1,\"type\":\"act", FILE_APPEND);   // a writer killed mid-line
        // An earlier day of the month, gzipped.
        $day = $this->dir . '/planning-log/' . $this->month . '/events-' . $this->month . '-00.jsonl.gz';
        file_put_contents($day, (string) gzencode('{"v":1,"type":"pass_end","source":"customer","credits":9}' . "\n"));
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->dir, 'sj_plogread_');
    }

    public function test_stats_count_per_type_source_and_tool(): void
    {
        $s = (new EventReader($this->dir))->stats($this->month);
        $this->assertSame(2, $s['files']);
        $this->assertSame(6, $s['lines']);
        $this->assertSame(1, $s['bad'], 'the torn line');
        $this->assertSame(['action' => 3, 'label' => 1, 'pass_end' => 1, 'plan' => 1], $s['by_type']);
        $this->assertSame(['customer' => 3, 'own' => 3], $s['by_source']);
        $this->assertSame(['customer' => 1, 'own' => 2], $s['by_type_source']['action']);
        $this->assertSame(['page' => 2, 'search:search' => 1], $s['actions_by_tool']);
        $this->assertSame(['read_listing' => 1, 'web_search' => 2], $s['planned_by_tool']);
        $this->assertSame(['row_mark' => 1], $s['labels_by_type']);
        $this->assertSame(0, (new EventReader($this->dir))->stats('1999-01')['lines'], 'a month with no log');
    }

    public function test_export_writes_one_sources_lines_as_they_are(): void
    {
        $out = $this->dir . '/customer.jsonl';
        $this->assertSame(3, (new EventReader($this->dir))->export($this->month, EventFields::CUSTOMER, $out));
        $lines = array_map(static fn(string $l): array => (array) json_decode($l, true), file($out, FILE_IGNORE_NEW_LINES) ?: []);
        $this->assertSame(['customer', 'customer', 'customer'], array_column($lines, 'source'));
        $this->assertSame(['pass_end', 'action', 'label'], array_column($lines, 'type'), 'day by day, each in its order');
        $this->assertSame(1, (new EventReader($this->dir))->export($this->month, EventFields::OWN, $this->dir . '/plans.jsonl', 'plan'));
        $this->assertSame([], glob($this->dir . '/*.tmp') ?: [], 'no temporary file left');
    }

    public function test_the_command(): void
    {
        $bin = dirname(__DIR__, 3) . '/bin/planning-log.php';
        $run = function (array $args): array {
            $p = proc_open([PHP_BINARY, dirname(__DIR__, 3) . '/bin/planning-log.php', ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($p), $out, $err];
        };
        $this->assertFileExists($bin);
        [$code, $out] = $run(['stats', '--month=' . $this->month, '--storage=' . $this->dir]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('6 lines in 2 day files, 1 unreadable', $out);
        $this->assertStringContainsString('by source: customer 3, own 3', $out);
        $this->assertStringContainsString('actions run by tool: page 2, search:search 1', $out);
        [$code, $out] = $run(['stats', '--month=' . $this->month, '--storage=' . $this->dir, '--json']);
        $this->assertSame(0, $code);
        $this->assertSame(6, json_decode($out, true)['lines'] ?? null);
        [$code, $out] = $run(['export', '--month=' . $this->month, '--source=own', '--out=' . $this->dir . '/own.jsonl', '--storage=' . $this->dir]);
        $this->assertSame([0, 3], [$code, count(file($this->dir . '/own.jsonl') ?: [])]);
        $this->assertStringContainsString('3 own lines', $out);
        [$code, , $err] = $run(['export', '--month=' . $this->month, '--source=own', '--out=' . $this->dir . '/own.jsonl', '--storage=' . $this->dir]);
        $this->assertSame(2, $code, 'never over a file');
        $this->assertStringContainsString('exists', $err);
        [$code] = $run(['export', '--month=' . $this->month, '--source=everyone', '--out=' . $this->dir . '/x.jsonl']);
        $this->assertSame(2, $code);
        [$code] = $run(['stats', '--month=2026-13']);
        $this->assertSame(2, $code);
    }
}
