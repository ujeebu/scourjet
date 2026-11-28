<?php

declare(strict_types=1);

namespace App\Test\Engine\Memory;

use App\Lib\Engine\Memory\LearnedSites;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Knowledge\RulesStore;
use PHPUnit\Framework\TestCase;

final class LearnedSitesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_learned_' . getmypid() . '_' . bin2hex(random_bytes(3));
        mkdir($this->dir . '/knowledge', 0777, true);
        copy(dirname(__DIR__) . '/fixtures/learned-rules.json', $this->dir . '/knowledge/rules.json');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/knowledge/*') ?: [] as $f) { if (is_file($f)) { unlink($f); } }
        foreach ([$this->dir . '/knowledge', $this->dir] as $d) { if (is_dir($d)) { rmdir($d); } }
    }

    /** A search of the fixture's kind ("craft bakery": the store's "bakery" and "artisan bakery" are its kind). */
    public static function ds(string $entity = 'craft bakery', array $terms = ['craft bakeries', 'bread shops']): Dataset
    {
        return Dataset::fromArray(['id' => 'd1', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'x',
            'schema' => [['name' => 'business_name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone_number', 'type' => 'phone'],
                ['name' => 'website', 'type' => 'url', 'role' => 'meta'], ['name' => 'city', 'type' => 'string']],
            'sources' => ['entity_type' => $entity, 'entity_terms' => $terms], 'providers' => [], 'budget' => [], 'dedupKey' => [],
            'output' => [], 'status' => DatasetStatus::Draft->value, 'stats' => []]);
    }

    public static function sites(string $file): LearnedSites
    {
        return new LearnedSites(static fn(Dataset $d): HostKnowledge => new HostKnowledge(new RulesStore($file)),
            static fn(Dataset $d): ?string => trim((string) ($d->sources['entity_type'] ?? '')) === '' ? null : 'head:bakery');
    }

    private function learned(): LearnedSites
    {
        return self::sites($this->dir . '/knowledge/rules.json');
    }

    public function test_the_planner_is_told_what_each_site_and_tool_cost_a_kept_row_cheapest_first(): void
    {
        $lines = $this->learned()->lines(self::ds());
        $this->assertSame([
            'maps_search (measured on earlier searches): 40 kept rows for 20 credits over 4 calls, 0.5 credits a kept row',
            // The tool outcomes count more of its rows (25) than its one noted search (20): theirs stands, and no search count is said.
            "dense-list.test's pages (measured on earlier searches): 25 kept rows found by web_search; 20 credits over 2 pages read there, 0.8 credits a kept row",
            'web_search (measured on earlier searches): 30 kept rows for 300 credits over 3 calls, 10 credits a kept row',
            "detail-only.test's pages (measured on earlier searches): 24 kept rows in 2 searches, found by web_search; 400 credits over 5 pages read there, 17 credits a kept row; "
                . "phone_number, website only on each entry's own page there",
            "unpriced.test's pages (measured on earlier searches): 3 kept rows in 1 search; specialty only on each entry's own page there",
            'news_search (measured on earlier searches): 0 kept rows for 25 credits over 5 calls',
        ], $lines);
        $this->assertCount(2, $this->learned()->lines(self::ds(), 2), 'capped');
    }

    public function test_kinds_are_matched_as_v1_matches_them(): void
    {
        $text = implode("\n", $this->learned()->lines(self::ds()));
        // "artisan bakery" shares a word form with the search's kind ("bread shops"): its rows count at detail-only.test (9 + 15).
        $this->assertStringContainsString('24 kept rows in 2 searches', $text);
        // "industrial bakery" ends in the same word but shares no term, "bakery supplier" and "florist" are other kinds.
        $this->assertStringNotContainsString('factory.test', $text);
        $this->assertStringNotContainsString('supplier.test', $text);
        $this->assertStringNotContainsString('flowers.test', $text);
        // A search's own result host (its rows were its results, no page of it read) is its tool's line, not a site's.
        $this->assertStringNotContainsString('results-only.test', $text);
        // The gap fill is no source of rows.
        $this->assertStringNotContainsString('fill', $text);
    }

    public function test_nothing_is_learned_for_an_unknown_kind(): void
    {
        $this->assertSame([], $this->learned()->lines(self::ds('', [])));
        $this->assertSame([], $this->learned()->familyPriors(self::ds('', [])));
        $this->assertSame([], self::sites($this->dir . '/knowledge/none.json')->lines(self::ds()), 'no store yet: nothing');
    }

    public function test_a_learned_host_is_a_weaker_prior_from_its_measured_rows_and_credits(): void
    {
        $w = (float) Thresholds::get('prior.learned_weight');
        $fill = (float) Thresholds::get('action.default_fill');
        $p = $this->learned()->familyPriors(self::ds());
        $this->assertSame(['rows' => 25.0, 'cost' => 20.0, 'value' => 25 * $fill, 'weight' => $w], $p['page:dense-list.test']);
        $this->assertSame(['rows' => 24.0, 'cost' => 400.0, 'value' => 24 * $fill, 'weight' => $w], $p['page:detail-only.test']);
        $this->assertArrayNotHasKey('page:unpriced.test', $p, 'no cost measured: no prior, never a zero');
        $this->assertLessThan(1.0, $w, 'weaker than v2\'s own memory');
    }

    public function test_a_snapshot_restores_what_the_pass_read_in_a_replay_storage(): void
    {
        $snap = $this->learned()->snapshot(self::ds());
        $this->assertSame('knowledge/rules.json', $snap['file']);
        $this->assertSame(['bakery', 'artisan bakery'], array_keys($snap['productive']));
        $this->assertSame(['head:bakery'], array_keys($snap['tools']['serp:maps']));
        $this->assertArrayNotHasKey('head:florist', $snap['tools']['serp:news'], 'another kind\'s outcome is not this pass\'s');
        $other = $this->dir . '/replay';
        LearnedSites::restore($other, $snap);
        $restored = (new RulesStore($other . '/knowledge/rules.json'))->raw();
        $this->assertSame($snap['productive'], $restored['productive']);
        $this->assertSame($snap['tools'], $restored['tools']);
        LearnedSites::restore($other, ['file' => '../escape/rules.json'] + $snap);
        $this->assertFileDoesNotExist($this->dir . '/escape/rules.json');
        foreach (glob($other . '/knowledge/*') ?: [] as $f) { unlink($f); }
        rmdir($other . '/knowledge');
        rmdir($other);
    }
}
