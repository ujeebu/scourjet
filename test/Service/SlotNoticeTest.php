<?php
namespace Test\Service;

use App\Lib\Harvester\Service\SlotNotice;
use PHPUnit\Framework\TestCase;

/**
 * Where a search is started: how many searches can run at once and how many more can start now,
 * from the limits PassSlots reads (never a number of its own), and when the slots are full, that a
 * new search waits and starts when one is free (what SearchLoop does: it queues, it never refuses).
 */
final class SlotNoticeTest extends TestCase
{
    /** @return array{perServer:int, perAccount:int, server:int, account:int, waiting:int, full:?string} */
    private static function o(int $perAccount, int $account, ?string $full = null, int $waiting = 0, int $perServer = 0, int $server = 0): array
    {
        return ['perServer' => $perServer, 'perAccount' => $perAccount, 'server' => $server, 'account' => $account, 'waiting' => $waiting, 'full' => $full];
    }

    public function test_the_account_limit_and_how_many_more_can_start(): void
    {
        $this->assertSame(['text' => '2 searches can run at once. None is running now.', 'busy' => false], SlotNotice::line(self::o(2, 0), false));
        $this->assertSame(['text' => '2 searches can run at once. 1 is running now, so you can start 1 more.', 'busy' => false], SlotNotice::line(self::o(2, 1), false));
        $this->assertSame(['text' => '5 searches can run at once. 3 are running now, so you can start 2 more.', 'busy' => false], SlotNotice::line(self::o(5, 3), false));
        $this->assertSame(['text' => '1 search can run at a time. None is running now.', 'busy' => false], SlotNotice::line(self::o(1, 0), false));
    }

    public function test_full_slots_say_a_new_search_waits_and_starts_when_one_is_free(): void
    {
        $this->assertSame(['text' => 'Both search slots are busy. A new search waits and starts when one is free.', 'busy' => true], SlotNotice::line(self::o(2, 2, 'account'), false));
        $this->assertSame('Your search slot is busy. A new search waits and starts when it is free.', SlotNotice::line(self::o(1, 1, 'account'), false)['text']);
        $this->assertSame('All 3 search slots are busy. A new search waits and starts when one is free.', SlotNotice::line(self::o(3, 3, 'account'), false)['text']);
        $this->assertSame('Both search slots are busy and 1 more search is waiting. A new search waits its turn and starts when a slot is free.', SlotNotice::line(self::o(2, 2, 'account', 1), false)['text']);
        $this->assertSame('Both search slots are busy and 2 more searches are waiting. A new search waits its turn and starts when a slot is free.', SlotNotice::line(self::o(2, 2, 'account', 2), false)['text']);
        $this->assertSame('Both search slots are busy. If you start it now, it waits and starts when one is free.', SlotNotice::line(self::o(2, 2, 'account'), false, SlotNotice::THIS_SEARCH)['text'], 'beside Find more and Retry');
    }

    public function test_hosted_the_servers_limit_is_said_only_when_full_self_hosted_it_is_the_users(): void
    {
        $this->assertNull(SlotNotice::line(self::o(0, 0, null, 0, 4, 1), false), 'hosted, no account limit: nothing while the server has room');
        $this->assertSame(['text' => "All of ScourJet's search slots are busy right now. A new search waits and starts when one is free.", 'busy' => true],
            SlotNotice::line(self::o(0, 0, 'server', 0, 4, 4), false));
        $this->assertSame("All of ScourJet's search slots are busy right now. A new search waits and starts when one is free.",
            SlotNotice::line(self::o(2, 1, 'server', 0, 4, 4), false)['text'], 'the account has room, the server has not');
        $this->assertSame('4 searches can run at once. 1 is running now, so you can start 3 more.', SlotNotice::line(self::o(0, 0, null, 0, 4, 1), true)['text'], 'self-hosted: the server is the user\'s own');
        $this->assertSame('All 4 search slots are busy. A new search waits and starts when one is free.', SlotNotice::line(self::o(0, 0, 'server', 0, 4, 4), true)['text']);
        $this->assertNull(SlotNotice::line(self::o(0, 0), true), 'no limit at all: nothing is said');
    }
}
