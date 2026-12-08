<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\PlaceList;
use App\Lib\Harvester\Service\{ResultRows, RowConfirmation};
use PHPUnit\Framework\TestCase;

/**
 * A row's level (Simo, 2026-12-08: keep, mark, export choice): Confirmed, or Partly confirmed with what is not confirmed in
 * plain words; a cut row has none. Rows stored before, cut "waiting for its own page", read as kept and marked with no run;
 * the person's own cuts stay. The counts say the rows and the confirmed among them in the same words everywhere.
 */
final class RowConfirmationTest extends TestCase
{
    private const JOBS = 'https://www.google.com/search?q=php+developer&ibp=htl;jobs#htivrt=jobs&htidocid=abc';

    /** A stored row as the store keeps it. @param array<string, mixed> $over @return array<string, mixed> */
    private static function stored(array $over = []): array
    {
        return array_replace([
            'id' => 'r1', 'datasetId' => 'ds', 'cycle' => 1,
            'fields' => ['job_title' => 'Senior PHP Developer', 'posted_date' => '4 days ago'],
            'source' => ['host' => 'www.google.com', 'url' => self::JOBS],
            'sources' => [], 'score' => 50, 'reviewState' => 'pending', 'reviewReason' => null, 'dedupKey' => 'r1',
            'fieldSources' => ['posted_date' => [['value' => '4 days ago', 'host' => 'www.google.com', 'url' => self::JOBS]]],
            'validation' => [], 'qualityScore' => 0, 'notes' => [],
        ], $over);
    }

    /** The cut a pass end made before 2026-12-08: the row waiting for its own page, its date not confirmed. */
    private static function waited(string $code = 'outside_range', array $more = []): array
    {
        $reason = DatasetRow::LEGACY_RANGE_WAIT;
        return self::stored(['reviewState' => 'cut', 'reviewReason' => $reason, 'notes' => ['relevance' => [
            'class' => 'unconfirmed', 'cut' => true, 'code' => $code, 'reason' => $reason, 'field' => 'posted_date', 'value' => '',
        ] + $more]]);
    }

    public function test_a_row_cut_waiting_for_its_own_page_reads_as_kept_and_marked(): void
    {
        $row = DatasetRow::fromArray(self::waited());
        $this->assertSame(['pending', null], [$row->reviewState, $row->reviewReason]);
        $this->assertArrayNotHasKey('relevance', $row->notes, 'the wait is gone');
        $this->assertSame(['code' => 'outside_range', 'value' => '', 'url' => ''], $row->notes[RowConfirmation::NOTE]['posted_date']);
        $this->assertSame(RowConfirmation::PARTLY, RowConfirmation::level($row));
        $this->assertSame([['field' => 'posted_date', 'text' => 'Posted date not confirmed: read as "4 days ago" on Google Jobs']], RowConfirmation::unconfirmed($row));
        // Its next write stores it so: read again, it is the same row.
        $again = DatasetRow::fromArray($row->toArray());
        $this->assertSame([$row->reviewState, $row->notes], [$again->reviewState, $again->notes]);
    }

    public function test_a_condition_s_wait_reads_the_same_way_with_its_condition(): void
    {
        $row = DatasetRow::fromArray(self::waited('request_condition', ['condition' => 'remote']));
        $this->assertSame('pending', $row->reviewState);
        $this->assertSame('remote', $row->notes[RowConfirmation::NOTE]['posted_date']['condition']);
        $this->assertTrue(RowConfirmation::partly($row));
    }

    public function test_the_person_s_cuts_and_the_real_cuts_stay(): void
    {
        $byPerson = self::waited();
        $byPerson['reviewCode'] = 'wrong_kind';
        $byPerson['reviewReason'] = 'Not a PHP job';
        $this->assertSame('cut', DatasetRow::fromArray($byPerson)->reviewState, 'cut again by the person, with their reason');
        $outside = self::stored(['reviewState' => 'cut', 'reviewReason' => 'Posted more than 30 days ago (45 days ago)', 'notes' => ['relevance' => [
            'class' => 'out', 'cut' => true, 'code' => 'outside_range', 'reason' => 'Posted more than 30 days ago (45 days ago)', 'field' => 'posted_date', 'value' => '45 days ago']]]);
        $row = DatasetRow::fromArray($outside);
        $this->assertSame('cut', $row->reviewState, 'a value outside the range is a real reason');
        $this->assertNull(RowConfirmation::level($row), 'a cut row has no level');
        $this->assertSame('', RowConfirmation::exportCell($row));
    }

