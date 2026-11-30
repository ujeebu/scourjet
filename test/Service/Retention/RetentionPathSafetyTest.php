<?php
namespace App\Test\Service\Retention;

use App\Lib\Harvester\Llm\LlmLog;
use App\Lib\Harvester\Read\PageRetention;
use App\Lib\Harvester\Service\Retention\{RetentionSweep, SearchPurge};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Share\ShareStore;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * No delete reaches outside the storage or another search: every path is built from an id checked to be letters, digits,
 * - and _ only, nothing is globbed by a pattern another search's file could match, and a link is removed as a link, never
 * followed.
 */
final class RetentionPathSafetyTest extends TestCase
{
    private const CRAFTED = ['..', '.', '../x', '../../etc', 'a/b', '*', '?', '[a]', '', 'a b', "a\0b", 'cache/../datasets',
        'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'];

    private string $base;
    private string $dir;
    private string $outside;

    protected function setUp(): void
    {
        $this->base = TestDir::make('sj_safety_');
        $this->dir = $this->base . '/storage';
        $this->outside = $this->base . '/outside';
        mkdir($this->dir . '/datasets', 0777, true);
        mkdir($this->outside, 0777, true);
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->base, 'sj_safety_');
    }

    private function put(string $path, string $body = 'x', int $age = 0): string
    {
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        file_put_contents($path, $body);
        if ($age > 0) { touch($path, time() - $age); }
        return $path;
    }

    public function test_a_crafted_id_deletes_nothing_anywhere(): void
    {
        $sentinels = [$this->put($this->outside . '/x.json'), $this->put($this->outside . '/secret.txt'), $this->put($this->dir . '/models-anthropic.json'),
            $this->put($this->dir . '/datasets/keep0000keep0000.json', '{}'), $this->put($this->dir . '/rows/keep0000keep0000/r.json'),
            $this->put($this->dir . '/llm-log/keep0000keep0000/run.jsonl.gz'), $this->put($this->dir . '/cache/keep0000keep0000/p.json.gz'),
            $this->put($this->base . '/x.plan.log'), $this->put($this->dir . '/a.json')];
        $purge = new SearchPurge($this->dir);
        foreach (self::CRAFTED as $id) {
            $this->assertFalse(SearchPurge::safeId($id), var_export($id, true));
            $this->assertSame(['files' => 0, 'bytes' => 0, 'marks' => 0, 'notifications' => 0], $purge->purge($id), var_export($id, true));
            $this->assertSame([], $purge->paths($id));
            $this->assertSame(0, $purge->deleteLocks($id));
            (new LlmLog($this->dir . '/llm-log'))->clear($id);
            $this->assertSame(['files' => 0, 'bytes' => 0], ShareStore::in($this->dir)->deleteForDataset($id));
        }
        foreach ($sentinels as $f) { $this->assertFileExists($f, 'untouched: ' . $f); }

        $svc = RunServiceFactory::fileBacked($this->dir);
        foreach (['..', '../outside', 'a/b'] as $id) {
            try {
                $svc->deleteDataset($id);
                $this->fail('a crafted id is refused: ' . $id);
            } catch (\InvalidArgumentException) {
            }
        }
        foreach ($sentinels as $f) { $this->assertFileExists($f, 'untouched by Delete: ' . $f); }
    }

    public function test_a_link_is_removed_as_a_link_and_a_linked_folder_is_never_followed(): void
    {
        $id = 'aaaa1111aaaa1111';
        $target = $this->put($this->outside . '/pages/' . str_repeat('1', 40) . '-abcdefabcdef.json.gz', 'page', 90 * 86400);
        @mkdir($this->dir . '/cache', 0777, true);
        @mkdir($this->dir . '/rows/' . $id, 0777, true);
        symlink($this->outside . '/pages', $this->dir . '/cache/' . $id);                      // its cache folder is a link
        symlink($this->outside . '/secret.txt', $this->dir . '/rows/' . $id . '/r.json');      // a row file is a link
        $this->put($this->outside . '/secret.txt', 'secret');

        // The sweep skips a linked folder: the page it points at is outside the storage.
        (new RetentionSweep($this->dir, new PageRetention(7, 30, true), 90))->run();
        $this->assertFileExists($target);

        (new SearchPurge($this->dir))->purge($id);
        $this->assertFalse(is_link($this->dir . '/cache/' . $id), 'the link is gone');
        $this->assertFileExists($target, 'what it pointed at is not');
        $this->assertFileExists($this->outside . '/secret.txt');
        $this->assertDirectoryDoesNotExist($this->dir . '/rows/' . $id);
    }

    public function test_a_search_s_files_never_match_another_search_whose_id_starts_the_same(): void
    {
        $a = 'abcd';
        $b = 'abcd-x';   // another id that starts with the first one, and its files
        $theirs = [$this->put($this->dir . "/crawl/jobs/$b--host.example--f.json"), $this->put($this->dir . "/crawl/jobs/abcd---host.example--f.json"),
            $this->put($this->dir . "/locks/ai-steer-$b.lock"), $this->put($this->dir . "/rows/$b/r.json"), $this->put($this->dir . "/$b.plan.log"),
            $this->put($this->dir . "/llm-log/$b/r.jsonl.gz")];
        $mine = [$this->put($this->dir . "/crawl/jobs/$a--host.example--f.json"), $this->put($this->dir . "/locks/ai-steer-$a.lock"), $this->put($this->dir . "/rows/$a/r.json")];
        (new SearchPurge($this->dir))->purge($a);
        foreach ($mine as $f) { $this->assertFileDoesNotExist($f); }
        foreach ($theirs as $f) { $this->assertFileExists($f, 'not ' . $a . '\'s: ' . basename($f)); }
    }
}
