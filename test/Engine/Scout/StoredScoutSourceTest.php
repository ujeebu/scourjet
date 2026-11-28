<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

use App\Lib\Engine\Scout\{Scout, StoredScoutSource};
use App\Lib\Harvester\Domain\Dataset;
use App\Test\Production\TempDir;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * A head-to-head run's stored answers as first answers: a search's is its case's, found by its request, from the first arm with
 * rows for it (the arm, else its fallback); a model with web search's answer cites pages that exist, one from memory does not.
 */
final class StoredScoutSourceTest extends TestCase
{
    use CommittedSwitches;

    private string $dir;
    private string|false $spec;

    protected function setUp(): void
    {
        $this->clearSwitches();
        $this->spec = getenv(Scout::ENV);
        $this->dir = TempDir::make('sj_scout_');
        ScoutFixture::run($this->dir, [
            'chatgpt' => ['tea-shops' => ScoutFixture::teaShops(), 'other-case' => ScoutFixture::stored([], ScoutFixture::COLUMNS, 'Another request with columns')],
            'codex' => ['tea-shops' => ScoutFixture::stored([[['Shop' => 'Memory Tea', 'Website' => '', 'City' => 'Bonn', 'Price' => ''], 'https://memory.example/']], ScoutFixture::COLUMNS, ScoutFixture::REQUEST, 'codex'),
                'other-case' => ScoutFixture::stored([[['Shop' => 'Remembered Co', 'Website' => '', 'City' => '', 'Price' => ''], 'https://remembered.example/']], ScoutFixture::COLUMNS, 'Another request with columns', 'codex')],
        ]);
    }

    protected function tearDown(): void
    {
        putenv($this->spec === false ? Scout::ENV : Scout::ENV . '=' . $this->spec);
        $this->restoreSwitches();
        TempDir::remove($this->dir, 'sj_scout_');
    }

    private static function search(string $request): Dataset
    {
        return Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'custom', 'objective' => $request, 'request' => $request, 'providers' => [],
            'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'Shop']], 'sources' => [], 'budget' => []]);
    }

    public function test_a_search_gets_its_cases_answer_by_its_request_from_the_first_arm_with_rows(): void
    {
        $s = new StoredScoutSource($this->dir, ['chatgpt', 'codex']);
        $a = $s->answer(self::search('  tea shops in a country WITH website, city and the price of 100 g of green tea '));
        $this->assertNotNull($a, 'spacing and case aside');
        $this->assertTrue($a->searched, "chatgpt's: a model with web search");
        $this->assertCount(6, $a->rows);
        $this->assertStringContainsString('chatgpt', $a->from);

        $other = $s->forCase('other-case');
        $this->assertSame('codex', $other['arm'], 'chatgpt has no row for it: its fallback answers');
        $this->assertFalse($other['answer']->searched, 'from memory: its addresses may not exist');
        $this->assertNull($s->answer(self::search('A request no case has')));
        $this->assertNull((new StoredScoutSource($this->dir, ['chatgpt']))->forCase('other-case'), 'no fallback: none');
        $this->assertNull($s->forCase('../tea-shops'), 'a case is a name, never a path');
    }

    public function test_its_spec_names_the_run_and_its_arms_and_an_arm_it_has_no_answers_of_is_refused(): void
    {
        $s = StoredScoutSource::fromSpec($this->dir . ':chatgpt,codex');
        $this->assertSame(['chatgpt', 'codex'], $s->arms());
        $this->assertSame($this->dir . ':chatgpt,codex', $s->spec());
        $this->expectException(\InvalidArgumentException::class);
        StoredScoutSource::fromSpec($this->dir . ':deep_research');
    }

    public function test_the_install_has_a_source_only_with_the_switch_on_and_the_answers_named(): void
    {
        $log = ini_set('error_log', $this->dir . '/php.log');
        try {
            $this->sourceFromTheEnvironment();
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertStringContainsString('names no stored answers', (string) file_get_contents($this->dir . '/php.log'));
    }

    private function sourceFromTheEnvironment(): void
    {
        putenv(Scout::ENV . '=' . $this->dir . ':chatgpt');
        $this->assertNull(Scout::source(), 'off as committed: no first answer');
        putenv('SJ_PARKED_ON=' . Scout::SWITCH);
        $this->assertInstanceOf(StoredScoutSource::class, Scout::source());
        putenv(Scout::ENV);
        $this->assertNull(Scout::source(), 'on with no answers named: none (no live source yet)');
        putenv(Scout::ENV . '=' . $this->dir . '/nowhere:chatgpt');
        $this->assertNull(Scout::source(), 'answers that are not there: none, said in the error log');
    }
}
