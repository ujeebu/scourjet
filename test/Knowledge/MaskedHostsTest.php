<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use PHPUnit\Framework\TestCase;

/** A host that showed placeholders in place of most of its values is a site fact later searches read last. Hosts are made up. */
final class MaskedHostsTest extends TestCase
{
    public function test_a_host_that_masks_most_of_its_values_is_remembered_and_forgotten_in_time(): void
    {
        $k = new HostKnowledge();
        $now = 1_800_000_000;
        $k->noteMaskedValues('www.leads-teaser.test', 48, 48, $now);
        $k->noteMaskedValues('mostly-fine.test', 2, 30, $now);
        $this->assertSame(['leads-teaser.test'], $k->maskingHosts(86400 * 90, $now));
        $this->assertSame([], $k->maskingHosts(86400 * 90, $now + 86400 * 91), 'an old fact is forgotten');
        $this->assertSame(['masked' => 48, 'rows' => 48, 'at' => $now], $k->all()['leads-teaser.test']['masked_values'], 'counts only');
    }
}
