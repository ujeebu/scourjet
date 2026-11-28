<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\EntityResolver;
use App\Lib\Harvester\Entity\MatchResult;
use App\Lib\Harvester\Entity\NameForms;
use App\Lib\Harvester\Entity\Normalizer;
use PHPUnit\Framework\TestCase;

/**
 * One event (or any entity) written three ways on three sites: an acronym in brackets after its
 * expansion, a year glued to or written after the name, the place inside the name. On a shared
 * key, with the row's own dates or place agreeing, they are one entity; without that
 * corroboration, or with another year, place or name left, they stay apart.
 */
final class NameFormsTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'conference_name', 'type' => 'string', 'role' => 'identity', 'required' => true],
        ['name' => 'start_date', 'type' => 'date', 'role' => 'value'],
        ['name' => 'end_date', 'type' => 'date', 'role' => 'value'],
        ['name' => 'city', 'type' => 'string', 'role' => 'value'],
        ['name' => 'country', 'type' => 'string', 'role' => 'value'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta', 'validator' => 'url'],
    ];

    private static function row(string $id, array $fields, string $host): DatasetRow
    {
        $seen = ['host' => $host, 'url' => "https://$host/events", 'at' => '2026-11-10T09:00:00Z'];
        return new DatasetRow($id, 'd1', 1, $fields, ['host' => $host, 'url' => $seen['url']], [], 60, 'pending', null,
            'raw:' . $id, array_map(static fn($v) => [['value' => $v] + $seen], array_filter($fields, static fn($v) => $v !== '')), [$seen]);
    }

    private static function decide(DatasetRow $stored, DatasetRow $cand, array $others = []): MatchResult
    {
        $r = EntityResolver::fromRows([$stored, ...$others], self::SCHEMA, Normalizer::forLocation(''));
        return $r->match($cand->fields, self::SCHEMA, [], $cand->fieldSources);
    }

    private const SITE = 'https://www.mwcbarcelona.com';

    public function test_the_three_ways_one_event_was_written_merge_on_its_website(): void
    {
        $expansion = self::row('a', ['conference_name' => 'Mobile World Congress (MWC)', 'start_date' => 'March 2027', 'city' => 'Barcelona', 'country' => 'Spain', 'website' => self::SITE], 'galliumventures.com');
        $glued = self::row('b', ['conference_name' => 'MWC27', 'start_date' => '2027-03-01', 'end_date' => '2027-03-04', 'city' => 'Barcelona', 'country' => 'Spain', 'website' => self::SITE], 'cloudtango.net');
        $placed = self::row('c', ['conference_name' => 'MWC Barcelona 2027', 'start_date' => '2027-03-01', 'end_date' => '2027-03-04', 'city' => 'Barcelona', 'country' => 'Spain', 'website' => self::SITE], 'thectoclub.com');

        foreach ([[$expansion, $glued], [$expansion, $placed], [$glued, $placed], [$placed, $expansion], [$glued, $expansion], [$placed, $glued]] as [$stored, $cand]) {
            $m = self::decide($stored, $cand);
            $this->assertSame(MatchResult::MERGE, $m->kind, $cand->fields['conference_name'] . ' / ' . $stored->fields['conference_name']);
            $this->assertSame('website', $m->via);
        }
    }

    public function test_another_edition_stays_apart(): void
    {
        $y27 = self::row('a', ['conference_name' => 'MWC Barcelona 2027', 'start_date' => '2027-03-01', 'city' => 'Barcelona', 'website' => self::SITE], 'a.example');
        $y26 = self::row('b', ['conference_name' => 'MWC26', 'start_date' => '2026-03-02', 'city' => 'Barcelona', 'website' => self::SITE], 'b.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($y27, $y26)->kind);
        // The year in the name is no date of the row: it stays in the name and tells the editions apart.
        $named26 = self::row('c', ['conference_name' => 'MWC Barcelona 2026', 'city' => 'Barcelona', 'website' => self::SITE], 'c.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($y27, $named26)->kind);
    }

    public function test_another_place_of_one_organiser_stays_apart(): void
    {
        $site = 'https://www.gsma.com';
        $bcn = self::row('a', ['conference_name' => 'MWC Barcelona 2027', 'start_date' => '2027-03-01', 'city' => 'Barcelona', 'website' => $site], 'a.example');
        $sha = self::row('b', ['conference_name' => 'MWC Shanghai 2027', 'start_date' => '2027-03-01', 'city' => 'Shanghai', 'website' => $site], 'b.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($bcn, $sha)->kind);
        // Same dates, no place on one side: the other's place word stays in its name.
        $kigali = self::row('c', ['conference_name' => 'MWC Kigali 2027', 'start_date' => '2027-03-01', 'website' => $site], 'c.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($bcn, $kigali)->kind);
    }

    public function test_without_dates_or_place_agreeing_nothing_is_dropped(): void
    {
        // No dates and no place on either side: the year and the place are left in the names.
        $a = self::row('a', ['conference_name' => 'MWC Barcelona 2027', 'website' => self::SITE], 'a.example');
        $b = self::row('b', ['conference_name' => 'MWC27', 'website' => self::SITE], 'b.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($a, $b)->kind);
    }

    public function test_another_name_left_once_the_year_and_place_are_dropped_stays_apart(): void
    {
        $site = 'https://www.techevents.example';
        $a = self::row('a', ['conference_name' => 'Barcelona Tech Week 2027', 'start_date' => '2027-03-01', 'city' => 'Barcelona', 'website' => $site], 'a.example');
        $b = self::row('b', ['conference_name' => 'MWC Barcelona 2027', 'start_date' => '2027-03-01', 'city' => 'Barcelona', 'website' => $site], 'b.example');
        $this->assertNotSame(MatchResult::MERGE, self::decide($a, $b)->kind);
    }

    public function test_a_name_left_empty_or_generic_once_reduced_names_nothing(): void
    {
        $this->assertSame([], NameForms::reduce(['barcelona', '2027'], ['2027'], ['barcelona']));
    }

    public function test_an_acronym_in_brackets_stands_for_its_expansion(): void
    {
        $site = 'https://icml.cc';
        $full = self::row('a', ['conference_name' => 'International Conference on Machine Learning (ICML)', 'start_date' => '2027-07-12', 'city' => 'Seoul', 'website' => $site], 'a.example');
        $short = self::row('b', ['conference_name' => 'ICML 2027 Seoul', 'start_date' => '2027-07-12', 'end_date' => '2027-07-18', 'city' => 'Seoul', 'website' => $site], 'b.example');
        $this->assertSame(MatchResult::MERGE, self::decide($full, $short)->kind);
        $expanded = self::row('c', ['conference_name' => 'International Conference on Machine Learning 2027', 'start_date' => '2027-07-12', 'city' => 'Seoul', 'website' => $site], 'c.example');
        // An acronym stands for its expansion only where a name writes both: two rows that each
        // write one form alone are not read as one (no guessed expansions).
        $this->assertNotSame(MatchResult::MERGE, self::decide($short, $expanded)->kind);
    }

    public function test_bracket_aliases(): void
    {
        $this->assertSame([['mobile', 'world', 'congress'], ['mwc']], NameForms::aliases('Mobile World Congress (MWC)'));
        $this->assertSame([['international', 'conference', 'on', 'machine', 'learning', '2027'], ['icml', '2027']],
            NameForms::aliases('International Conference on Machine Learning (ICML) 2027'));
        $this->assertSame([], NameForms::aliases('Web Summit (Lisbon)'), 'a bracket that is not the initials of the words before it');
        $this->assertSame([], NameForms::aliases('Clinique (CDA)'));
    }

    public function test_reduced_forms(): void
    {
        $this->assertSame(['mwc'], NameForms::reduce(['mwc27'], ['2027'], []));
        $this->assertSame(['mwc'], NameForms::reduce(['mwc', 'barcelona', '2027'], ['2027'], ['barcelona', 'spain']));
        $this->assertSame(['mwc', '2026'], NameForms::reduce(['mwc', '2026'], ['2027'], []), 'another year stays');
        $this->assertSame(['mwc26'], NameForms::reduce(['mwc26'], ['2027'], []));
        $this->assertSame(['galaxy', 's27'], NameForms::reduce(['galaxy', 's27'], ['2027'], []), 'one letter and digits is a code');
    }
}
