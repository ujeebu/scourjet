<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\PassTally;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

/**
 * Engine v2's tally checks a row of the pass again each time a fill or a detail read saves it (recheckSaved): the row
 * target counts only rows whose values, as saved, pass the request's own checks. A row counted while its date was unknown
 * that its own page dates outside the requested range counts no more (and no more for its host); one a later save corrects
 * counts again; a row the row judge found off the subject never counts. Without a re-check (v1) a counted row stays counted.
 */
final class PassTallyRecheckTest extends TestCase
{
    private static function schema(): array
    {
        return [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'city', 'type' => 'string'], ['name' => 'start_date', 'type' => 'date']];
    }

    private static function tally(): PassTally
    {
        return new PassTally([new Field('name', 'string', true, 'high', 'identity'), new Field('city', 'string'), new Field('start_date', 'date')]);
    }

    private static function inserted(PassTally $t, string $name, bool $counts = true, array $provenance = []): void
    {
        $t->inserted(new Row(['name' => $name, 'city' => 'Berlin'], $provenance + ['url' => 'https://events.example/upcoming'], 0.0, 'new'), $counts);
    }

    private static function saved(string $name, string $date): DatasetRow
    {
        return new DatasetRow('r-' . $name, 'ds', 1, ['name' => $name, 'city' => 'Berlin', 'start_date' => $date], ['url' => 'https://events.example/upcoming'],
            [], 50, 'pending', null, 'name:' . strtolower($name));
    }

    public function test_a_row_its_own_page_dates_outside_the_range_counts_no_more(): void
    {
        $t = self::tally();
        $t->recheckSaved(static fn(DatasetRow $r): bool => str_starts_with((string) ($r->fields['start_date'] ?? ''), '2027'));
        self::inserted($t, 'Old Summit');
        self::inserted($t, 'Next Conf');
        $this->assertSame(2, $t->counted(), 'their dates unknown when listed: they count');
        $this->assertSame(['events.example' => 2], $t->countedBy());

        $t->saved(self::saved('Old Summit', '2026-12-01'), self::schema());
        $this->assertSame(1, $t->counted(), 'its own page dates it in 2026');
        $this->assertSame(['events.example' => 1], $t->countedBy(), 'nor for its host');
        $t->saved(self::saved('Old Summit', '2026-12-01'), self::schema());
        $this->assertSame(1, $t->counted(), 'saved again, uncounted once');
        $t->saved(self::saved('Next Conf', '2027-03-01'), self::schema());
        $this->assertSame(1, $t->counted(), 'still counts');
        $t->saved(self::saved('Old Summit', '2027-01-15'), self::schema());
        $this->assertSame(2, $t->counted(), 'a later save that corrects it counts it again');
    }

    public function test_a_row_the_judge_found_off_the_subject_never_counts_and_v1_keeps_its_count(): void
    {
        $t = self::tally();
        $t->recheckSaved(static fn(DatasetRow $r): bool => true);
        self::inserted($t, 'Off Topic', false, ['subject' => ['class' => 'off']]);
        $t->saved(self::saved('Off Topic', '2027-02-01'), self::schema());
        $this->assertSame(0, $t->counted());

        $v1 = self::tally();
        self::inserted($v1, 'Old Summit');
        $v1->saved(self::saved('Old Summit', '2026-12-01'), self::schema());
        $this->assertSame(1, $v1->counted(), 'v1: a counted row stays counted');
    }
}
