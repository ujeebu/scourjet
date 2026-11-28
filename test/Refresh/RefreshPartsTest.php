<?php
namespace App\Test\Refresh;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Refresh\{RefreshIdentity, RefreshStore, RefreshTape, Snapshot};
use PHPUnit\Framework\TestCase;

/** The refresh core's parts: a walk reopened to be read again, stable identity, the store's once-only records, the tape. */
final class RefreshPartsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_refresh_parts_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        RefreshTape::swap(null);
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_a_walk_that_gave_rows_is_read_again_from_its_first_page_as_far_as_it_was_read(): void
    {
        $c = new Cursor(Cursor::LISTING, 'https://dir.test/list', 'dir.test');
        $c->state = Cursor::EXHAUSTED;
        $c->pagesRead = 5;   // across searches: more than the walk's pages
        $c->walked = 3;
        $c->newEntities = 9;
        $c->page = 3;
        $f = new Frontier('s1');
        $f->add($c);
        $q = new Cursor(Cursor::SERP_QUERY, 'robot vacuums');
        $q->newEntities = 4;
        $f->add($q);
        $dry = new Cursor(Cursor::LISTING, 'https://empty.test/', 'empty.test');
        $dry->pagesRead = 1;
        $dry->walked = 1;
        $f->add($dry);

        $again = $f->reopenToRefresh('s2');

        $this->assertSame([$c], $again, 'a search and a walk that gave no row are not read again');
        $this->assertTrue($c->refreshing());
        $this->assertSame(3, $c->refreshLeft);
        $this->assertSame(1, $c->page);
        $this->assertSame(Cursor::EXHAUSTED, $c->refreshState);
        $this->assertSame([], $f->reopenToRefresh('s2'), 'once a session');
        $this->assertTrue($f->refreshPending(static fn(Cursor $x): bool => true));
        $this->assertFalse($f->refreshPending(static fn(Cursor $x): bool => false), 'a walk held for the pass holds nothing');
        // A re-read for links waits for the refresh's; the refresh survives the frontier's storage.
        $this->assertFalse($c->reopenToRelink('s2', 0.9));
        $back = Cursor::fromArray($c->toArray());
        $this->assertSame([3, Cursor::EXHAUSTED, 's2', 3], [$back->refreshLeft, $back->refreshState, $back->refreshSearch, $back->walked]);
        // Closing a walk ends its re-read too.
        $c->close(Cursor::DEAD);
        $this->assertFalse($c->refreshing());
        $this->assertSame(0, $c->refreshLeft);
    }

    public function test_a_host_that_may_not_be_read_stays_closed(): void
    {
        $c = new Cursor(Cursor::LISTING, 'https://never.test/', 'never.test');
        $c->state = Cursor::BLOCKED;   // off limits, not failures
        $c->walked = 2;
        $c->newEntities = 3;
        $this->assertFalse($c->reopenToRefresh('s2'));
    }

    private static function row(string $id, array $fields, array $source, array $sources): DatasetRow
    {
        return new DatasetRow($id, 'ds', 1, $fields, $source, [], 50, 'pending', null, 'k', [], $sources);
    }

    public function test_identity_by_record_place_own_page_and_name_on_its_page_when_it_names_one_row(): void
    {
        $place = 'https://maps.google.com/?cid=1';
        $rows = [
            self::row('a', ['name' => 'Stadtmission'], ['source' => 'maps', 'url' => $place, 'readable' => false], [['url' => $place, 'host' => 'maps.google.com', 'readable' => false]]),
            self::row('b', ['name' => 'Tender 1'], ['source' => 'extract', 'url' => 'https://api.test/q'], [['url' => 'https://api.test/q', 'record' => ['api' => 'ted', 'id' => '123-2026']]]),
            self::row('c', ['name' => 'Mova E40'], ['source' => 'extract', 'url' => 'https://dir.test/list'], [['url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/mova-e40']]),
            // Two rows linked to one page: that page names no one.
            self::row('d', ['name' => 'X'], ['source' => 'extract', 'url' => 'https://b.test/l'], [['url' => 'https://b.test/l', 'detail_url' => 'https://b.test/shared']]),
            self::row('e', ['name' => 'Y'], ['source' => 'extract', 'url' => 'https://b.test/l'], [['url' => 'https://b.test/l', 'detail_url' => 'https://b.test/shared']]),
        ];
        $id = RefreshIdentity::fromSnapshot(Snapshot::of('s', $rows, 1), ['name']);

        $this->assertSame('a', $id->rowFor(['url' => $place, 'readable' => false], ['name' => 'Stadtmission Nürnberg e.V.']));
        $this->assertSame('b', $id->rowFor(['url' => 'https://api.test/q2', 'record' => ['api' => 'ted', 'id' => '123-2026']]));
        $this->assertSame('c', $id->rowFor(['url' => 'https://dir.test/list?page=2', 'detail_url' => 'https://dir.test/p/mova-e40/']));
        $this->assertSame('c', $id->rowFor(['url' => 'https://dir.test/list'], ['name' => 'MOVA  e40']), 'its name on the page it was read from');
        $this->assertNull($id->rowFor(['url' => 'https://other.test/list'], ['name' => 'Mova E40']), 'not on another page');
        $this->assertNull($id->rowFor(['url' => 'https://b.test/l', 'detail_url' => 'https://b.test/shared']));
        $this->assertSame('e', $id->rowFor(['url' => 'https://b.test/l'], ['name' => 'y']));
    }

    public function test_a_change_set_is_written_once_and_an_occurrence_starts_once(): void
    {
        $store = new RefreshStore($this->dir);
        $this->assertTrue($store->writeChangeSet('ds1', 's1', ['at' => '2026-11-26T10:00:00Z', 'counts' => ['changed' => 1]]));
        $this->assertFalse($store->writeChangeSet('ds1', 's1', ['at' => '2026-11-26T11:00:00Z', 'counts' => ['changed' => 9]]));
        $this->assertSame(1, $store->changeSet('ds1', 's1')['counts']['changed']);
        $store->writeChangeSet('ds1', 's2', ['at' => '2026-11-27T10:00:00Z', 'counts' => []]);
        $this->assertSame('2026-11-27T10:00:00Z', $store->latestChangeSet('ds1')['at']);

        $starts = 0;
        $first = $store->onceForOccurrence('ds1', 'ds1:2026-11-30T09:00', function () use (&$starts): array { $starts++; return ['result' => 'started', 'at' => 'x']; });
        $again = $store->onceForOccurrence('ds1', 'ds1:2026-11-30T09:00', function () use (&$starts): array { $starts++; return ['result' => 'started', 'at' => 'y']; });
        $this->assertSame(1, $starts);
        $this->assertSame('started', $first['result']);
        $this->assertTrue($again['already']);
        $this->assertSame('x', $again['at']);
        // An error is not remembered: the occurrence can be tried again.
        try { $store->onceForOccurrence('ds1', 'ds1:2026-12-07T09:00', static function (): array { throw new \RuntimeException('busy disk'); }); } catch (\RuntimeException) {}
        $this->assertNull($store->occurrence('ds1', 'ds1:2026-12-07T09:00'));
        $this->expectException(\InvalidArgumentException::class);
        $store->snapshot('../etc', 's');
    }

    public function test_the_tape_records_only_while_a_refresh_pass_runs(): void
    {
        $store = new RefreshStore($this->dir);
        RefreshTape::read('https://dir.test/list', 'f', 1, true, 3);
        $this->assertSame([], $store->tape('ds1', 's1'));

        RefreshTape::swap(new RefreshTape($store, 'ds1', 's1', 'run1'));
        RefreshTape::read('https://dir.test/list', 'f', 1, true, 3);
        RefreshTape::read('https://deals.test/', 'g', 1, false, 0, 'the site answered 403');
        RefreshTape::seen('row1', 'same', ['name' => 'Mova', 'price' => '', 'shop' => 'Otto'], ['url' => 'https://dir.test/list', 'host' => 'dir.test'], ['shop' => 'https://dir.test/p/1']);
        RefreshTape::swap(null);

        $tape = $store->tape('ds1', 's1');
        $this->assertSame(['read', 'read', 'seen'], array_column($tape, 't'));
        $this->assertSame('the site answered 403', $tape[1]['why']);
        $this->assertSame(['name' => 'Mova', 'shop' => 'Otto'], $tape[2]['fields'], 'empty values are not readings');
        $this->assertSame(['shop' => 'https://dir.test/p/1'], $tape[2]['field_urls']);
        $this->assertSame('run1', $tape[2]['run']);
    }
}
