<?php
namespace Test\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, DetailPhaseCandidates, GapFillCandidates};
use App\Lib\Harvester\Entity\GapFiller;
use App\Test\Support\ArrayFillStore;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** One attempt record per row and field, its entries tagged by via; old notes keep their meaning. */
final class AttemptRecordTest extends TestCase
{
    /** @return array{schema: list<array>, search: string, rows: array<string, DatasetRow>} */
    private static function legacy(): array
    {
        $f = json_decode((string) file_get_contents(__DIR__ . '/../fixtures/attempts/legacy_rows.json'), true);
        $rows = [];
        foreach ($f['rows'] as $r) { $rows[$r['id']] = DatasetRow::fromArray($r); }
        return ['schema' => $f['schema'], 'search' => $f['search'], 'rows' => $rows];
    }

    public function test_old_notes_are_read_as_the_attempt_record(): void
    {
        ['search' => $sid, 'rows' => $rows] = self::legacy();

        $this->assertSame(['phone_number' => ['fill' => ['read' => $sid]], 'website' => ['fill' => ['read' => $sid]]], AttemptRecord::of($rows['r-both']));
        $this->assertSame(['website' => ['fill' => ['read' => $sid]], 'phone_number' => ['fill' => ['failed' => $sid]]], AttemptRecord::of($rows['r-site']));
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($rows['r-detail'], 'phone_number', AttemptRecord::DETAIL));
        $this->assertSame(AttemptRecord::FAILED, AttemptRecord::state($rows['r-detail'], 'website', AttemptRecord::DETAIL));
        $this->assertNull(AttemptRecord::state($rows['r-detail'], 'phone_number', AttemptRecord::FILL));
    }

    public function test_old_notes_keep_their_meaning_for_the_gap_fill_and_the_detail_phase(): void
    {
        ['schema' => $schema, 'search' => $sid, 'rows' => $rows] = self::legacy();

        // In the search that wrote them: tried fields are not tried again; a failed one once more.
        $this->assertSame([], GapFillCandidates::wantedFields($rows['r-both'], $schema, $sid));
        $this->assertSame(['phone_number'], GapFillCandidates::wantedFields($rows['r-site'], $schema, $sid));
        // A later search tries them again.
        $this->assertSame(['phone_number', 'website'], GapFillCandidates::wantedFields($rows['r-both'], $schema, 'later-search'));
        // Detail reads: read once is never again; failed once is retried.
        $this->assertSame(['website'], DetailPhaseCandidates::wantedOf($rows['r-detail'], ['phone_number', 'website']));
        $this->assertSame(['phone_number', 'website'], DetailPhaseCandidates::wantedOf($rows['r-both'], ['phone_number', 'website']));
    }

    public function test_a_write_moves_old_notes_into_the_record_and_a_second_failure_counts_as_read(): void
    {
        ['schema' => $schema, 'search' => $sid, 'rows' => $rows] = self::legacy();
        $store = new ArrayFillStore($schema, array_values($rows), $sid, ['dir.test']);
        $reader = new FakePageReader(static fn(): \Throwable => new \RuntimeException('HTTP 502'));

        (new GapFiller($reader))->round($store);

        $this->assertSame(['https://dir.test/p/2', 'https://dir.test/p/3'], array_column($reader->calls, 'url'), 'r-both was tried in this search already');
        $site = $store->rows['r-site'];
        $this->assertSame($sid, AttemptRecord::of($site)['phone_number'][AttemptRecord::FILL][AttemptRecord::READ] ?? null, 'its second failure in the search: that was its attempt');
        $this->assertSame(['attempts'], array_keys($site->notes), 'the old notes are gone once the row is written');
        $this->assertSame(['website' => ['fill' => ['read' => $sid]], 'phone_number' => ['fill' => ['failed' => $sid, 'read' => $sid]]], $site->notes['attempts']);
        $detail = $store->rows['r-detail'];
        $this->assertSame(['shared_key', 'attempts'], array_keys($detail->notes), 'other notes are kept');
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($detail, 'phone_number', AttemptRecord::DETAIL), 'its detail read is kept');
        $this->assertSame(AttemptRecord::FAILED, AttemptRecord::state($detail, 'phone_number', AttemptRecord::FILL));
    }

    public function test_detail_failures_hold_across_searches(): void
    {
        $notes = AttemptRecord::record([], AttemptRecord::DETAIL, 's1', [], ['phone']);
        $row = new DatasetRow('r', 'ds', 1, [], [], [], 0, 'pending', null, 'r', notes: $notes);
        $this->assertSame(AttemptRecord::FAILED, AttemptRecord::state($row, 'phone', AttemptRecord::DETAIL));
        $notes = AttemptRecord::record($notes, AttemptRecord::DETAIL, 's2', [], ['phone']);
        $this->assertSame(['phone' => ['detail' => ['failed' => 's1', 'read' => 's2']]], $notes['attempts'], 'failed twice, in any searches: read');
        $this->assertSame([], AttemptRecord::record([], AttemptRecord::FILL, 's1', [], []), 'nothing to record: notes unchanged');
    }
}