    public function test_a_row_kept_unconfirmed_reads_marked_and_the_person_s_keep_vouches_for_it(): void
    {
        $kept = self::waited();
        $kept['notes']['relevance']['cut'] = false;
        $kept['reviewState'] = 'pending';
        $kept['reviewReason'] = null;
        $this->assertTrue(RowConfirmation::partly(DatasetRow::fromArray($kept)), 'kept as it waited (leads off): marked');
        $mine = DatasetRow::fromArray(self::stored(['reviewState' => 'kept', 'notes' => [RowConfirmation::NOTE => ['posted_date' => ['code' => 'outside_range', 'value' => '', 'url' => '']]]]));
        $this->assertSame(RowConfirmation::CONFIRMED, RowConfirmation::level($mine), 'the person kept it: confirmed');
    }

    public function test_a_check_s_flag_makes_a_row_partly_confirmed(): void
    {
        $row = DatasetRow::fromArray(self::stored(['fields' => ['name' => 'Cafe Uno', 'address' => 'Rue A, Casablanca; Rue B, Rabat'],
            'fieldSources' => ['address' => [['value' => 'Rue A, Casablanca; Rue B, Rabat', 'host' => 'cafes.example', 'url' => 'https://cafes.example/', 'flags' => [PlaceList::FLAG]]]]]));
        $this->assertTrue(RowConfirmation::partly($row));
        $u = RowConfirmation::unconfirmed($row);
        $this->assertSame('address', $u[0]['field']);
        $this->assertStringStartsWith('Not confirmed: ', $u[0]['text']);
    }

    public function test_the_export_cell_and_the_cell_marks_say_what_is_not_confirmed(): void
    {
        $partly = DatasetRow::fromArray(self::waited());
        $this->assertSame('partly: Posted date not confirmed: read as "4 days ago" on Google Jobs', RowConfirmation::exportCell($partly));
        $this->assertSame('yes', RowConfirmation::exportCell(DatasetRow::fromArray(self::stored())));
        $marks = RowConfirmation::marks($partly, ['job_title', 'posted_date']);
        $this->assertSame([null, 'Posted date not confirmed: read as "4 days ago" on Google Jobs'], $marks['cells']);
        $this->assertSame('Posted date not confirmed: read as "4 days ago" on Google Jobs', $marks['said']);
        $empty = DatasetRow::fromArray(self::waited() + []);
        $empty = $empty->with(['fields' => ['job_title' => 'Senior PHP Developer', 'posted_date' => ''], 'fieldSources' => []]);
        $this->assertSame('Posted date not confirmed: no page read gives it', RowConfirmation::unconfirmed($empty)[0]['text']);
    }

    public function test_sites_are_named_as_a_person_names_them(): void
    {
        $this->assertSame('Google Jobs', RowConfirmation::siteName('www.google.com', self::JOBS));
        $this->assertSame('Google Maps', RowConfirmation::siteName('', 'https://www.google.com/maps/place/x'));
        $this->assertSame('indeed.com', RowConfirmation::siteName('www.indeed.com', 'https://www.indeed.com/viewjob?jk=1'));
    }

    public function test_the_counts_say_the_rows_and_the_confirmed_among_them_in_the_same_words(): void
    {
        $this->assertSame('33 rows, 8 confirmed', ResultRows::said(33, 8));
        $this->assertSame('33 rows · 8 confirmed', ResultRows::said(33, 8, ' · '));
        $this->assertSame('12 rows, all confirmed', ResultRows::said(12, 12));
        $this->assertSame('1 row, confirmed', ResultRows::said(1, 1));
        $this->assertSame('1,204 rows, 1,000 confirmed', ResultRows::said(1204, 1000));
        $this->assertSame('5 rows', ResultRows::said(5, null), 'a summary from before: its rows only');
        $this->assertSame('0 rows', ResultRows::said(0, 0));
        // The table's rows and the confirmed ones, counted from one set of rows as every place counts them.
        $rows = [DatasetRow::fromArray(self::waited()), DatasetRow::fromArray(self::stored(['id' => 'r2'])), DatasetRow::fromArray(self::stored(['id' => 'r3', 'reviewState' => 'cut', 'reviewReason' => 'duplicate']))];
        $this->assertSame([2, 1], [count(array_filter($rows, ResultRows::is(...))), count(array_filter($rows, ResultRows::confirmed(...)))]);
    }
}
