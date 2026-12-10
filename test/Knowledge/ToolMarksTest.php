<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Knowledge\{RulesStore, ToolBackfill, ToolCatalog, ToolMarks, ToolOutcomes};
use App\Lib\Harvester\Repository\RowStores;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use App\Test\Support\TestDir;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

/**
 * The tool evaluation's competitors baseline (2026-11-16): web search kept 17 rows, all of them
 * wrong (another subject's competitors), and the store learned "web search: 100% kept" for the kind.
 * A tool's outcome is now what it gave right: kept, less the rows the user cut or marked wrong since,
 * or an offline check found wrong (ToolMarks), the raw counts kept beside.
 */
final class ToolMarksTest extends TestCase
{
    private static function row(string $id, int $cycle, string $url, string $state = 'pending', array $cellMarks = []): DatasetRow
    {
        return new DatasetRow($id, 'ds1', $cycle, ['name' => $id], ['source' => 'extract', 'url' => $url], [], 50, $state, null, $id, cellMarks: $cellMarks);
    }

    /** A pass whose web search found rows a, b, c on one page and the answer engine row d on another. */
    private static function pass(RulesStore $rules): array
    {
        $ledger = new ToolLedger(null, 'head:competitor');
        $ledger->sawPage('serp:search', ['source' => 'extract', 'url' => 'https://dir.test/alternatives']);
        $ledger->sawPage('answer:chatgpt', ['source' => 'extract', 'url' => 'https://d.test/']);
        $sum = $ledger->summary(0.0);
        $sum['tools']['serp:search'] = ['calls' => 4, 'credits' => 40.0];
        $sum['tools']['answer:chatgpt'] = ['calls' => 1, 'credits' => 40.0];
        $rows = [self::row('a', 1, 'https://dir.test/alternatives'), self::row('b', 1, 'https://dir.test/alternatives'), self::row('c', 1, 'https://dir.test/alternatives'),
            self::row('d', 1, 'https://d.test/')];
        ToolOutcomes::note($rules, $sum, $rows, 1);
        ToolMarks::remember($rules, 'ds1', $sum, $rows, 1);
        return $rows;
    }

    public function test_a_row_the_user_cuts_or_marks_wrong_counts_against_the_tool_that_found_it_and_clearing_it_takes_it_back(): void
    {
        $rules = new RulesStore(null);
        $rows = self::pass($rules);
        $st = static fn(string $tool): array => ToolOutcomes::stats($rules->toolOutcomes(), $tool, 'head:competitor', 1);
        $this->assertSame([3.0, 0.0, 3.0], [$st('serp:search')['kept'], $st('serp:search')['wrong'], $st('serp:search')['correct']]);

        // The user cuts a, and marks a value of b wrong: two of the web search's three rows are wrong.
        ToolMarks::noteMarks($rules, 'ds1', [$rows[0]->with(['reviewState' => 'cut', 'reviewCode' => 'wrong_entity'])]);
        ToolMarks::noteMarks($rules, 'ds1', [$rows[1]->with(['cellMarks' => ['name' => ['code' => 'wrong_value']]])]);
        $this->assertSame([3.0, 2.0, 1.0], [$st('serp:search')['kept'], $st('serp:search')['wrong'], $st('serp:search')['correct']], 'kept stays the raw count');
        $this->assertEqualsWithDelta(1 / 3, $st('serp:search')['precision'], 1e-4, 'precision is the share right');
        $this->assertEqualsWithDelta(2.5, $st('serp:search')['correct_per_100_credits'], 1e-9);
        $this->assertSame(0.0, $st('answer:chatgpt')['wrong'], 'another tool\'s rows are its own');

        // Marking again counts once; keeping the row takes it back.
        ToolMarks::noteMarks($rules, 'ds1', [$rows[0]->with(['reviewState' => 'cut', 'reviewCode' => 'duplicate'])]);
        $this->assertSame(2.0, $st('serp:search')['wrong']);
        ToolMarks::noteMarks($rules, 'ds1', [$rows[0]->with(['reviewState' => 'kept'])]);
        $this->assertSame(1.0, $st('serp:search')['wrong']);

        // An offline check (the evaluation's invariants) finds c wrong.
        ToolMarks::checked($rules, 'ds1', ['c']);
        $this->assertSame(2.0, $st('serp:search')['wrong']);
    }

