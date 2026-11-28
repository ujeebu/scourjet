<?php
namespace Test\Reveal;

use App\Lib\Harvester\{HarvesterConfig, Parked};
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Page reveals stay behind reveal.enabled or the parked switch page_reveals: on as committed since the 1.0 defaults (production
 * runs it), so a server reveals with no config edit; SJ_PARKED_OFF turns it off again, and the config alone still turns them on.
 */
final class RevealSwitchTest extends TestCase
{
    use CommittedSwitches;

    protected function setUp(): void
    {
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    public function test_reveals_are_on_as_committed_and_the_switch_off_leaves_them_to_the_config(): void
    {
        $this->assertTrue(Parked::on('page_reveals'), 'on in parked.json');
        $this->assertTrue(HarvesterConfig::defaults()->revealEnabled());
        $this->assertTrue(HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->revealEnabled());

        putenv(Parked::OFF_ENV . '=page_reveals');
        $this->assertFalse(HarvesterConfig::defaults()->revealEnabled(), 'off: reveal.enabled decides, off in the file');
        $this->assertFalse(HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->revealEnabled());
        $this->assertTrue(HarvesterConfig::fromArray(['reveal' => ['enabled' => true]])->revealEnabled(), 'the config still turns them on');
    }

    public function test_the_parked_switch_turns_reveals_on_for_a_server(): void
    {
        putenv(Parked::ENV . '=page_reveals');
        $this->assertTrue(HarvesterConfig::defaults()->revealEnabled());
        $this->assertTrue(HarvesterConfig::fromFile(dirname(__DIR__, 2) . '/app/Config/harvester.yml')->revealEnabled());

        putenv(Parked::OFF_ENV . '=page_reveals');
        $this->assertFalse(HarvesterConfig::defaults()->revealEnabled(), 'SJ_PARKED_OFF wins');
    }
}
