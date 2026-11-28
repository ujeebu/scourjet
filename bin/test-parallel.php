<?php
/**
 * The whole PHPUnit suite split over the machine's cores: the test files are dealt into N shards (largest first, each to
 * the lightest shard), each shard runs as its own phpunit process with the suite's own configuration, and the results
 * are added up from their JUnit logs. About 3 to 4 minutes on 8 cores, where one process takes about 20.
 *
 *   php bin/test-parallel.php [--jobs=N] [--out=DIR]     N defaults to the cores (nproc); DIR keeps each shard's log
 *
 * Exit 0 when every test passed, 1 when any failed or a shard wrote no results.
 */
$root = dirname(__DIR__);
$opt = getopt('', ['jobs:', 'out:']);
$jobs = max(1, (int) ($opt['jobs'] ?? (int) trim((string) shell_exec('nproc')) ?: 4));
$out = rtrim((string) ($opt['out'] ?? (sys_get_temp_dir() . '/sj_parallel_' . getmypid())), '/');
if (!is_dir($out) && !mkdir($out, 0775, true)) { fwrite(STDERR, "cannot make $out\n"); exit(1); }

$files = [];
// The core's tests, and the overlay's when this tree has one (its composer.json names the folder: App\Lib\Edition\OverlayLoader).
require_once "$root/vendor/autoload.php";
foreach (array_filter(["$root/test", \App\Lib\Edition\OverlayLoader::testsDir()]) as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        if ($f->isFile() && str_ends_with($f->getFilename(), 'Test.php')) { $files[$f->getPathname()] = $f->getSize(); }
    }
}
arsort($files);
$shards = array_fill(0, $jobs, ['size' => 0, 'files' => []]);
foreach ($files as $path => $size) {
    $i = array_keys(array_column($shards, 'size'), min(array_column($shards, 'size')))[0];
    $shards[$i]['size'] += $size;
    $shards[$i]['files'][] = $path;
}

$base = (string) file_get_contents("$root/phpunit.xml");
$procs = [];
$t = microtime(true);
foreach ($shards as $i => $s) {
    if ($s['files'] === []) { continue; }
    $list = implode("\n", array_map(static fn(string $p): string => '            <file>' . htmlspecialchars($p, ENT_XML1) . '</file>', $s['files']));
    $xml = preg_replace('#<testsuites>.*</testsuites>#s', "<testsuites>\n        <testsuite name=\"shard$i\">\n$list\n        </testsuite>\n    </testsuites>", $base);
    $xml = str_replace('bootstrap="test/bootstrap.php"', 'bootstrap="' . $root . '/test/bootstrap.php"', (string) $xml);
    file_put_contents("$out/shard$i.xml", $xml);
    $cmd = [PHP_BINARY, "$root/vendor/bin/phpunit", '--configuration', "$out/shard$i.xml", '--log-junit', "$out/shard$i.junit.xml"];
    $procs[$i] = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$out/shard$i.log", 'w'], 2 => ['file', "$out/shard$i.log", 'a']], $pipes, $root);
}
foreach ($procs as $p) { proc_close($p); }

$tests = 0;
$bad = [];
$skipped = 0;
$missing = [];
foreach (array_keys($procs) as $i) {
    $junit = "$out/shard$i.junit.xml";
    if (!is_file($junit)) { $missing[] = "shard$i (see $out/shard$i.log)"; continue; }
    $x = simplexml_load_file($junit);
    foreach ($x->xpath('//testcase') ?: [] as $tc) {
        $tests++;
        if (isset($tc->skipped)) { $skipped++; }
        if (isset($tc->failure) || isset($tc->error)) {
            $msg = trim((string) ($tc->failure ?? $tc->error));
            $bad[] = $tc['class'] . '::' . $tc['name'] . ': ' . mb_substr(str_replace("\n", ' ', $msg), 0, 300);
        }
    }
}
printf("%d tests in %d shards, %.0f s: %d failed, %d skipped\n", $tests, count($procs), microtime(true) - $t, count($bad), $skipped);
foreach ($bad as $b) { echo "  FAIL $b\n"; }
foreach ($missing as $m) { echo "  NO RESULTS $m\n"; }
echo "Logs: $out\n";
exit($bad === [] && $missing === [] ? 0 : 1);