    public function test_the_marks_are_kept_beside_the_store_and_the_store_keeps_counts_only(): void
    {
        $dir = sys_get_temp_dir() . '/sj_toolmarks_' . getmypid() . '_' . bin2hex(random_bytes(3));
        try {
            $rules = new RulesStore("$dir/knowledge/rules.json");
            $rows = self::pass($rules);
            ToolMarks::noteMarks($rules, 'ds1', [$rows[2]->with(['reviewState' => 'cut', 'reviewCode' => 'other'])]);
            $again = new RulesStore("$dir/knowledge/rules.json");
            $this->assertSame(1, (int) $again->toolOutcomes()['serp:search']['head:competitor']['wrong']);
            $this->assertFileExists("$dir/knowledge/tool-rows/ds1.json");
            $this->assertStringNotContainsString('ds1', (string) file_get_contents("$dir/knowledge/rules.json"), 'no search id in the store');
        } finally {
            foreach (["$dir/knowledge/tool-rows/ds1.json", "$dir/knowledge/rules.json", "$dir/knowledge/rules.json.lock"] as $f) { @unlink($f); }
            @rmdir("$dir/knowledge/tool-rows");
            @rmdir("$dir/knowledge");
            @rmdir($dir);
        }
    }

    public function test_the_backfill_counts_a_row_the_user_cut_or_marked_wrong_as_kept_and_wrong(): void
    {
        $cursors = [(new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SERP_QUERY, 'x alternatives', '', []))->toArray()];
        $q = $cursors[0]['id'] ?? (new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::SERP_QUERY, 'x alternatives', '', []))->id();
        $cursors[] = (new \App\Lib\Harvester\Frontier\Cursor(\App\Lib\Harvester\Frontier\Cursor::LISTING, 'https://dir.test/alt', 'dir.test', [], 'plan', $q))->toArray();
        $src = ['source' => 'extract', 'url' => 'https://dir.test/alt'];
        $out = ToolBackfill::ofSearch($cursors, [
            ['source' => $src, 'reviewState' => 'pending'],
            ['source' => $src, 'reviewState' => 'cut', 'reviewCode' => 'wrong_entity'],          // the user's cut
            ['source' => $src, 'reviewState' => 'cut', 'reviewCode' => null],                    // the engine's
            ['source' => $src, 'reviewState' => 'pending', 'cellMarks' => ['name' => ['code' => 'other_entity']]],
        ]);
        $this->assertSame([4, 3, 1, 2], [$out['serp:search']['rows'], $out['serp:search']['kept'], $out['serp:search']['cut'], $out['serp:search']['wrong']]);
    }

    /** The backfill reads a stored search's rows where they are kept: here its database, the files it moved from kept aside. */
    #[RequiresPhpExtension('pdo_sqlite')]
    public function test_the_backfill_reads_the_rows_of_a_search_kept_in_its_database(): void
    {
        $dir = TestDir::make('sj_toolbackfill_');
        try {
            $q = new Cursor(Cursor::SERP_QUERY, 'x alternatives', '', []);
            $listing = new Cursor(Cursor::LISTING, 'https://dir.test/alt', 'dir.test', [], 'plan', $q->id());
            mkdir("$dir/datasets");
            mkdir("$dir/frontier");
            file_put_contents("$dir/datasets/ds1.json", json_encode(['id' => 'ds1', 'sources' => ['entity_type' => 'competitor'], 'schema' => []]));
            file_put_contents("$dir/frontier/ds1.json", json_encode(['cursors' => [$q->toArray(), $listing->toArray()]]));
            $stores = new RowStores("$dir/rows", true);
            foreach ([self::row('a', 1, 'https://dir.test/alt'), self::row('b', 1, 'https://dir.test/alt', 'cut')->with(['reviewCode' => 'wrong_entity']),
                self::row('c', 1, 'https://dir.test/alt')] as $r) {
                $stores->save($r);
            }
            $this->assertSame('db', $stores->storeOf('ds1'));
            $this->assertSame([], glob("$dir/rows/ds1/*.json"), 'no row file where the backfill used to look');

            $out = ToolBackfill::fromStorage($dir, ToolCatalog::fromParts(null, []))['by_dataset']['ds1']['tools']['serp:search'];
            $this->assertSame([3, 3, 0, 1], [$out['rows'], $out['kept'], $out['cut'], $out['wrong']]);
        } finally {
            (new SqliteRowRepository("$dir/rows"))->forget('ds1');
            TestDir::remove($dir, 'sj_toolbackfill_');
        }
    }
}
