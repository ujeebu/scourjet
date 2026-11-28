<?php
namespace Test\Notify;

use App\Lib\Notify\{DecisionNotices as D, NotificationStore};
use PHPUnit\Framework\TestCase;

/**
 * A notification's two states (NotificationStore): seen (the bell's panel was opened while it was
 * in it: the badge) and read (it was opened, or Mark all as read: its unread look). Read is always
 * seen. Notifications that resolve themselves are both. Records written before `seen` existed
 * migrate: one read then is seen and read, one not read is neither, and the next change writes
 * both flags.
 */
final class NotificationStatesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = \App\Test\Support\TestDir::make('sj_notif_states_');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/notifications/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->dir . '/notifications');
        @rmdir($this->dir);
    }

    /** @return list<array{0:string,1:bool,2:bool}> [title, seen, read], newest first, as stored */
    private function states(NotificationStore $store, string $wid = 'w'): array
    {
        return array_map(static fn(array $n): array => [$n['title'], $n['seen'], $n['read']], $store->all($wid));
    }

    /** @return list<string> ids, newest first */
    private function add(NotificationStore $store, string ...$titles): array
    {
        foreach ($titles as $t) { $store->add('w', ['title' => $t, 'body' => $t . ': b', 'datasetId' => '']); }
        return array_column($store->all('w'), 'id');
    }

    public function test_a_new_one_is_neither_seen_nor_read(): void
    {
        $store = new NotificationStore($this->dir);
        $this->add($store, 'A');
        $this->assertSame([['A', false, false]], $this->states($store));
        $this->assertSame([1, 1], [$store->unseenCount('w'), $store->unreadCount('w')]);
        $feed = $store->feed('w');
        $this->assertSame([1, 1], [$feed['unseen'], $feed['unread']]);
        $this->assertSame([false, false], [$feed['items'][0]['seen'], $feed['items'][0]['read']]);
    }

    public function test_opening_the_panel_sees_the_newest_it_showed_and_every_older_one_but_reads_none(): void
    {
        $store = new NotificationStore($this->dir);
        [$c, $b, $a] = $this->add($store, 'A', 'B', 'C');
        $this->assertSame(2, $store->markSeen('w', $b), 'B at the top of the panel: B and A');
        $this->assertSame([['C', false, false], ['B', true, false], ['A', true, false]], $this->states($store));
        $this->assertSame([1, 3], [$store->unseenCount('w'), $store->unreadCount('w')]);
        $this->assertSame(0, $store->markSeen('w', $b), 'again: nothing more');
        $this->assertSame(0, $store->markSeen('w', 'nope'), 'an unknown id marks nothing');
        $this->assertSame(0, $store->markSeen('w', ''));
        $this->assertSame(1, $store->markSeen('w', $c));
        $this->assertSame([0, 3], [$store->unseenCount('w'), $store->unreadCount('w')], 'the badge clears, the unread look stays');
        $this->assertSame([$a, $b, $c], array_reverse(array_column($store->all('w'), 'id')), 'nothing moved');
    }

    public function test_opening_one_reads_it_and_so_sees_it_and_mark_all_reads_them_all(): void
    {
        $store = new NotificationStore($this->dir);
        [$c, $b, $a] = $this->add($store, 'A', 'B', 'C');
        $this->assertSame(1, $store->markRead('w', [$b, 'nope']));
        $this->assertSame([['C', false, false], ['B', true, true], ['A', false, false]], $this->states($store), 'read without the panel (a toast\'s Open): seen too');
        $this->assertSame(0, $store->markRead('w', [$b]), 'already read');
        $this->assertSame(0, $store->markRead('w', []));
        $this->assertSame([2, 2], [$store->unseenCount('w'), $store->unreadCount('w')]);
        $this->assertSame(2, $store->markAllRead('w'));
        $this->assertSame([['C', true, true], ['B', true, true], ['A', true, true]], $this->states($store));
        $this->assertSame(0, $store->markAllRead('w'));
        $this->assertSame([0, 0], [$store->unseenCount('w'), $store->unreadCount('w')]);
    }

    public function test_one_that_resolves_itself_or_is_on_screen_is_seen_and_read(): void
    {
        $store = new NotificationStore($this->dir);
        $store->add('w', ['kind' => 'decision', 'event' => 'plan_ready', 'title' => 'Plan', 'body' => 'X: b', 'name' => 'X', 'datasetId' => 'd1', 'searchId' => 'S1', 'decision' => D::PLAN]);
        $store->add('w', ['kind' => 'decision', 'event' => 'needs_decision', 'title' => 'Go', 'body' => 'Y: b', 'name' => 'Y', 'datasetId' => 'd2', 'searchId' => 'S2', 'decision' => D::GO_AHEAD]);
        $store->add('w', ['kind' => 'decision', 'event' => 'cap_halt', 'title' => 'Top up', 'body' => 'Z: b', 'name' => 'Z', 'datasetId' => 'd3', 'searchId' => 'S3', 'decision' => D::TOP_UP]);
        $ids = array_column($store->all('w'), 'id', 'title');
        $this->assertSame(1, $store->resolve('w', 'd1', 'S1', D::PLAN, 'approved'), 'approved elsewhere');
        $this->assertSame(1, $store->resolveIds('w', [$ids['Top up'] => 'topped_up']));
        $this->assertSame(1, $store->markOnScreen('w', 'd2', 'S2', D::GO_AHEAD), 'its search\'s page in view');
        $this->assertSame([['Top up', true, true], ['Go', true, true], ['Plan', true, true]], $this->states($store));
        $this->assertSame([0, 0], [$store->unseenCount('w'), $store->unreadCount('w')]);
        $this->assertSame([[true, true, true], [true, true, false], [true, true, true]],
            array_map(static fn(array $n): array => [$n['seen'], $n['read'], $n['resolved']], $store->feed('w')['items']));
    }

    public function test_records_from_before_migrate_read_as_seen_and_read_and_unread_as_neither(): void
    {
        @mkdir($this->dir . '/notifications', 0777, true);
        $file = $this->dir . '/notifications/w.json';
        // As the bell wrote them before `seen`: read once the panel had shown them.
        file_put_contents($file, json_encode([
            ['id' => 'n4', 'ts' => '2026-11-17T09:00:00Z', 'read' => false, 'event' => 'run_complete', 'kind' => 'finished', 'title' => 'New one', 'body' => 'D: b', 'datasetId' => ''],
            ['id' => 'n3', 'ts' => '2026-11-16T09:00:00Z', 'read' => true, 'event' => 'run_complete', 'kind' => 'finished', 'title' => 'Shown', 'body' => 'C: b', 'datasetId' => ''],
            ['id' => 'n2', 'ts' => '2026-11-15T09:00:00Z', 'read' => true, 'event' => 'plan_ready', 'kind' => 'decision', 'title' => 'Handled', 'body' => 'B: b', 'datasetId' => 'd1',
             'searchId' => 'S1', 'decision' => D::PLAN, 'resolved' => ['how' => 'approved', 'at' => '2026-11-15T10:00:00Z']],
            ['id' => 'n1', 'ts' => '2026-11-14T09:00:00Z', 'event' => 'run_failed', 'title' => 'No flag', 'body' => 'A: b', 'datasetId' => ''],
        ]));
        $store = new NotificationStore($this->dir);
        $this->assertSame([['New one', false, false], ['Shown', true, true], ['Handled', true, true], ['No flag', false, false]], $this->states($store));
        $this->assertSame([2, 2], [$store->unseenCount('w'), $store->unreadCount('w')], 'the badge counts what was unread before, as it did');
        $feed = $store->feed('w');
        $this->assertSame([2, 2], [$feed['unseen'], $feed['unread']]);
        $this->assertSame([[false, false], [true, true], [true, true], [false, false]], array_map(static fn(array $n): array => [$n['seen'], $n['read']], $feed['items']));
        // Reading alone writes nothing; the next change (the panel opened) writes both flags on every record.
        $this->assertStringNotContainsString('"seen"', (string) file_get_contents($file));
        $this->assertSame(2, $store->markSeen('w', 'n4'));
        $stored = json_decode((string) file_get_contents($file), true);
        $this->assertSame([['n4', true, false], ['n3', true, true], ['n2', true, true], ['n1', true, false]],
            array_map(static fn(array $n): array => [$n['id'], $n['seen'], $n['read']], $stored));
        $this->assertSame(['how' => 'approved', 'at' => '2026-11-15T10:00:00Z'], $stored[2]['resolved'], 'the rest of a record is kept');
    }

    public function test_a_presented_record_from_before_carries_both_states(): void
    {
        $this->assertSame([true, true], [NotificationStore::present(['read' => true])['seen'], NotificationStore::present(['read' => true])['read']]);
        $this->assertSame([false, false], [NotificationStore::present(['read' => false])['seen'], NotificationStore::present([])['read']]);
        $this->assertSame([true, false], [NotificationStore::present(['seen' => true, 'read' => false])['seen'], NotificationStore::present(['seen' => true])['read']]);
        $this->assertSame(['seen' => true, 'read' => true], array_intersect_key(NotificationStore::normalize(['seen' => false, 'read' => true]), ['seen' => 1, 'read' => 1]), 'read is always seen');
    }
}
