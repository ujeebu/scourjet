<?php

declare(strict_types=1);

namespace App\Test\Engine\Store;

use App\Lib\Clock;
use App\Lib\Engine\Store\KnowledgeStore;
use App\Lib\Engine\Store\V1KnowledgeImport;

final class V1KnowledgeImportTest extends DbTestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/rules.sample.json';

    private KnowledgeStore $k;

    private const T0 = 1800000000;

    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        Clock::runFrom(null);
        foreach ($this->temp as $f) {
            @unlink($f);
        }
        $this->temp = [];
    }

    /**
     * The dump without its updated_at columns: the clock advances with the wall clock, so those
     * are only checked by range.
     *
     * @param array<string, list<array>> $d
     * @return array<string, list<array>>
     */
    private static function strip(array $d): array
    {
        return array_map(static fn (array $rows) => array_map(static function (array $r) {
            unset($r['updated_at']);
            return $r;
        }, $rows), $d);
    }

    /** @return list<int> */
    private static function updatedAt(array $d): array
    {
        return array_map('intval', array_merge(array_column($d['host_facts'], 'updated_at'), array_column($d['source_stats'], 'updated_at')));
    }

    /** The array with every object's keys sorted, at any depth (lists keep their order). */
    private static function keySorted(array $a): array
    {
        if (!array_is_list($a)) {
            ksort($a, SORT_STRING);
        }
        return array_map(static fn ($v) => is_array($v) ? self::keySorted($v) : $v, $a);
    }

    /** @param array<string, mixed> $v1 */
    private function file(array|string $v1): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 't7-');
        file_put_contents($f, is_string($v1) ? $v1 : json_encode($v1));
        return $this->temp[] = $f;
    }

    /** @return array<string, mixed> */
    private function fixture(): array
    {
        return json_decode((string) file_get_contents(self::FIXTURE), true);
    }

    protected function setUp(): void
    {
        Clock::runFrom(self::T0);
        foreach (['host_facts', 'source_stats', 'extractors'] as $t) {
            self::$db->exec("DELETE FROM $t");
        }
        $this->k = new KnowledgeStore(self::$db);
    }

    /** @return array<string, list<array>> */
    private function dump(): array
    {
        $out = [];
        foreach (['host_facts' => 'host', 'source_stats' => 'kind, host', 'extractors' => 'layout'] as $t => $order) {
            $out[$t] = self::$db->query("SELECT * FROM $t ORDER BY $order")->fetchAll();
        }
        return $out;
    }

    public function test_hosts_layouts_and_recipes_are_imported(): void
    {
        $r = V1KnowledgeImport::run(self::FIXTURE, $this->k);

        $this->assertSame(['hosts' => 3, 'extractors' => 1, 'source_rows' => 3, 'skipped' => 1], $r);
        $x = $this->k->extractor('beta.example|/item/{slug}|record');
        $this->assertNotNull($x);
        $this->assertSame('beta.example', $x['host']);
        $this->assertSame(0.8, $x['score']);
        $this->assertSame(1794692809, $x['checked_at']);
        $this->assertSame('35baed2d0bca0509', $x['program']['fingerprint']);
        $this->assertSame(4102444800, $x['program']['meta']['expires_at']);
        $this->assertNull($this->k->extractor('beta.example|/item/{slug}|list'), 'an expired recipe is skipped');
    }

    public function test_source_rows_sum_v1_figures_per_kind_and_host(): void
    {
        V1KnowledgeImport::run(self::FIXTURE, $this->k);

        $rows = $this->k->sourceStats('sample kind one', '', '');
        $this->assertCount(2, $rows);
        $this->assertSame('alpha.example', $rows[0]['host']);
        $this->assertSame('v1', $rows[0]['source_type']);
        $this->assertSame(7, (int) $rows[0]['rows_found']);
        $this->assertSame(4, (int) $rows[0]['rows_verified']);
        $this->assertSame(0, (int) $rows[0]['searches']);
        $this->assertSame(3, (int) $rows[1]['rows_found']);
    }

    public function test_running_the_migration_twice_leaves_the_same_rows(): void
    {
        V1KnowledgeImport::run(self::FIXTURE, $this->k);
        $once = $this->dump();
        $this->assertNotSame([], $once['source_stats']);
        V1KnowledgeImport::run(self::FIXTURE, $this->k);

        $this->assertSame(self::strip($once), self::strip($this->dump()));
    }

    public function test_a_later_run_changes_only_the_updated_at_columns(): void
    {
        V1KnowledgeImport::run(self::FIXTURE, $this->k);
        $once = $this->dump();
        Clock::runFrom(self::T0 + 3600);
        V1KnowledgeImport::run(self::FIXTURE, $this->k);
        $twice = $this->dump();

        $this->assertSame(self::strip($once), self::strip($twice));
        $first = self::updatedAt($once);
        $second = self::updatedAt($twice);
        $this->assertNotSame([], $first);
        $this->assertGreaterThanOrEqual(self::T0, min($first));
        $this->assertLessThan(self::T0 + 3600, max($first));
        $this->assertGreaterThanOrEqual(self::T0 + 3600, min($second));
    }

    public function test_a_dropped_recipe_is_skipped(): void
    {
        $v1 = $this->fixture();
        $v1['hosts']['beta.example']['layouts']['/item/{slug}']['recipes']['record']['meta']['dropped_at'] = 1794700000;

        $r = V1KnowledgeImport::run($this->file($v1), $this->k);

        $this->assertSame(0, $r['extractors']);
        $this->assertSame(2, $r['skipped']);
        $this->assertNull($this->k->extractor('beta.example|/item/{slug}|record'));
    }

    public function test_malformed_files_give_a_clear_error(): void
    {
        $bad = $this->fixture();
        $bad['productive']['sample kind one']['alpha.example'] = ['x' => 'oops'];
        foreach ([$this->file('{not json'), $this->file('[]'), $this->file($bad)] as $f) {
            $thrown = null;
            try {
                V1KnowledgeImport::run($f, $this->k);
            } catch (\RuntimeException $e) {
                $thrown = $e;
            }
            $this->assertNotNull($thrown, 'no error for ' . basename($f));
            $this->assertStringContainsString('v1 knowledge', $thrown->getMessage());
        }
        $this->assertSame(0, (int) self::$db->query('SELECT COUNT(*) FROM host_facts')->fetchColumn(), 'a refused file writes nothing');
    }

    public function test_a_second_run_keeps_source_rows_from_other_sources(): void
    {
        $this->k->addSourceStats(['kind' => 'sample kind one', 'place' => '', 'lang' => '', 'source_type' => 'search', 'host' => 'alpha.example', 'rows_found' => 5]);
        V1KnowledgeImport::run(self::FIXTURE, $this->k);
        V1KnowledgeImport::run(self::FIXTURE, $this->k);

        $rows = $this->k->sourceStats('sample kind one', '', '');
        $this->assertSame(['search', 'v1', 'v1'], array_column($rows, 'source_type'));
        $this->assertSame(5, (int) $rows[0]['rows_found']);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->k->putHostFacts('kept.example', ['pages' => 1]);
        $before = $this->dump();

        $r = V1KnowledgeImport::run(self::FIXTURE, $this->k, true);

        $this->assertSame(['hosts' => 3, 'extractors' => 1, 'source_rows' => 3, 'skipped' => 1], $r);
        $this->assertSame($before, $this->dump());
    }

    public function test_a_host_fact_is_kept_whole(): void
    {
        V1KnowledgeImport::run(self::FIXTURE, $this->k);

        $v1 = json_decode((string) file_get_contents(self::FIXTURE), true);
        foreach ($v1['hosts'] as $host => $h) {
            // JSONB keeps every key, value and type, and each list's order; an object's keys come back in its own order
            $this->assertSame(self::keySorted($h['facts']), self::keySorted($this->k->hostFacts($host)), $host);
        }
        $this->assertSame([21, 19], $this->k->hostFacts('alpha.example')['detail_yield']['phone']);
    }

    public function test_person_named_keys_in_facts_are_dropped(): void
    {
        $this->k->putHostFacts('p.example', ['pages' => 2, 'site_contacts' => ['founder:123' => ['at' => 'x'], 'phone:9' => ['at' => 'y']], 'ceo' => 'n']);

        $this->assertSame(['pages' => 2, 'site_contacts' => ['phone:9' => ['at' => 'y']]], $this->k->hostFacts('p.example'));
    }

    public function test_host_facts_use_the_graphs_token_guard(): void
    {
        $this->k->putHostFacts('q.example', ['pages' => 1, 'ceo_name' => 'n', 'contact_email:1' => 'e', 'CEO name' => 'n', 'nested' => ['managing_director' => 'm', 'tier' => 'standard']]);
        $this->assertSame(['pages' => 1, 'nested' => ['tier' => 'standard']], $this->k->hostFacts('q.example'));

        $own = new KnowledgeStore(self::$db, new \App\Lib\Engine\Contract\PersonGuard(['widget']));
        $own->putHostFacts('r.example', ['widget_owner' => 1, 'pages' => 3]);
        $this->assertSame(['pages' => 3], $own->hostFacts('r.example'));
    }

    public function test_a_knowledge_store_with_no_person_list_is_refused(): void
    {
        $this->expectException(\LogicException::class);
        new KnowledgeStore(self::$db, new \App\Lib\Engine\Contract\PersonGuard([]));
    }

    public function test_source_stats_are_added_to_not_replaced(): void
    {
        $row = ['kind' => 'k', 'place' => 'p', 'lang' => 'l', 'source_type' => 'search', 'host' => 'h.example', 'searches' => 1, 'rows_found' => 4, 'ai_usd' => 0.5];
        $this->k->addSourceStats($row);
        $this->k->addSourceStats($row + ['pages' => 2]);

        $r = $this->k->sourceStats('k', 'p', 'l');
        $this->assertCount(1, $r);
        $this->assertSame([2, 2, 8], [(int) $r[0]['searches'], (int) $r[0]['pages'], (int) $r[0]['rows_found']]);
        $this->assertEqualsWithDelta(1.0, (float) $r[0]['ai_usd'], 0.00001);
    }

    public function test_an_unreadable_file_is_refused(): void
    {
        $this->expectException(\RuntimeException::class);
        V1KnowledgeImport::run(__DIR__ . '/no-such-file.json', $this->k);
    }
}
