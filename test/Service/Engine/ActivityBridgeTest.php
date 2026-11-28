<?php
namespace Test\Service\Engine;

use App\Lib\Harvester\Service\Engine\ActivityBridge;
use App\Lib\Harvester\Domain\RunStage;
use PHPUnit\Framework\TestCase;

final class ActivityBridgeTest extends TestCase
{
    public function test_maps_stage_and_credit_delta(): void
    {
        $events = [];
        $b = new ActivityBridge(function (RunStage $s, string $t, string $m, float $c, array $meta) use (&$events) {
            $events[] = [$s->value, $c, $meta['rows'] ?? null];
        });
        $b->handle(['activity' => 'search: dentists', 'iteration' => 1, 'rows' => 0, 'credits_total' => 25, 'credits_by_step' => [], 'coverage' => []]);
        $b->handle(['activity' => 'discovering x, page 2 (10 found)', 'iteration' => 1, 'rows' => 10, 'credits_total' => 40, 'credits_by_step' => [], 'coverage' => []]);
        $this->assertSame(['search', 25.0, 0], $events[0]);          // first delta = 25 - 0
        $this->assertSame(['discover', 15.0, 10], $events[1]);       // delta = 40 - 25; 'discovering' => Discover
    }

    public function test_explicit_error_type_and_stage_pass_through(): void
    {
        $events = [];
        $b = new ActivityBridge(function (RunStage $s, string $t, string $m, float $c, array $meta) use (&$events) {
            $events[] = [$s->value, $t, $m];
        });
        $b->handle(['activity' => 'search failed for q: HTTP 400', 'type' => 'error', 'stage' => 'search', 'credits_total' => 0]);
        $b->handle(['activity' => 'discover failed for x.test: boom', 'type' => 'error', 'stage' => 'discover', 'credits_total' => 0]);
        $b->handle(['activity' => 'enriching: A', 'credits_total' => 0]);
        $this->assertSame(['search', 'error', 'search failed for q: HTTP 400'], $events[0]);
        $this->assertSame(['discover', 'error', 'discover failed for x.test: boom'], $events[1]);
        $this->assertSame(['extract', 'progress', 'enriching: A'], $events[2], 'untyped activity stays a progress event');
    }
}
