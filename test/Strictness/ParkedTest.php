<?php
namespace App\Test\Strictness;

use App\Lib\Harvester\Parked;
use PHPUnit\Framework\TestCase;

/** Parked changes are off until a live canary passes with them on; the environment turns them on for one process. */
final class ParkedTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    /**
     * Changes of where a search's data is kept, not of what a search does (its searches, prompts and rows are the same):
     * the check that turns one on is the whole suite run with it on, never a paid canary.
     */
    private const SUITE_CHECKED = ['row_db'];

    protected function setUp(): void
    {
        // The switches as committed, whatever the suite's environment says (SJ_PARKED_ON, SJ_PARKED_OFF): put back after.
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    /**
     * A change that is on passed its live check with it on. For most, that is a live canary (bin/canary.php), recorded in
     * canary.json with the switches it ran with. A change that only adds calls of its own at a point of the pass (`records`:
     * the kind net's kind_check at a pass end, changing neither the plan nor the pass) is proved instead by those calls
     * asked live on real recorded passes (bin/replay-record.php, ruled 2026-11-17), the evidence its parked.json entry names
     * (`canary`, `since`); each recording it answered keeps a RECORDED_LIVE.json naming it beside it, read here where the
     * frozen snapshots are (storage/benchmarks: the gate's export). Since 2026-11-25 a change production has run is on
     * as well (`proved: production`, the operator's rule: production runs built changes on and turns one off again on a
     * regression), its `since` saying from when. A tree without the canary records (the public one) has no notebook
     * beside its switches either (the public export writes each one's on and what only): there, each says what it changes.
     */
    public function test_a_parked_change_is_on_only_once_a_canary_passed_with_it_on_and_each_names_its_canary(): void
    {
        $this->assertNotEmpty(Parked::switches());
        $root = dirname(__DIR__, 2);
        // The canaries that passed, with the parked changes each ran with (test/regression/canary.json `switches`).
        $canaries = $root . '/test/regression/canary.json';
        $records = is_file($canaries) ? (array) (json_decode((string) file_get_contents($canaries), true)['records'] ?? []) : null;
        $config = (array) (json_decode((string) file_get_contents($root . '/app/Config/parked.json'), true)['switches'] ?? []);
        foreach (Parked::switches() as $name => $s) {
            $this->assertNotSame('', $s['what'], $name);
            if ($records === null) { continue; }
            $check = in_array($name, self::SUITE_CHECKED, true) ? "SJ_PARKED_ON=$name php bin/test-parallel.php" : 'bin/canary.php --paid';
            $this->assertStringContainsString($check, $s['canary'], "$name says which live check turns it on");
            if (!Parked::on($name)) { continue; }
            $this->assertNotSame('', trim((string) ($config[$name]['since'] ?? '')), "$name is on: parked.json says since when and on what evidence");
            if (($config[$name]['proved'] ?? null) === 'production') { continue; }
            $passed = array_filter($records, static fn(array $r): bool => ($r['result'] ?? '') === 'pass' && in_array($name, (array) ($r['switches']['parked'] ?? []), true));
            if ($passed !== []) { continue; }
            $this->assertNotSame([], $s['records'], "$name is on: canary.json records a passing canary that ran with it on");
            $this->assertStringContainsString("bin/replay-record.php --parked=$name", $s['canary'], "$name is on: its live check is its own calls asked live on recorded passes");
            if (!is_dir("$root/storage/benchmarks")) { continue; }
            $answered = array_filter(glob("$root/storage/benchmarks/*/*/snapshot/RECORDED_LIVE.json") ?: [], static fn(string $f): bool =>
                in_array($name, array_column((array) json_decode((string) file_get_contents($f), true), 'parked'), true));
            $this->assertNotSame([], $answered, "$name is on: recordings hold its calls asked live (RECORDED_LIVE.json)");
        }
    }

    public function test_the_environment_turns_one_off_again_and_off_wins(): void
    {
        putenv(Parked::OFF_ENV . '=typed_searches_first');
        try {
            $this->assertFalse(Parked::on('typed_searches_first'), 'off for this process, whatever the config says');
            putenv(Parked::ENV . '=typed_searches_first');
            $this->assertFalse(Parked::on('typed_searches_first'), 'off wins over on');
            putenv(Parked::OFF_ENV . '=no_such_change');
            $this->expectException(\InvalidArgumentException::class);
            Parked::on('typed_searches_first');
        } finally {
            putenv(Parked::OFF_ENV);
        }
    }

    /**
     * A change that makes calls of its own names their purposes (`records`): a recording that holds none of them was made
     * with it off, and its replay runs with it off (RunReplay). Only a change that is on is ever listed.
     */
    public function test_a_change_on_whose_calls_a_recording_lacks_is_listed_for_its_replay_to_turn_off(): void
    {
        $this->assertSame(['kind_check'], Parked::switches()['kind_net']['records']);
        // As committed the net is on (since 2026-11-17): a recording made before it lists it, one that holds its calls does not.
        $this->assertSame(['kind_net'], Parked::unrecorded(['extract', 'judge', 'planner']), 'a recording made before the net: its replay runs without it');
        $this->assertSame([], Parked::unrecorded(['extract', 'kind_check']), 'a recording that holds its calls replays with it on');
        putenv(Parked::OFF_ENV . '=kind_net');
        $this->assertSame([], Parked::unrecorded(['extract', 'judge']), 'off: nothing to turn off');
        putenv(Parked::OFF_ENV);
        putenv(Parked::ENV . '=kind_net');
        $this->assertSame(['kind_net'], Parked::unrecorded(['extract', 'judge', 'planner']), 'on by name, the same');
        $this->assertSame([], Parked::switches()['typed_searches_first']['records'], 'a change that makes no call of its own is never turned off so');
    }

    public function test_the_environment_turns_one_on_and_an_unknown_name_is_refused(): void
    {
        putenv(Parked::ENV . '=typed_searches_first');
        $this->assertTrue(Parked::on('typed_searches_first'));
        putenv(Parked::ENV . '=no_such_change');
        $this->expectException(\InvalidArgumentException::class);
        Parked::on('typed_searches_first');
    }
}
