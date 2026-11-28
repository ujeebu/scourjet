<?php
namespace Test\Steering;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Steering\PassSelfCheck;
use PHPUnit\Framework\TestCase;

/**
 * The planner's self-check after pass 1: what the pass summary shows (fill per column, yield per
 * host, share outside the location, dry queries), and at most three bounded adjustments.
 * Fixtures are made up.
 */
final class PassSelfCheckTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone'],
        ['name' => 'website', 'type' => 'url'],
    ];

    /** @return list<DatasetRow> $n rows from $host, phone filled, website filled on the first $sites */
    private static function rows(string $host, int $n, int $sites = 0): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $fields = ['name' => "$host $i", 'phone' => '0522 00 00 0' . $i] + ($i < $sites ? ['website' => "https://site$i.example"] : []);
            $out[] = new DatasetRow("$host-$i", 'ds', 1, $fields, ['host' => $host, 'url' => "https://$host/list", 'query' => 'workshops'], [], 50, 'pending', null, "k$i");
        }
        return $out;
    }

    private static function cursor(string $kind, string $value, string $host, int $pages, int $new, string $state = 'open', ?string $parent = null): array
    {
        return ['id' => md5($kind . $value), 'kind' => $kind, 'value' => $value, 'host' => $host, 'params' => [], 'origin' => 'plan', 'parent' => $parent,
            'state' => $state, 'pages_read' => $pages, 'new_entities' => $new, 'merged' => 0, 'credits' => $pages * 10];
    }

    /** A pass that left website weak, one dry open host, one host mostly outside the location and a dry query. */
    private static function troubled(): array
    {
        $rows = array_merge(self::rows('good.example', 6, 1), self::rows('abroad.example', 4));
        $frontier = ['search_id' => 's', 'epoch' => 'e', 'cursors' => [
            self::cursor('serp_query', 'workshops city', '', 1, 0),
            self::cursor('serp_query', 'workshops region', '', 1, 0),
            self::cursor('listing', 'https://good.example/list', 'good.example', 3, 6, 'open', md5('serp_query' . 'workshops city')),
            self::cursor('listing', 'https://abroad.example/list', 'abroad.example', 2, 4),
            self::cursor('listing', 'https://dry.example/list', 'dry.example', 4, 0),
        ], 'hosts' => ['good.example' => ['rows' => 6, 'detail' => 6, 'missing' => ['website' => 5], 'detail_fields' => [], 'dropped' => [], 'held' => []]]];
        $relevance = ['location' => 'Morocco', 'out' => 3, 'hosts' => ['abroad.example' => ['rows' => 4, 'out' => 3], 'good.example' => ['rows' => 6, 'out' => 0]]];
        return PassSelfCheck::summarize(self::SCHEMA, $rows, $frontier, $relevance, ['workshops city', 'workshops region']);
    }

    public function test_the_summary_reads_fill_yield_off_target_share_and_dry_queries(): void
    {
        $s = self::troubled();
        $this->assertSame(10, $s['rows']);
        $this->assertSame(['name' => 100, 'phone' => 100, 'website' => 10], $s['fill']);
        $this->assertSame(['website'], $s['weak_fields']);
        $this->assertSame(['workshops region'], $s['dry_queries'], 'a query whose listings added rows is not dry');
        $this->assertSame(0.3, $s['off_target_share']);
        $hosts = array_column($s['hosts'], null, 'host');
        $this->assertSame(4, $hosts['dry.example']['pages']);
        $this->assertSame(3, $hosts['abroad.example']['out']);
    }

    public function test_without_an_llm_the_strongest_findings_are_proposed_at_most_three(): void
    {
        $p = (new PassSelfCheck())->propose('Find workshops', self::troubled());
        $this->assertFalse($p['used_llm']);
        $this->assertLessThanOrEqual(PassSelfCheck::MAX_ADJUSTMENTS, count($p['adjustments']));
        $kinds = array_map(static fn(array $a): string => $a['kind'] . ':' . ($a['host'] ?? ''), $p['adjustments']);
        $this->assertSame(['lower_host:abroad.example', 'detail_fields:good.example', 'lower_host:dry.example'], $kinds);
        $this->assertSame(['website'], $p['adjustments'][1]['fields']);
    }

    public function test_the_llms_proposal_is_bounded_to_the_findings_and_the_caps(): void
    {
        $llm = (new FakeLlm())->pushExtract(['adjustments' => [
            ['kind' => 'add_queries', 'queries' => ['workshops website', 'workshops city', 'workshop directory', 'a', 'b', 'c', 'd', 'e'], 'why' => 'website is weak'],
            ['kind' => 'lower_host', 'host' => 'unknown.example', 'why' => 'made up'],
            ['kind' => 'detail_fields', 'host' => 'good.example', 'fields' => ['website', 'price'], 'why' => 'links its own pages'],
            ['kind' => 'raise_budget', 'why' => 'more credits'],
            ['kind' => 'lower_host', 'host' => 'dry.example', 'why' => 'dry'],
            ['kind' => 'lower_host', 'host' => 'abroad.example', 'why' => 'abroad'],
        ]]);
        $p = (new PassSelfCheck($llm, 'm'))->propose('Find workshops', self::troubled());

        $this->assertTrue($p['used_llm']);
        $this->assertCount(3, $p['adjustments']);
        $this->assertSame('add_queries', $p['adjustments'][0]['kind']);
        $this->assertSame(['workshops website', 'workshop directory', 'a', 'b', 'c'], $p['adjustments'][0]['queries'], 'no query the plan has, at most five');
        $this->assertSame(['detail_fields', 'good.example', ['website']], [$p['adjustments'][1]['kind'], $p['adjustments'][1]['host'], $p['adjustments'][1]['fields']]);
        $this->assertSame(['lower_host', 'dry.example'], [$p['adjustments'][2]['kind'], $p['adjustments'][2]['host']], 'an unknown host and an unknown kind are dropped');
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('workshops region', $prompt);
        $this->assertStringContainsString('abroad.example', $prompt);
    }

    public function test_nothing_to_fix_proposes_nothing_and_asks_no_llm(): void
    {
        $rows = self::rows('good.example', 4, 4);
        $frontier = ['cursors' => [self::cursor('listing', 'https://good.example/list', 'good.example', 2, 4)]];
        $llm = new FakeLlm();
        $p = (new PassSelfCheck($llm, 'm'))->propose('Find workshops', PassSelfCheck::summarize(self::SCHEMA, $rows, $frontier, [], ['workshops']));
        $this->assertSame([], $p['adjustments']);
        $this->assertSame([], $llm->calls);
    }

    public function test_a_failing_llm_falls_back_to_the_findings(): void
    {
        $llm = new class implements \App\Lib\Harvester\Llm\Llm {
            public function complete(array $messages, array $opts = []): string { throw new \RuntimeException('down'); }
            public function extract(array $schema, array $messages, array $opts = []): array { throw new \RuntimeException('down'); }
        };
        $p = (new PassSelfCheck($llm, 'm'))->propose('Find workshops', self::troubled());
        $this->assertFalse($p['used_llm']);
        $this->assertCount(3, $p['adjustments']);
    }

    public function test_the_note_says_what_changed_in_plain_words(): void
    {
        $note = PassSelfCheck::note(1, [
            ['kind' => 'lower_host', 'host' => 'dry.example', 'why' => 'read 4 pages, added nothing'],
            ['kind' => 'add_queries', 'queries' => ['a', 'b'], 'why' => 'website is weak'],
            ['kind' => 'detail_fields', 'host' => 'good.example', 'fields' => ['website'], 'why' => 'x'],
        ]);
        $this->assertSame('Adjusted after pass 1: dry.example is read last (read 4 pages, added nothing); added 2 searches (a, b); website is read from good.example\'s own pages.', $note);
    }
}
