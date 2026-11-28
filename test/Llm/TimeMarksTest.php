<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Campaign\{CampaignScheduler, PassTally};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Llm\{ActiveLlmTape, LlmAnswer, LlmCall, LlmRecorder, LlmReplay, TimeMarks};
use PHPUnit\Framework\TestCase;

/**
 * A pass's time-bound decisions (the lead reserve's mark, the discovery deadline, the deadline)
 * are kept with its recording where the run passed them, and an offline replay, which takes no
 * time, passes them at that same point: the remote PHP jobs canary of 2026-11-16 passed its
 * discovery deadline in the middle of a host's detail reads; its replay, on the wall clock, never
 * did, read two indeed.com detail pages more, and its self-check was asked about another pass (one
 * planner call missed).
 */
final class TimeMarksTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_timemarks_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        ActiveLlmTape::swap(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private static function call(string $text): LlmCall
    {
        return new LlmCall('extract', 'm', 'extract', [['role' => 'user', 'content' => $text]], ['type' => 'object'], []);
    }

    private static function answer(): LlmAnswer
    {
        return new LlmAnswer('{}', [], 1, 1, false);
    }

    /** A scheduler of a 100-second pass (discovery ends at 90 s, the lead reserve starts at 54 s) on the clock given. */
    private static function scheduler(callable $clock, int $start): CampaignScheduler
    {
        return new CampaignScheduler(new CostMeter(), new PassTally([new \App\Lib\Harvester\Field('name', 'string')]), 0, 0, 5, 30, $start + 100, $clock);
    }

    public function test_a_replay_passes_the_discovery_deadline_where_the_run_did_though_it_takes_no_time(): void
    {
        // The run: three page reads, the clock moving 40 s with each; its decisions asked between them.
        $now = 1_000_000;
        $rec = LlmRecorder::open($this->dir, 'ds', 'run', 10 * 1048576, 90, 2048 * 1048576, static function () use (&$now): int { return $now; });
        ActiveLlmTape::swap($rec);
        $rec->state(['frontier' => null]);
        $s = self::scheduler(static function () use (&$now): int { return $now; }, $now);
        $live = [];
        foreach (['page one', 'page two', 'page three'] as $i => $page) {
            $live[] = [$s->inLeadReserve(), $s->discoveryOver(), $s->discoveryOver()];
            $rec->play(self::call($page), static fn(): LlmAnswer => self::answer());
            $now += 40;
        }
        $live[] = [$s->inLeadReserve(), $s->discoveryOver(), $s->outOfTime()];
        ActiveLlmTape::swap(null);
        $this->assertSame([[false, false, false], [false, false, false], [true, false, false], [true, true, true]], $live,
            'the run passed the lead reserve after its second read, the discovery deadline and the deadline after its third');

        // The replay: the same calls answered from the recording, on a clock that never moves.
        $replay = LlmReplay::fromFiles([$rec->path()]);
        ActiveLlmTape::swap($replay);
        $replay->state([]);
        $stopped = 1_000_000;
        $r = self::scheduler(static fn(): int => $stopped, $stopped);
        $again = [];
        foreach (['page one', 'page two', 'page three'] as $page) {
            $again[] = [$r->inLeadReserve(), $r->discoveryOver(), $r->discoveryOver()];
            (new \App\Lib\Harvester\Llm\TaphraLlm('m', null, 'extract'))->extract(['type' => 'object'], [['role' => 'user', 'content' => $page]], ['model' => 'm']);
        }
        $again[] = [$r->inLeadReserve(), $r->discoveryOver(), $r->outOfTime()];
        $this->assertSame($live, $again, 'every decision falls where the run made it');
    }

    public function test_a_mark_is_passed_at_the_check_the_run_passed_it_on_after_its_last_call(): void
    {
        $rec = LlmRecorder::open($this->dir, 'ds', 'run2', 10 * 1048576, 90, 2048 * 1048576);
        $rec->state([]);
        $rec->play(self::call('a'), static fn(): LlmAnswer => self::answer());
        // Asked twice after the first call before the clock passed it, on the third ask.
        $this->assertFalse($rec->passed(TimeMarks::DISCOVERY_OVER, false));
        $this->assertFalse($rec->passed(TimeMarks::DISCOVERY_OVER, false));
        $this->assertTrue($rec->passed(TimeMarks::DISCOVERY_OVER, true));
        $this->assertTrue($rec->passed(TimeMarks::DISCOVERY_OVER, false), 'once passed, a mark stays passed');
        $marks = array_values(array_filter(LlmReplay::read($rec->path()), static fn(array $e): bool => ($e['type'] ?? '') === 'mark'));
        $this->assertSame([['discovery_over', 1, 3]], array_map(static fn(array $e): array => [$e['mark'], $e['calls'], $e['checks']], $marks));

        $replay = LlmReplay::fromFiles([$rec->path()]);
        ActiveLlmTape::swap($replay);
        $replay->state([]);
        $this->assertFalse($replay->passed(TimeMarks::DISCOVERY_OVER, true), 'before the call the run had made, not passed, whatever the clock says');
        (new \App\Lib\Harvester\Llm\TaphraLlm('m', null, 'extract'))->extract(['type' => 'object'], [['role' => 'user', 'content' => 'a']], ['model' => 'm']);
        $this->assertFalse($replay->passed(TimeMarks::DISCOVERY_OVER, false));
        $this->assertFalse($replay->passed(TimeMarks::DISCOVERY_OVER, false));
        $this->assertTrue($replay->passed(TimeMarks::DISCOVERY_OVER, false), 'on the third ask after it, as the run');
        $this->assertFalse($replay->passed(TimeMarks::OUT_OF_TIME, true), 'a mark the run never passed is never passed');
    }

    public function test_a_pass_recorded_before_marks_were_kept_reads_the_clock(): void
    {
        // A recording of an older engine: its state line says nothing of marks.
        $path = "{$this->dir}/old.jsonl.gz";
        file_put_contents($path, gzencode(json_encode(['seq' => 1, 'writer' => 'w', 'type' => 'state', 'state' => [], 'at' => '2026-11-16T18:48:28Z']) . "\n"));
        $replay = LlmReplay::fromFiles([$path]);
        $replay->state([]);
        $this->assertTrue($replay->passed(TimeMarks::DISCOVERY_OVER, true));
        $this->assertFalse($replay->passed(TimeMarks::LEAD_RESERVE, false));
        // Outside any pass (no start state asked yet): the clock too.
        $this->assertTrue(LlmReplay::fromFiles([$path])->passed(TimeMarks::OUT_OF_TIME, true));
    }
}
