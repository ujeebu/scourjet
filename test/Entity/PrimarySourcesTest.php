<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\GapFillCandidates;
use App\Lib\Harvester\Entity\{MergePolicy, Normalizer};
use App\Lib\Harvester\Parked;
use PHPUnit\Framework\TestCase;

/**
 * An entity's own site is the authority for its values (primary_sources, parked): a value read only on a listing is read
 * again on the entity's own site, and where the two disagree the own site's stands, the listing's kept in its sources.
 * Made-up rows, modelled on the comparison study's conference listings (a month-only date, a start date a listing got wrong).
 */
final class PrimarySourcesTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'required' => true, 'role' => 'identity'],
        ['name' => 'start_date', 'type' => 'date'],
        ['name' => 'city', 'type' => 'string'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
    ];

    protected function tearDown(): void { putenv(Parked::ENV); }

    private static function row(): DatasetRow
    {
        $listing = ['url' => 'https://conference-list.test/2027', 'host' => 'conference-list.test', 'at' => '2026-11-19T10:00:00Z'];
        $fields = ['name' => 'Northwind AI Summit', 'start_date' => '2027-01-01', 'city' => 'Lyon', 'website' => 'https://northwind-ai.test'];
        return new DatasetRow('r1', 'd1', 1, $fields, $listing, [], 60, 'pending', null, 'k1',
            array_map(static fn($v): array => [['value' => $v] + $listing], $fields), [$listing]);
    }

    public function test_the_own_sites_value_stands_against_a_listings_and_the_listings_stays_in_its_sources(): void
    {
        putenv(Parked::ENV . '=primary_sources');
        $policy = new MergePolicy(self::SCHEMA, Normalizer::forLocation(null));
        $own = ['url' => 'https://www.northwind-ai.test/', 'host' => 'www.northwind-ai.test', 'at' => '2026-11-19T11:00:00Z', 'via' => 'fill'];
        $after = $policy->merge(self::row(), ['start_date' => '2027-01-13', 'city' => 'Lyon', 'name' => 'Northwind AI Summit 2027'], $own);
        $this->assertSame('2027-01-13', $after->fields['start_date'], 'the own site wins');
        $this->assertSame('Northwind AI Summit', $after->fields['name'], 'never the identity');
        $this->assertSame(['2027-01-01', '2027-01-13'], array_column($after->fieldSources['start_date'], 'value'), 'the listing\'s value stays in its sources');
        $this->assertSame(['start_date' => ['was' => '2027-01-01', 'url' => 'https://www.northwind-ai.test/']], $after->notes['own_site']);
        // Another site saying otherwise is no authority: the stored value stands.
        $other = ['url' => 'https://events-blog.test/a', 'host' => 'events-blog.test', 'at' => '2026-11-19T11:00:00Z'];
        $this->assertSame('2027-01-01', $policy->merge(self::row(), ['start_date' => '2027-02-02'], $other)->fields['start_date']);
    }

    public function test_off_the_merge_and_the_fills_pages_are_as_before(): void
    {
        $policy = new MergePolicy(self::SCHEMA, Normalizer::forLocation(null));
        $own = ['url' => 'https://www.northwind-ai.test/', 'host' => 'www.northwind-ai.test', 'at' => '2026-11-19T11:00:00Z', 'via' => 'fill'];
        $after = $policy->merge(self::row(), ['start_date' => '2027-01-13'], $own);
        $this->assertSame('2027-01-01', $after->fields['start_date']);
        $this->assertArrayNotHasKey('own_site', $after->notes);
        $this->assertSame([], GapFillCandidates::toConfirm(self::row(), self::SCHEMA));
    }

    public function test_values_read_only_off_the_own_site_are_read_there_again(): void
    {
        putenv(Parked::ENV . '=primary_sources');
        $this->assertSame(['start_date', 'city'], GapFillCandidates::toConfirm(self::row(), self::SCHEMA));
        // A value its own site gave already is confirmed; a row with no own site has nothing to confirm.
        $row = self::row();
        $sources = $row->fieldSources;
        $sources['city'][] = ['value' => 'Lyon', 'url' => 'https://northwind-ai.test/venue', 'host' => 'northwind-ai.test'];
        $this->assertSame(['start_date'], GapFillCandidates::toConfirm($row->with(['fieldSources' => $sources]), self::SCHEMA));
        $this->assertSame([], GapFillCandidates::toConfirm($row->with(['fields' => ['website' => ''] + $row->fields]), self::SCHEMA));
        $this->assertSame(['start_date', 'city'], GapFillCandidates::wantedFields(self::row(), self::SCHEMA, 'pass-1'));
    }

    public function test_the_planner_is_told_only_with_the_change_on(): void
    {
        $cfg = \App\Lib\Harvester\JobConfig::fromArray(['objective' => 'AI conferences in Europe in 2027', 'schema' => self::SCHEMA, 'sources' => ['mode' => 'search']]);
        $llm = (new \App\Lib\Harvester\Llm\FakeLlm())->pushExtract(['seed_queries' => ['a']])->pushExtract(['seed_queries' => ['a']]);
        (new \App\Lib\Harvester\Planner($llm, 'm'))->plan($cfg);
        $this->assertStringNotContainsString('PRIMARY SOURCES', $llm->calls[0]['messages'][0]['content']);
        putenv(Parked::ENV . '=primary_sources');
        (new \App\Lib\Harvester\Planner($llm, 'm'))->plan($cfg);
        $this->assertStringContainsString('PRIMARY SOURCES — prefer the sources that hold the rows first-hand', $llm->calls[1]['messages'][0]['content']);
    }
}
