<?php
namespace Test\Training;

use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * bin/control-log-replay.php over a saved page: the reveal script runs in headless Chrome on a
 * copy served under the page's own host (nothing reaches the network), and the controls it
 * considered are logged as a replay, with nothing personal in them. The saved pages are only
 * read.
 *
 * Skipped when no Chrome or Chromium binary is installed (or SJ_SKIP_BROWSER is set).
 */
#[Group('browser')]
final class ControlReplayTest extends TestCase
{
    public function test_a_saved_page_is_replayed_into_the_log(): void
    {
        \App\Test\Support\PrivateData::need('bin/control-log-replay.php');
        $chrome = '';
        foreach (['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'] as $bin) {
            $chrome = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($chrome !== '' && !str_starts_with($chrome, '/snap/')) {
                break;
            }
            $chrome = '';
        }
        if (getenv('SJ_SKIP_BROWSER') || $chrome === '') {
            $this->markTestSkipped('no Chrome or Chromium to run the reveal script in');
        }
        $root = dirname(__DIR__, 2);
        $tmp = sys_get_temp_dir() . '/sj-replay-test-' . bin2hex(random_bytes(4));
        mkdir($tmp . '/cache/ds1', 0777, true);
        try {
            $html = (string) file_get_contents($root . '/test/fixtures/training/replay_page.html');
            $entry = ['url' => 'https://www.annuaire.test/fiche/cabinet-exemple-12', 'mode' => 'html-text;js', 'fetched_at' => 1, 'credits' => 5, 'via' => 'html', 'body' => $html];
            file_put_contents($tmp . '/cache/ds1/a-1.json.gz', gzencode((string) json_encode($entry)));
            // A markdown copy and a saved reveal are not replayed.
            file_put_contents($tmp . '/cache/ds1/b-1.json.gz', gzencode((string) json_encode(['mode' => 'markdown', 'body' => '# x'] + $entry)));
            file_put_contents($tmp . '/cache/ds1/c-1.json.gz', gzencode((string) json_encode(['mode' => 'reveal:abc', 'url' => 'https://www.annuaire.test/other'] + $entry)));
            $before = md5_file($tmp . '/cache/ds1/a-1.json.gz');

            $replay = 'php ' . escapeshellarg($root . '/bin/control-log-replay.php') . ' --cache=' . escapeshellarg($tmp . '/cache')
                . ' --out=' . escapeshellarg($tmp . '/out') . ' --jobs=1 2>/dev/null';
            $out = (string) shell_exec($replay);
            $stats = json_decode($out, true);
            $this->assertIsArray($stats, $out);
            $this->assertSame([1, 1], [$stats['pages'], $stats['with_results']]);
            $this->assertSame($before, md5_file($tmp . '/cache/ds1/a-1.json.gz'), 'the saved page is only read');

            $files = glob($tmp . '/out/*.jsonl');
            $this->assertCount(1, $files);
            $recs = array_map(static fn(string $l): array => json_decode($l, true), file($files[0], FILE_IGNORE_NEW_LINES));
            $this->assertSame($stats['records'], count($recs));
            $by = [];
            foreach ($recs as $r) {
                $this->assertSame(['replay', true, 'annuaire.test', '/fiche/{slug}', 'fr'], [$r['driver'], $r['replay'], $r['host'], $r['layout'], $r['lang']]);
                $by[$r['control']['label']['text']] = $r;
            }
            $tel = $by['Afficher le téléphone'];
            $this->assertSame(['clicked', 'replay', true], [$tel['decision'], $tel['outcome']['class'], $tel['outcome']['changed']]);
            $this->assertSame(['contact', 'afficher le telephone', 'main', 'none', ['type', 'id']], [$tel['control']['kind'], $tel['control']['phrase'],
                $tel['control']['pos'], $tel['control']['href'], $tel['control']['data']]);
            $this->assertSame(['type' => 'call'], $tel['control']['data_values']);
            $this->assertSame(['skipped', 'in_form'], [$by['Voir plus']['decision'], $by['Voir plus']['reason']]);
            // Capitalised words outside the reveal vocabulary (a link named after a partner) are masked.
            $links = array_values(array_filter($recs, static fn(array $r): bool => $r['control']['tag'] === 'a'));
            $this->assertSame([['Xx', 'unmatched', 'offsite', 'nav'], ['Xx', 'unmatched', 'fragment', 'main']], array_map(static fn(array $r): array =>
                [$r['control']['label']['text'], $r['reason'], $r['control']['href'], $r['control']['pos']], $links));
            $this->assertSame(['unmatched', 'nav'], [$by['Se connecter']['reason'], $by['Se connecter']['control']['pos']]);

            $text = (string) file_get_contents($files[0]);
            $values = (string) preg_replace('/"(ts|run|v|n|i|captured)":("[^"]*"|\d+)/', '', $text);
            $this->assertDoesNotMatchRegularExpression('/[1-9]/', $values);
            // Checked on the values only: a record's own time and ids (ts, run, captured) are digits that can hold the
            // fixture phone's digits by chance (a unix time ending ...8812), which made this test fail now and then.
            foreach (['@', 'http', 'Jeanne', 'Dupontel', 'Lilas', 'partner.example', 'cabinet.example', '8812'] as $leak) {
                $this->assertStringNotContainsString($leak, $values, "$leak in the logged values: " . mb_substr($values, max(0, (int) mb_strpos($values, $leak) - 200), 400));
            }

            // Run again the same day with the same script: the page is already logged, skipped.
            $again = json_decode((string) shell_exec($replay), true);
            $this->assertIsArray($again);
            $this->assertSame([0, 1, 0], [$again['pages'], $again['already_logged'], $again['written']]);
            $this->assertSame($text, (string) file_get_contents($files[0]), 'no duplicate records');
            $this->assertSame([basename($files[0])], array_map('basename', glob($tmp . '/out/*.jsonl')));
            $index = glob($tmp . '/out/.replayed-*.json') ?: [];
            $this->assertCount(1, $index, 'what was replayed today is kept beside the log');
            $this->assertStringNotContainsString('annuaire', (string) file_get_contents($index[0]), 'as hashes, no address');
            // --force replays it anyway (--dry-run: counted, nothing written).
            $forced = json_decode((string) shell_exec($replay . ' --force --dry-run'), true);
            $this->assertSame([1, 0, 1, 0], [$forced['pages'], $forced['already_logged'], $forced['with_results'], $forced['written']]);
            $this->assertSame($text, (string) file_get_contents($files[0]));
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }

    public function test_the_usage_names_every_option(): void
    {
        \App\Test\Support\PrivateData::need('bin/control-log-replay.php');
        // Never the install's own storage: the paths point at an empty temp folder.
        $tmp = sys_get_temp_dir() . '/sj-replay-help-' . bin2hex(random_bytes(4));
        $tool = 'php ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/control-log-replay.php') . ' --cache=' . escapeshellarg($tmp . '/cache') . ' --out=' . escapeshellarg($tmp . '/out');
        try {
            exec($tool . ' --help 2>&1', $lines, $code);
            $help = implode("\n", $lines);
            $this->assertSame(0, $code, $help);
            foreach (['--cache', '--out', '--dry-run', '--force', '--limit', '--jobs', '--hosts', '--keep', 'already logged'] as $word) {
                $this->assertStringContainsString($word, $help, $word);
            }
            // An option it does not know stops it before it reads or writes anything.
            exec($tool . ' --frobnicate 2>&1', $lines2, $code2);
            $this->assertSame(2, $code2);
            $this->assertStringContainsString('--frobnicate', implode("\n", $lines2));
            $this->assertDirectoryDoesNotExist($tmp . '/out');
        } finally {
            exec('rm -rf ' . escapeshellarg($tmp));
        }
    }
}
