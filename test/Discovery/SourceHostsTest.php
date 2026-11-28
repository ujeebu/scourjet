<?php
namespace App\Test\Discovery;

use App\Lib\Harvester\Discovery\SourceHosts;
use PHPUnit\Framework\TestCase;

final class SourceHostsTest extends TestCase
{
    public function test_drained_excluded_and_dead_hosts_are_no_source_and_paused_hosts_wait(): void
    {
        $hosts = new SourceHosts(static function (): void {});
        $hosts->drained(['www.done.test']);
        $hosts->exclude(['.Shop.Test']);

        $this->assertTrue($hosts->notASource('https://www.done.test/list'));
        $this->assertTrue($hosts->notASource('https://a.shop.test/x'), 'a subdomain of an excluded domain');
        $this->assertFalse($hosts->notASource('https://ok.test/list'));

        $hosts->noteYield('https://ok.test/list', 3);
        $hosts->noteYield('https://ok.test/other', 0);
        $this->assertFalse($hosts->isDead('https://ok.test/x'), 'a host that produced rows is never dead');
        $hosts->noteYield('https://dry.test/list', 0);
        $this->assertTrue($hosts->isDead('https://dry.test/x'));
        $this->assertTrue($hosts->isPaused('DRY.test'));

        $this->assertFalse($hosts->isPaused('slow.test'));
        $hosts->pause('slow.test');
        $this->assertTrue($hosts->isPaused('slow.test'));
        $this->assertFalse($hosts->notASource('https://slow.test/x'), 'a paused host is not dead: its links still count');
    }
}
