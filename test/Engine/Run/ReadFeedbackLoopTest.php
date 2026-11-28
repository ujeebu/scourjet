<?php

declare(strict_types=1);

namespace App\Test\Engine\Run;

use App\Lib\Engine\Access\{PageType, ReadError, ReadFacts, ReadFeedback};
use App\Lib\Engine\Run\{ActionLoop, ActionModel, PlanPriors, StopRules};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use PHPUnit\Framework\TestCase;

/**
 * The read facts in the action loop (the parked read_failure_feedback): an avoided page type is not read and the Log says
 * so, a doubtful one is read after the others, and what each read did is noted for the next searches.
 */
final class ReadFeedbackLoopTest extends TestCase
{
    private const BLOCKED = 'Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}';

    /** @return array<string, list<array<string, string>>> */
    private static function pages(): array
    {
        return [
            'https://a.example/list' => [['name' => 'Alpha', 'phone' => '1']],
            'https://b.example/list' => [['name' => 'Beta', 'phone' => '2']],
            'https://c.example/list' => [['name' => 'Gamma', 'phone' => '3']],
        ];
    }

    private function pass(ReadFacts $facts, ?\Closure $readCost = null): LoopRig
    {
        $rig = LoopRig::make(['shops' => array_keys(self::pages())], self::pages(), [], $readCost);
        $rig->frontier->add(Cursor::forInput(new DiscoveryInput('query', 'shops'), [], Cursor::FROM_PLAN));
        $loop = new ActionLoop(new ActionModel(new PlanPriors()), new StopRules(), null, [], null, null, null, new ReadFeedback($facts));
        $loop->run($rig->parts());
        return $rig;
    }

    public function test_an_avoided_page_type_is_not_read_and_the_log_says_so(): void
    {
        $facts = ReadFacts::inMemory();
        $facts->failed('a.example', PageType::LISTING, ReadError::of(self::BLOCKED));
        $facts->failed('a.example', PageType::LISTING, ReadError::of(self::BLOCKED));
        $rig = $this->pass($facts);
        $this->assertNotContains('https://a.example/list', $rig->read);
        $this->assertContains('https://b.example/list', $rig->read);
        $this->assertContains("Left out a.example's listing pages: their reads failed in earlier searches (tried again later)", $rig->notices);
    }

    public function test_a_doubtful_page_type_is_read_after_the_others(): void
    {
        $facts = ReadFacts::inMemory();
        $facts->failed('a.example', PageType::LISTING, ReadError::of(self::BLOCKED));
        $rig = $this->pass($facts);
        $this->assertSame(['https://b.example/list', 'https://c.example/list', 'https://a.example/list'], $rig->read, 'one failure: read last, never left out');
    }

    public function test_each_read_is_noted_a_failure_by_its_reason_a_read_that_works_clears(): void
    {
        $facts = ReadFacts::inMemory();
        $facts->failed('b.example', PageType::LISTING, ReadError::of(self::BLOCKED));
        $this->pass($facts, static function (string $url, CostMeter $meter): void {
            if (str_starts_with($url, 'https://c.example/')) { throw new \RuntimeException(self::BLOCKED); }
            $meter->record('ujeebu', 'markdown', 10, 0.0);
        });
        $this->assertSame(ReadFacts::OK, $facts->verdict('a.example', PageType::LISTING));
        $this->assertSame(ReadFacts::OK, $facts->verdict('b.example', PageType::LISTING), 'its read worked: the earlier failure is cleared');
        $this->assertSame(ReadFacts::DOUBT, $facts->verdict('c.example', PageType::LISTING), 'one failure, its reason kept');
        $this->assertSame(['blocked' => 1], array_values(array_filter($facts->entries(), static fn(array $e): bool => $e['host'] === 'c.example'))[0]['reasons']);
    }

    public function test_a_page_that_stayed_an_app_shell_is_noted_as_one_for_its_host_and_page_type(): void
    {
        // The page reader's app shell failure (the parked read_retries), as the loop sees it: the read failed with its words.
        $facts = ReadFacts::inMemory();
        $this->pass($facts, static function (string $url, CostMeter $meter): void {
            $meter->record('ujeebu', 'markdown', 10, 0.0);
            if (str_starts_with($url, 'https://c.example/')) {
                throw new \App\Lib\Harvester\Read\ReadFailed(ReadError::APP_SHELL_SAID . ' in its /markdown read, also after waiting 5 s for it to load');
            }
        });
        $this->assertSame(ReadFacts::DOUBT, $facts->verdict('c.example', PageType::LISTING));
        $this->assertSame([ReadError::APP_SHELL => 1], array_values(array_filter($facts->entries(), static fn(array $e): bool => $e['host'] === 'c.example'))[0]['reasons']);
        $this->assertSame(ReadFacts::OK, $facts->verdict('c.example', PageType::DETAIL), 'its records\' own pages are another scope');
    }

    public function test_the_feedback_is_built_only_with_the_switch_on_and_a_storage(): void
    {
        $was = getenv('SJ_PARKED_ON');
        $wasOff = getenv('SJ_PARKED_OFF');
        try {
            putenv('SJ_PARKED_ON');
            putenv('SJ_PARKED_OFF=read_failure_feedback');   // on as committed: off first
            $this->assertNull(ReadFeedback::forStorage('/nowhere'));
            putenv('SJ_PARKED_OFF');
            putenv('SJ_PARKED_ON=read_failure_feedback');
            $this->assertNull(ReadFeedback::forStorage(null));
            $this->assertInstanceOf(ReadFeedback::class, ReadFeedback::forStorage(sys_get_temp_dir()));
        } finally {
            putenv($was === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $was);
            putenv($wasOff === false ? 'SJ_PARKED_OFF' : 'SJ_PARKED_OFF=' . $wasOff);
        }
    }
}
