<?php
namespace Test\Read;

use App\Lib\Harvester\Attribution\PageLayout;
use App\Lib\Harvester\Read\{PageInProgress, PageMemo, Traceability};
use PHPUnit\Framework\TestCase;

/**
 * Reading multi-megabyte pages stays within a worker's memory: the per-page memos keep at most
 * their byte budget, a page's text is read to a cap with its scripts and styles taken out before
 * any heavy pattern runs, and a page that ran a worker out of memory before is read light.
 */
final class PageMemoryTest extends TestCase
{
    /** A worker's memory limit before this fix (PHP's default). */
    private const LIMIT = '128M';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj-pagemem-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        PageInProgress::reset();
        Traceability::forget();
        PageLayout::forget();
    }

    protected function tearDown(): void
    {
        PageInProgress::reset();
        Traceability::forget();
        PageLayout::forget();
        foreach (glob($this->dir . '/*') ?: [] as $f) { @unlink($f); }
        @rmdir($this->dir);
    }

    /**
     * A page the size of a video site's watch page: megabytes of inline script data and a long
     * visible text, the entity's values written at the very end of the visible text.
     */
    private static function bigPage(int $scriptBytes, int $textBytes, int $seed = 1): string
    {
        mt_srand($seed);
        $json = '{"items":[';
        while (strlen($json) < $scriptBytes) {
            $json .= '{"videoId":"' . bin2hex(random_bytes(6)) . '","title":{"runs":[{"text":"Episode ' . mt_rand(1, 999999) . ' of channel ' . bin2hex(random_bytes(3)) . '"}]},"viewCount":"' . mt_rand(1000, 99999999) . '"},';
        }
        $json .= '{}]}';
        $text = '';
        $i = 0;
        while (strlen($text) < $textBytes) {
            $text .= '<p class="c' . ($i % 7) . '" data-k="v' . $i . '">Comment ' . $i . ' about word' . mt_rand(1, 50000) . ' and topic' . mt_rand(1, 50000) . ' posted ' . mt_rand(1, 28) . ' days ago</p>';
            $i++;
        }
        return '<html><head><title>Watch</title><style>' . str_repeat('.a{color:red}', 20000) . '</style>'
            . '<script>var ytInitialData = ' . $json . ';</script></head><body><div id="content">' . $text
            . '<h1>Northwind Ledger Channel</h1><p>Call +1 415 555 0199 or write to hello@northwind.example, https://northwind.example</p></div></body></html>';
    }

    /** @return array{peak:int, trace_kept:int, layout_kept:int, untraced:array<string,mixed>} */
    private function readInChild(array $pages): array
    {
        $files = [];
        foreach ($pages as $name => [$url, $body]) {
            $files[] = $f = $this->dir . '/' . $name . '.page';
            file_put_contents($f, $url . "\n" . $body);
        }
        $cmd = escapeshellarg(PHP_BINARY) . ' -d memory_limit=' . self::LIMIT . ' -d display_errors=stderr -d error_reporting=' . (E_ALL & ~E_DEPRECATED)
            . ' ' . escapeshellarg(__DIR__ . '/memory/read_pages.php') . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/vendor/autoload.php');
        foreach ($files as $f) { $cmd .= ' ' . escapeshellarg($f); }
        exec($cmd . ' 2>&1', $out, $code);
        $this->assertSame(0, $code, 'the pages were read within ' . self::LIMIT . ":\n" . implode("\n", array_slice($out, -5)));
        $last = json_decode((string) end($out), true);
        $this->assertIsArray($last, implode("\n", $out));
        return $last;
    }

    /**
     * Eight six-megabyte pages, then the saved copies of the probe search over a video site whose
     * watch pages ran a 128M worker out of memory (read only; when this checkout has them: a clean
     * export has no storage, and the synthetic pages alone still prove the bound).
     */
    public function test_six_megabyte_pages_and_the_saved_pages_that_ran_a_worker_out_of_memory_are_read_within_128M(): void
    {
        $pages = [];
        for ($i = 1; $i <= 8; $i++) {
            $pages['big' . $i] = ['https://video.example/watch?v=' . $i, self::bigPage(4_500_000, 1_500_000, $i)];
        }
        $r = $this->readInChild($pages);
        $this->assertLessThanOrEqual(PageMemo::BUDGET_BYTES, $r['trace_kept'], 'the trace memo keeps its budget');
        $this->assertLessThanOrEqual(PageMemo::BUDGET_BYTES, $r['layout_kept'], 'the layout memo keeps its budget');
        $this->assertLessThan(100_000_000, $r['peak'], 'peak memory with room to spare under ' . self::LIMIT);
        foreach ($r['untraced'] as $page => $untraced) {
            $this->assertSame([], $untraced, "$page: the values written at the end of the visible text are still found");
        }

        $saved = [];
        foreach (glob(dirname(__DIR__, 2) . '/storage/scourjet/cache/af7c90a9e7fdc53b/*.json.gz') ?: [] as $f) {
            $d = json_decode((string) gzdecode((string) file_get_contents($f)), true);
            if (!is_array($d) || !is_string($d['body'] ?? null) || strlen($d['body']) < 500_000) { continue; }
            $saved[basename($f, '.json.gz')] = [(string) ($d['url'] ?? ''), $d['body']];
        }
        if ($saved !== []) {
            $r = $this->readInChild($saved);
            $this->assertLessThanOrEqual(PageMemo::BUDGET_BYTES, $r['trace_kept']);
            $this->assertLessThan(100_000_000, $r['peak']);
        }
    }

    public function test_the_trace_memo_is_bounded_by_bytes_not_by_pages(): void
    {
        for ($i = 1; $i <= 12; $i++) {
            Traceability::untraced(['phone' => '+1 415 555 0199'], ['phone' => 'phone'], null, self::bigPage(800_000, 600_000, $i));
            $this->assertLessThanOrEqual(PageMemo::BUDGET_BYTES, Traceability::keptBytes());
        }
        $this->assertGreaterThan(0, Traceability::keptBytes(), 'recent pages are still kept');
    }

    public function test_values_in_the_visible_text_are_found_after_megabytes_of_script(): void
    {
        $page = self::bigPage(5_000_000, 20_000);
        $values = ['name' => 'Northwind Ledger Channel', 'phone' => '+14155550199', 'email' => 'hello@northwind.example', 'site' => 'northwind.example'];
        $this->assertSame([], Traceability::untraced($values, ['phone' => 'phone', 'email' => 'email', 'site' => 'url'], 'name', $page));
    }

    public function test_a_value_held_in_a_page_script_still_counts(): void
    {
        $page = '<html><body><h1>Profile</h1>' . str_repeat('<p>Some words to read on this profile page.</p>', 20)
            . '<script type="application/json">{"phone":"+212 522 36 08 90","name":"Atelier Benali"}</script></body></html>';
        $this->assertSame([], Traceability::untraced(['phone' => '0522360890', 'name' => 'Atelier Benali'], ['phone' => 'phone'], 'name', $page));
    }

    public function test_a_page_that_ran_a_worker_out_of_memory_is_read_light_then_skipped(): void
    {
        $url = 'https://video.example/watch?v=1';
        $page = '<html><body>' . str_repeat('<p>Visible words on the page.</p>', 30) . '<script>{"phone":"+212 522 36 08 90"}</script></body></html>';
        PageInProgress::useCrashed([$url => 1]);
        PageInProgress::enter($url);
        $this->assertTrue(PageInProgress::light());
        $this->assertSame(['phone'], Traceability::untraced(['phone' => '0522360890'], ['phone' => 'phone'], null, $page), 'light: scripts are not read');
        PageInProgress::leave();
        $this->assertFalse(PageInProgress::light());
        $this->assertSame([], Traceability::untraced(['phone' => '0522360890'], ['phone' => 'phone'], null, $page), 'any other page: read whole');
        $this->assertFalse(PageInProgress::skip($url));
        PageInProgress::useCrashed([$url => 2]);
        $this->assertTrue(PageInProgress::skip($url . '#top'), 'twice: not read again');
        $this->assertFalse(PageInProgress::skip('https://video.example/watch?v=2'));
    }

    public function test_a_host_whose_pages_ran_a_worker_out_of_memory_twice_is_read_light_everywhere(): void
    {
        PageInProgress::useCrashed(['https://www.video.example/watch?v=1' => 1, 'https://video.example/watch?v=2' => 1]);
        PageInProgress::enter('https://video.example/watch?v=3');
        $this->assertTrue(PageInProgress::light());
        PageInProgress::enter('https://other.example/');
        $this->assertFalse(PageInProgress::light(), 'the innermost page decides');
        $this->assertSame('https://other.example/', PageInProgress::current());
    }
}
