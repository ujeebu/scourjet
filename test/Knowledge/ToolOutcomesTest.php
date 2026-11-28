<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Campaign\ToolLedger;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Knowledge\{RulesStore, ToolOutcomes, ToolTrace};
use PHPUnit\Framework\TestCase;

/**
 * The tool knowledge base's learned layer: each pass's own accounting by tool (Campaign\ToolLedger)
 * and its rows kept and cut, added up per tool and family of row in the rules store, read back as
 * precision, kept rows per credit and per minute.
 */
final class ToolOutcomesTest extends TestCase
{
    private static function row(string $id, int $cycle, array $source, string $state = 'pending'): DatasetRow
    {
        return new DatasetRow($id, 'ds', $cycle, ['name' => $id], $source, [], 50, $state, null, $id);
    }

    public function test_a_step_is_its_root_tool_s_and_rows_are_told_to_their_tool_by_their_page(): void
    {
        $f = new Frontier('s1');
        $q = new Cursor(Cursor::SERP_QUERY, 'remote php jobs', '', []);
        $jobs = new Cursor(Cursor::JOBS_QUERY, 'remote php jobs', '', ['search_type' => 'jobs']);
        $site = new Cursor(Cursor::SITE_SEARCH, 'remoteok.com: tag=php', 'remoteok.com', ['site' => 'remoteok.com', 'search' => ['tag' => 'php']]);
        $answer = new Cursor(Cursor::SERP_QUERY, 'List up to 10...', '', ['answer_engine' => 'chatgpt', 'max' => 10]);
        foreach ([$q, $jobs, $site, $answer] as $c) { $f->add($c); }
        $listing = new Cursor(Cursor::LISTING, 'https://board.test/php', 'board.test', ['query' => 'remote php jobs'], Cursor::FROM_PLAN, $q->id());
        $lead = new Cursor(Cursor::SERP_QUERY, '"Notewell" app', '', ['lead' => 'Notewell'], Cursor::FROM_POLICY, $answer->id());
        $f->add($listing);
        $f->add($lead);
        $ledger = new ToolLedger(null, 'job_posting');
        $this->assertSame('serp:search', $ledger->toolOf($listing, $f), 'a listing a web search found is the web search\'s');
        $this->assertSame('serp:jobs', $ledger->toolOf($jobs, $f));
        $this->assertSame('site_search:remoteok.com', $ledger->toolOf($site, $f));
        $this->assertSame('answer:chatgpt', $ledger->toolOf($lead, $f), 'a name an answer gave, searched for its own page, is the answer engine\'s');
        $this->assertSame('serp:maps', (new ToolLedger(null, null, 'maps'))->toolOf(new Cursor(Cursor::SERP_QUERY, 'dentists', '', []), $f), 'a query of no type searches the search\'s own');

        $b = $ledger->begin();
        $ledger->stepped('serp:search', $q, $b, 5, 0, 0, 1);
        $ledger->stepped('serp:search', $listing, $b, 10, 4, 1, 1);
        $ledger->stepped('serp:jobs', $jobs, $b, 5, 10, 0, 1);
        $ledger->sawPage('serp:search', ['source' => 'extract', 'url' => 'https://board.test/php']);
        $ledger->sawPage('serp:jobs', ['source' => 'jobs', 'query' => 'remote php jobs']);
        $sum = $ledger->summary(30.0);
        $this->assertSame(1, $sum['tools']['serp:search']['calls'], 'the search itself is the call; its listing\'s page is a page');
        $this->assertSame(1, $sum['tools']['serp:search']['pages']);
        $this->assertSame(15.0, $sum['tools']['serp:search']['credits']);
        $this->assertSame(10.0, $sum['tools']['fill']['credits'], 'what the pass spent outside its steps');

        $rows = [
            self::row('a', 2, ['source' => 'extract', 'url' => 'https://board.test/php']),
            self::row('b', 2, ['source' => 'extract', 'url' => 'https://board.test/php'], 'cut'),
            self::row('c', 2, ['source' => 'jobs', 'query' => 'remote php jobs', 'url' => 'https://careers.test/j1']),
            self::row('d', 1, ['source' => 'jobs', 'query' => 'remote php jobs', 'url' => 'https://careers.test/j0']),   // an earlier pass's
            self::row('e', 2, ['source' => 'extract', 'url' => 'https://elsewhere.test/']),                            // a page no step saw
        ];
        $by = ToolOutcomes::ofPass($sum, $rows, 2);
        $this->assertSame([2, 1, 1], [$by['serp:search']['rows'], $by['serp:search']['kept'], $by['serp:search']['cut']]);
        $this->assertSame(['rows' => 2, 'kept' => 1, 'cut' => 1], $by['serp:search']['hosts']['board.test']);
        $this->assertSame([1, 1, 0], [$by['serp:jobs']['rows'], $by['serp:jobs']['kept'], $by['serp:jobs']['cut']]);
    }

