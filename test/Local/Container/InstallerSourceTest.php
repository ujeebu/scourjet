<?php
namespace App\Test\Local\Container;

use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Where the self-hosted installer gets its image (deploy/selfhost/install.sh, choose_image), shown by its dry run against a
 * stand-in `docker` that answers the checks and has no image: the repository's copy builds the tree it sits in; the
 * release's copy (stamped by release-assets.sh) downloads its source tarball, checks it and builds it, or pulls the image a
 * release stamps; --source builds a folder or a tarball; a copy with nothing to build or pull says so. And release-assets.sh
 * itself: the source tarball of the tag, or of an exported tree's source files (the same file twice), install.sh stamped
 * with its address and checksum, SHA256SUMS; a source without composer.lock, or whose lock names a path package, is refused
 * (the image build installs every package, Taphra included, from Packagist).
 */
class InstallerSourceTest extends TestCase
{
    private const VERSION = '1.0.0-beta.2';
    private string $dir;
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 3);
        $mem = 0;
        if (preg_match('/^MemTotal:\s+(\d+)/m', (string) @file_get_contents('/proc/meminfo'), $m) === 1) { $mem = intdiv((int) $m[1], 1024); }
        if (PHP_OS_FAMILY !== 'Linux' || $mem < 1900 || !is_executable('/bin/sh')) {
            $this->markTestSkipped('the installer runs on Linux with 2 GB of memory');
        }
        $this->dir = TestDir::make('sj_installer_');
        mkdir($this->dir . '/bin');
        // The stand-in: a local Docker Engine with Compose 2.29, no image, no volume, no project.
        file_put_contents($this->dir . '/bin/docker', <<<'SH'
            #!/bin/sh
            case "$1 ${2:-}" in
                "context inspect") echo "unix:///var/run/docker.sock" ;;
                "info --format") echo "linux x86_64 $SJ_FAKE_DOCKER_ROOT" ;;
                "version --format") echo "27.0.0" ;;
                "compose version") echo "2.29.0" ;;
                "ps -aq") ;;
                "volume inspect"|"image inspect") exit 1 ;;
                *) echo "stand-in docker: not expected in a dry run: $*" >&2; exit 9 ;;
            esac
            SH);
        chmod($this->dir . '/bin/docker', 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) { TestDir::remove($this->dir, 'sj_installer_'); }
    }

    /** @return array{0: int, 1: string} the exit code and stdout + stderr of `sh $script --dry-run --yes ...$args` */
    private function dryRun(string $script, array $args = []): array
    {
        $env = ['PATH' => $this->dir . '/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => $this->dir, 'SJ_FAKE_DOCKER_ROOT' => $this->dir . '/no-docker-root',
            'TMPDIR' => $this->dir];
        $cmd = ['/bin/sh', $script, '--dry-run', '--yes', '--dir', $this->dir . '/install', '--port', (string) $this->freePort(), ...$args];
        $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $this->dir, \App\Lib\Net\NoNetwork::childEnv($env));
        $out = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($p), $out];
    }

    private function freePort(): int
    {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($s, false);
        fclose($s);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** A copy of the repository's install.sh alone in a folder (as downloaded), with $stamp's lines replaced. */
    private function lone(array $stamp = []): string
    {
        $s = (string) file_get_contents($this->root . '/deploy/selfhost/install.sh');
        foreach ($stamp as $k => $v) {
            $s = (string) preg_replace("/^$k=''$/m", "$k='$v'", $s, 1, $n);
            $this->assertSame(1, $n, "install.sh has an empty $k line to stamp");
        }
        @mkdir($this->dir . '/download');
        file_put_contents($f = $this->dir . '/download/install.sh', $s);
        return $f;
    }

    public function test_the_repository_copy_builds_the_tree_it_sits_in(): void
    {
        [$code, $out] = $this->dryRun($this->root . '/deploy/selfhost/install.sh');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Image: would build scourjet:local from ' . realpath($this->root), $out);
        $this->assertStringContainsString('SCOURJET_IMAGE=scourjet:local', $out);
        $this->assertStringContainsString('Dry run: nothing was written or started', $out);
        $this->assertDirectoryDoesNotExist($this->dir . '/install');
    }

    public function test_the_release_copy_downloads_checks_and_builds_its_source_or_pulls_a_stamped_image(): void
    {
        $sha = str_repeat('ab', 32);
        $url = 'https://github.com/ujeebu/scourjet/releases/download/v' . self::VERSION . '/scourjet-' . self::VERSION . '.tar.gz';
        [$code, $out] = $this->dryRun($this->lone(['SJ_SOURCE_URL' => $url, 'SJ_SOURCE_SHA256' => $sha]));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Image: would download $url, check it is sha256 $sha, and build scourjet:" . self::VERSION . ' from it', $out);
        $this->assertStringContainsString('SCOURJET_IMAGE=scourjet:' . self::VERSION, $out);

        $image = 'ghcr.io/ujeebu/scourjet:' . self::VERSION . '@sha256:' . str_repeat('cd', 32);
        [$code, $out] = $this->dryRun($this->lone(['SJ_IMAGE' => $image, 'SJ_SOURCE_URL' => $url, 'SJ_SOURCE_SHA256' => $sha]));
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("Image: would pull $image", $out, 'a published image wins over building');
    }

    public function test_source_builds_a_folder_or_a_tarball_and_never_with_an_image(): void
    {
        file_put_contents($tar = $this->dir . '/scourjet-' . self::VERSION . '.tar.gz', 'not read in a dry run');
        [$code, $out] = $this->dryRun($this->lone(), ['--source', $tar]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Image: would build scourjet:' . self::VERSION . " from $tar", $out);

        [$code, $out] = $this->dryRun($this->lone(), ['--source', $this->root]);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Image: would build scourjet:local from ' . $this->root, $out);

        [$code, $out] = $this->dryRun($this->lone(), ['--source', $tar, '--image', 'scourjet:local']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('pass --image or --source, not both', $out);

        [$code, $out] = $this->dryRun($this->lone(), ['--source', $this->dir . '/missing.tar.gz']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('--source: no such folder or file', $out);
    }

    public function test_a_lone_unstamped_copy_says_what_it_needs(): void
    {
        [$code, $out] = $this->dryRun($this->lone());
        $this->assertSame(1, $code);
        $this->assertStringContainsString('names no source and no image', $out);
        $this->assertStringContainsString('--source FOLDER|TARBALL', $out);
    }

    public function test_release_assets_from_an_exported_tree_hold_its_source_files_only(): void
    {
        $tree = $this->dir . '/export';
        foreach (['Dockerfile', 'composer.json', 'composer.lock', 'deploy/selfhost/install.sh', 'deploy/selfhost/compose.yaml', 'deploy/selfhost/release-assets.sh'] as $f) {
            @mkdir(dirname("$tree/$f"), 0775, true);
            copy($this->root . '/' . $f, "$tree/$f");
        }
        // What a checked export or a run leaves beside the source: never in the tarball (app/tmp keeps its .gitkeep).
        foreach (['vendor/autoload.php', 'storage/scourjet/settings/default.json', '.env', 'app/tmp/Log/.gitkeep', 'app/tmp/Log/error.log'] as $f) {
            @mkdir(dirname("$tree/$f"), 0775, true);
            file_put_contents("$tree/$f", 'x');
        }
        $run = fn(string $out, string ...$args): array => [
            exec('SOURCE_DATE_EPOCH=1764000000 sh ' . escapeshellarg("$tree/deploy/selfhost/release-assets.sh") . ' ' . escapeshellarg($out) . ' '
                . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $lines, $code),
            $code, implode("\n", $lines),
        ];
        [, $code, $said] = $run($this->dir . '/a1');
        $this->assertSame(0, $code, $said);
        $tarball = $this->dir . '/a1/scourjet-' . self::VERSION . '.tar.gz';
        exec('tar -tzf ' . escapeshellarg($tarball), $names);
        $p = 'scourjet-' . self::VERSION . '/';
        $this->assertContains($p . 'Dockerfile', $names);
        $this->assertContains($p . 'app/tmp/Log/.gitkeep', $names);
        foreach ($names as $n) {
            $this->assertStringStartsWith($p, $n);
            $this->assertDoesNotMatchRegularExpression('#^' . preg_quote($p, '#') . '(vendor|storage|\.env$|app/tmp/Log/error\.log)#', $n);
        }
        $this->assertStringContainsString("\nSJ_SOURCE_SHA256='" . hash_file('sha256', $tarball) . "'\n", (string) file_get_contents($this->dir . '/a1/install.sh'));
        [, $code, $said] = $run($this->dir . '/a2');
        $this->assertSame(0, $code, $said);
        $this->assertSame(hash_file('sha256', $tarball), hash_file('sha256', $this->dir . '/a2/scourjet-' . self::VERSION . '.tar.gz'), 'the same tree gives the same tarball');

        [, $code, $said] = $run($this->dir . '/a3', '--ref=v' . self::VERSION);
        $this->assertSame(2, $code);
        $this->assertStringContainsString('--ref needs a git checkout', $said);
        [, $code, $said] = $run("$tree/assets");
        $this->assertSame(2, $code, 'the tarball would hold itself');

        // A lock that names a path package (a folder on the machine that made it, as a bundled framework was) cannot be
        // installed by the image build, which takes every package, Taphra included, from Packagist: refused, no tarball.
        file_put_contents("$tree/composer.lock", json_encode(['packages' => [
            ['name' => 'taphra/taphra', 'version' => '1.0.0', 'dist' => ['type' => 'path', 'url' => 'lib/taphra']],
        ]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        [, $code, $said] = $run($this->dir . '/a4');
        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('composer.lock names a path package', $said);
        $this->assertFileDoesNotExist($this->dir . '/a4/scourjet-' . self::VERSION . '.tar.gz');
        unlink("$tree/composer.lock");
        [, $code, $said] = $run($this->dir . '/a5');
        $this->assertSame(1, $code, $said);
        $this->assertStringContainsString('has no composer.lock', $said);
    }

    public function test_release_assets_make_the_source_tarball_and_stamp_the_installer(): void
    {
        if (trim((string) shell_exec('command -v git')) === '') { $this->markTestSkipped('release-assets.sh needs git'); }
        $repo = $this->dir . '/repo';
        foreach (['Dockerfile', 'composer.json', 'composer.lock', 'deploy/selfhost/install.sh', 'deploy/selfhost/compose.yaml', 'deploy/selfhost/release-assets.sh'] as $f) {
            @mkdir(dirname("$repo/$f"), 0775, true);
            copy($this->root . '/' . $f, "$repo/$f");
        }
        $git = 'git -C ' . escapeshellarg($repo) . ' -c user.name=t -c user.email=t@example.test -c commit.gpgsign=false -c tag.gpgsign=false ';
        exec("$git init -q && $git add -A && $git commit -qm release && $git tag v" . self::VERSION . ' 2>&1', $o, $c);
        $this->assertSame(0, $c, implode("\n", $o));

        $run = fn(string $out, string ...$args): array => [
            exec('sh ' . escapeshellarg("$repo/deploy/selfhost/release-assets.sh") . ' ' . escapeshellarg($out) . ' '
                . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $lines, $code),
            $code, implode("\n", $lines),
        ];
        [, $code, $said] = $run($this->dir . '/out1');
        $this->assertSame(0, $code, $said);
        $tarball = 'scourjet-' . self::VERSION . '.tar.gz';
        $out = $this->dir . '/out1';
        $this->assertSame(['SHA256SUMS', 'compose.yaml', 'install.sh', $tarball], array_values(array_diff(scandir($out) ?: [], ['.', '..'])));
        $sha = hash_file('sha256', "$out/$tarball");
        $install = (string) file_get_contents("$out/install.sh");
        $this->assertStringContainsString("\nSJ_SOURCE_URL='https://github.com/ujeebu/scourjet/releases/download/v" . self::VERSION . "/$tarball'\n", $install);
        $this->assertStringContainsString("\nSJ_SOURCE_SHA256='$sha'\n", $install);
        $this->assertStringContainsString("\nSJ_IMAGE=''\n", $install, 'no image is published for the beta');
        $sums = (string) file_get_contents("$out/SHA256SUMS");
        foreach (['install.sh', 'compose.yaml', $tarball] as $f) {
            $this->assertStringContainsString(hash_file('sha256', "$out/$f") . '  ' . $f . "\n", $sums);
        }
        exec('tar -tzf ' . escapeshellarg("$out/$tarball"), $names);
        $this->assertContains('scourjet-' . self::VERSION . '/Dockerfile', $names);
        $this->assertContains('scourjet-' . self::VERSION . '/deploy/selfhost/install.sh', $names);

        [, $code, $said] = $run($this->dir . '/out2');
        $this->assertSame(0, $code, $said);
        $this->assertSame($sha, hash_file('sha256', $this->dir . "/out2/$tarball"), 'the same tag gives the same tarball');

        // The stamped copy, downloaded alone: its dry run downloads that tarball and checks it against that checksum.
        @mkdir($this->dir . '/download');
        copy("$out/install.sh", $this->dir . '/download/install.sh');
        [$code, $dry] = $this->dryRun($this->dir . '/download/install.sh');
        $this->assertSame(0, $code, $dry);
        $this->assertStringContainsString("check it is sha256 $sha, and build scourjet:" . self::VERSION, $dry);

        [, $code, $said] = $run($this->dir . '/out3', '--image=ghcr.io/ujeebu/scourjet:1.0.0@sha256:' . str_repeat('ef', 32));
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not ' . self::VERSION, $said, 'an image of another version is refused');
    }
}
