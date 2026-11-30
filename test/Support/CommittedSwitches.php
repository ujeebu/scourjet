<?php
namespace App\Test\Support;

use App\Lib\Harvester\{Parked, Strictness};

/**
 * For a test that checks what the engine does with its switches as committed (app/Config/parked.json,
 * strictness.json's features): the gate may run the suite with SJ_PARKED_ON or SJ_FEATURES_ON set (a
 * parked change's live check, `SJ_PARKED_ON=name php bin/regression.php --full`; SJ_PARKED_OFF and SJ_FEATURES_OFF turn one
 * off), so such a test clears them for itself (clearSwitches(), in setUp) and puts them back after (restoreSwitches(), in
 * tearDown).
 */
trait CommittedSwitches
{
    /** @var array<string, string|false> the variables as they were before the test */
    private array $switchEnv = [];

    protected function clearSwitches(): void
    {
        foreach ([Parked::ENV, Parked::OFF_ENV, Strictness::FEATURES_ENV, Strictness::FEATURES_OFF_ENV] as $k) {
            $this->switchEnv[$k] ??= getenv($k);
            putenv($k);
        }
    }

    /**
     * The parked switches a test runs with, set explicitly: $on turned on, $off turned off (SJ_PARKED_ON, SJ_PARKED_OFF;
     * off wins), every other one as committed. Replaces what an earlier call or the suite's environment set; put back by
     * restoreSwitches().
     *
     * @param list<string> $on
     * @param list<string> $off
     */
    protected function parked(array $on = [], array $off = []): void
    {
        $this->setSwitches([Parked::ENV => $on, Parked::OFF_ENV => $off]);
    }

    /**
     * The engine features a test runs with (strictness.json's features), set explicitly: $on turned on, $off turned off
     * (SJ_FEATURES_ON, SJ_FEATURES_OFF; off wins), every other one as committed. A test of the planning path without the
     * request's reading turns understand_first off here. Put back by restoreSwitches().
     *
     * @param list<string> $on
     * @param list<string> $off
     */
    protected function features(array $on = [], array $off = []): void
    {
        $this->setSwitches([Strictness::FEATURES_ENV => $on, Strictness::FEATURES_OFF_ENV => $off]);
    }

    /** @param array<string, list<string>> $byVar the names each variable lists (none: unset) */
    private function setSwitches(array $byVar): void
    {
        foreach ($byVar as $k => $names) {
            if (!array_key_exists($k, $this->switchEnv)) { $this->switchEnv[$k] = getenv($k); }
            putenv($names === [] ? $k : $k . '=' . implode(',', $names));
        }
    }

    protected function restoreSwitches(): void
    {
        foreach ($this->switchEnv as $k => $v) {
            putenv($v === false ? $k : "$k=$v");
        }
        $this->switchEnv = [];
    }
}