    public function test_outcomes_add_up_across_passes_and_survive_the_store_s_reload(): void
    {
        $dir = sys_get_temp_dir() . '/sj_tools_' . getmypid() . '_' . bin2hex(random_bytes(3));
        $file = "$dir/knowledge/rules.json";
        try {
            $rules = new RulesStore($file);
            $pass = ['serp:jobs' => ['calls' => 2, 'pages' => 0, 'rows' => 20, 'kept' => 16, 'cut' => 4, 'entities' => 20, 'credits' => 10, 'ai_usd' => 0.02, 'seconds' => 18, 'hosts' => ['careers.test' => ['rows' => 3, 'kept' => 3, 'cut' => 0]]]];
            $rules->noteToolOutcomes('job_posting', $pass);
            $rules->noteToolOutcomes('job_posting', $pass);
            // Another section the store changes keeps the tools: the store's reload keeps the section.
            $rules->noteSearchType('jobs', 'careers.test', 'remote php job', 'entity');
            $again = new RulesStore($file);
            $o = $again->toolOutcomes();
            $this->assertEquals(4, $o['serp:jobs']['job_posting']['calls']);
            $this->assertEquals(32, $o['serp:jobs']['job_posting']['kept']);
            $this->assertSame(2, $o['serp:jobs']['job_posting']['passes']);
            $this->assertSame(6, $o['serp:jobs']['job_posting']['hosts']['careers.test']['rows']);
            $st = ToolOutcomes::stats($o, 'serp:jobs', 'job_posting');
            $this->assertEqualsWithDelta(0.8, $st['precision'], 1e-9);
            $this->assertEqualsWithDelta(160.0, $st['kept_per_100_credits'], 1e-9);
            $this->assertEqualsWithDelta(5.0, $st['credits_per_call'], 1e-9);
            $none = ToolOutcomes::stats($o, 'serp:jobs', 'place');
            $this->assertNull($none['precision'], 'another kind of row says nothing of its rows');
            $this->assertEqualsWithDelta(5.0, $none['credits_per_call'], 1e-9, 'but its credits a call are the tool\'s');
            // The trace sits beside the store, one line a pass.
            ToolTrace::write($again, ['run' => 'r1', 'tools' => $pass]);
            ToolTrace::write($again, ['run' => 'r2', 'tools' => []]);
            $this->assertSame('r1', ToolTrace::ofRun($again, 'r1')['run']);
            $this->assertCount(2, ToolTrace::readFile("$dir/knowledge/" . ToolTrace::FILE));
            // Never exported: the shareable export is the recipes only.
            $this->assertSame(0, $again->export()['count']);
        } finally {
            foreach (["$dir/knowledge/rules.json", "$dir/knowledge/rules.json.lock", "$dir/knowledge/" . ToolTrace::FILE, "$dir/knowledge/" . ToolTrace::FILE . '.lock'] as $f) { @unlink($f); }
            @rmdir("$dir/knowledge");
            @rmdir($dir);
        }
    }

    public function test_under_its_minimum_rows_a_tool_has_no_precision_yet(): void
    {
        $o = ['answer:chatgpt' => ['organisation' => ['calls' => 1, 'rows' => 4, 'kept' => 4, 'credits' => 80, 'seconds' => 40]]];
        $st = ToolOutcomes::stats($o, 'answer:chatgpt', 'organisation', 10);
        $this->assertNull($st['precision']);
        $this->assertSame(5.0, $st['kept_per_100_credits']);
        $this->assertSame(6.0, $st['kept_per_minute']);
    }
}
