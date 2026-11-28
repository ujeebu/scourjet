<?php

declare(strict_types=1);

namespace App\Test\Engine;

use App\Lib\Engine\EngineChoice;
use PHPUnit\Framework\TestCase;

final class EngineChoiceTest extends TestCase
{
    private string|false $env;

    protected function setUp(): void
    {
        $this->env = getenv(EngineChoice::ENV);
        putenv(EngineChoice::ENV);
    }

    protected function tearDown(): void
    {
        putenv($this->env === false ? EngineChoice::ENV : EngineChoice::ENV . '=' . $this->env);
    }

    public function test_a_search_runs_its_own_engine_else_the_installs_default(): void
    {
        $this->assertSame(EngineChoice::V2, EngineChoice::of(['engine' => 'v2']));
        $this->assertSame(EngineChoice::V1, EngineChoice::of(['engine' => 'v1']));
        $this->assertSame(EngineChoice::installDefault(), EngineChoice::of([]));
        $this->assertSame(EngineChoice::installDefault(), EngineChoice::of(['engine' => 'v9']), 'an unknown engine is none');
    }

    public function test_the_install_default_stays_v1(): void
    {
        $this->assertSame(EngineChoice::V1, EngineChoice::installDefault(), 'v1 stays the default until v2 beats it on real searches');
    }

    public function test_new_searches_record_v2_the_operators_choice(): void
    {
        $this->assertSame(EngineChoice::V2, EngineChoice::forNewSearch(), 'harvester.yml engine.new_searches (2026-11-23)');
        $this->assertSame(EngineChoice::V1, EngineChoice::of([]), 'a search that records none stays on the default');
    }

    public function test_new_searches_follow_the_setting_and_its_absence_is_the_installs_default(): void
    {
        $this->assertSame(EngineChoice::V1, EngineChoice::newSearchesOf(['engine' => ['new_searches' => 'v1']]), 'the way back');
        $this->assertSame(EngineChoice::V2, EngineChoice::newSearchesOf(['engine' => ['new_searches' => ' V2 ']]));
        $this->assertSame(EngineChoice::installDefault(), EngineChoice::newSearchesOf(['engine' => ['default' => 'v1']]));
        $this->assertSame(EngineChoice::installDefault(), EngineChoice::newSearchesOf(['engine' => ['new_searches' => 'v9']]), 'an unknown engine is none');
        EngineChoice::useForNewSearches(EngineChoice::V1);
        try {
            $this->assertSame(EngineChoice::V1, EngineChoice::forNewSearch());
        } finally {
            EngineChoice::useForNewSearches(null);
        }
        $this->assertSame(EngineChoice::V2, EngineChoice::forNewSearch(), 'the file\'s again');
    }

    public function test_a_harness_may_force_one_for_every_search(): void
    {
        putenv(EngineChoice::ENV . '=v2');
        $this->assertSame(EngineChoice::V2, EngineChoice::of(['engine' => 'v1']));
        $this->assertSame(EngineChoice::V2, EngineChoice::plannerOf(['engine' => 'v1']));
    }

    public function test_pass_only_runs_v2s_pass_on_the_searchs_own_plan(): void
    {
        putenv(EngineChoice::ENV . '=' . EngineChoice::PASS_ONLY);
        $this->assertSame(EngineChoice::V2, EngineChoice::of(['engine' => 'v1']));
        $this->assertSame(EngineChoice::V1, EngineChoice::plannerOf(['engine' => 'v1']));
        $this->assertSame(EngineChoice::installDefault(), EngineChoice::plannerOf([]));
    }
}
