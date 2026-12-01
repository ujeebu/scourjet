<?php
namespace App\Test\Local\Container;

use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * What the self-hosted installer (deploy/selfhost/install.sh) prints once ScourJet runs, from a whole install (not a dry
 * run) against a stand-in `docker` that answers every call the install makes, with an image given (--image, no build):
 *  - run over SSH, the tunnel line fails loudly when the port is taken on the person's computer (ExitOnForwardFailure)
 *    and says the port must be the same on both ends (the app answers only on localhost:<its port>);
 *  - the guide is named by its address, never as docs/self-hosted/install.md (an install made with the one-line command
 *    has no docs folder);
 *  - the uninstall lines name the image kept from before an upgrade (SCOURJET_IMAGE_PREVIOUS) with the one that runs,
 *    and say the build's cache stays.
 */
class InstallerOutputTest extends TestCase
{
    private const VERSION = '1.0.0-beta.1';
    private const DOCS = 'https://github.com/ujeebu/scourjet/blob/v' . self::VERSION . '/docs/self-hosted/install.md';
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
        $this->dir = TestDir::make('sj_installer_out_');
        mkdir($this->dir . '/bin');
        // The stand-in: a local Docker Engine with Compose 2.29 and the image scourjet:test, no volume, no project. Compose
        // starts at once; setup:token prints a link, or exits 3 (set up already) when SJ_FAKE_SET_UP is 1.
        file_put_contents($this->dir . '/bin/docker', <<<'SH'
            #!/bin/sh
            all="$*"
            case "$1 ${2:-}" in
                "context inspect") echo "unix:///var/run/docker.sock" ;;
                "info --format") echo "linux x86_64 $SJ_FAKE_DOCKER_ROOT" ;;
                "version --format") echo "27.0.0" ;;
                "compose version") echo "2.29.0" ;;
                "ps -aq") ;;
                "volume inspect") exit 1 ;;
                "image inspect")
                    case "$all" in
                        *".Os"*) echo "linux/amd64" ;;
                        *".Id"*) echo "sha256:$(printf 'ab%.0s' $(seq 32))" ;;
                        *"image.version"*) echo "1.0.0-beta.1" ;;
                        *) ;;
                    esac ;;
                "run --rm")
                    case "$all" in
                        *"env:init"*) printf 'SCOURJET_MODE=production\nSCOURJET_HASH_SALT=salt\nSCOURJET_APP_KEY=key\n' ;;
                        *"--entrypoint cat"*) printf 'services:\n  app:\n    image: ${SCOURJET_IMAGE}\n' ;;
                        *) ;;
                    esac ;;
                "compose up"|"compose ps") ;;
                "compose exec")
                    case "$all" in
                        *"setup:token"*)
                            if [ "${SJ_FAKE_SET_UP:-0}" = 1 ]; then exit 3; fi
                            printf '{"v":1,"url":"http://localhost:%s/setup#t=sjs_test","token":"sjs_test","expires_at":1}\n' "$SJ_FAKE_PORT" ;;
                        *) ;;
                    esac ;;
                *) echo "stand-in docker: not expected: $*" >&2; exit 9 ;;
            esac
            SH);
        chmod($this->dir . '/bin/docker', 0755);
    }

    protected function tearDown(): void
    {
        if (isset($this->dir)) { TestDir::remove($this->dir, 'sj_installer_out_'); }
    }

    /** @return array{0: int, 1: string} the exit code and stdout + stderr of `sh install.sh --yes --image scourjet:test ...` */
    private function install(int $port, array $env = []): array
    {
        $env = ['PATH' => $this->dir . '/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => $this->dir, 'SJ_FAKE_DOCKER_ROOT' => $this->dir . '/no-docker-root',
            'SJ_FAKE_PORT' => (string) $port, 'TMPDIR' => $this->dir, ...$env];
        $cmd = ['/bin/sh', $this->root . '/deploy/selfhost/install.sh', '--yes', '--image', 'scourjet:test', '--dir', $this->dir . '/install',
            '--port', (string) $port];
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

    public function test_over_ssh_the_tunnel_line_fails_loudly_and_says_the_port_is_the_same_on_both_ends(): void
    {
        $port = $this->freePort();
        [$code, $out] = $this->install($port, ['SSH_CONNECTION' => '203.0.113.5 50000 198.51.100.7 22']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("http://localhost:$port/setup#t=sjs_test", $out);
        $this->assertMatchesRegularExpression("#\n    ssh -N -o ExitOnForwardFailure=yes -L $port:127\.0\.0\.1:$port \S+@198\.51\.100\.7\n#", $out);
        $this->assertStringContainsString("Use port $port on both ends: ScourJet answers only on localhost:$port.", $out);
        $this->assertStringContainsString('SCOURJET_PORT in ' . $this->dir . '/install/.env', $out);
    }

    public function test_without_ssh_there_is_no_tunnel_line(): void
    {
        [$code, $out] = $this->install($this->freePort());
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString('ssh -N', $out);
    }

    public function test_the_guide_is_named_by_its_address_and_never_as_a_local_path(): void
    {
        [$code, $out] = $this->install($this->freePort());
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Backup, restore and settings: ' . self::DOCS . "\n", $out);
        $this->assertDoesNotMatchRegularExpression('#(?<!/)docs/self-hosted/install\.md#', $out, 'no bare local path');
        $this->assertStringContainsString('(' . self::DOCS . '#settings)', (string) file_get_contents($this->dir . '/install/.env'));

        $script = (string) file_get_contents($this->root . '/deploy/selfhost/install.sh');
        $this->assertStringContainsString("\nSJ_DOCS=\"https://github.com/ujeebu/scourjet/blob/v\$SJ_VERSION/docs/self-hosted/install.md\"\n", $script);
        // Every message that sends the person to the guide uses the address (the header comment may name the file).
        foreach (preg_split('/\n/', $script) as $line) {
            if (str_starts_with(ltrim($line), '#')) { continue; }
            $this->assertStringNotContainsString('docs/self-hosted/install.md', str_replace('/blob/v$SJ_VERSION/docs/self-hosted/install.md', '', $line), $line);
        }
    }

    public function test_the_uninstall_lines_name_the_image_kept_from_before_an_upgrade_and_the_build_cache(): void
    {
        $port = $this->freePort();
        [$code, $out] = $this->install($port);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString("docker compose down && docker image rm scourjet:test\n", $out, 'no previous image yet');
        $this->assertStringContainsString('docker builder prune frees it', $out);

        // As an upgrade leaves it: the image before it kept to go back to. The same release again only makes sure it runs.
        file_put_contents($this->dir . '/install/.env', "SCOURJET_IMAGE_PREVIOUS=scourjet:old\n", FILE_APPEND);
        [$code, $out] = $this->install($port, ['SJ_FAKE_SET_UP' => '1']);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('is installed already: making sure it runs', $out);
        $this->assertStringContainsString("ScourJet is running: sign in at http://localhost:$port/login", $out);
        $this->assertStringContainsString("docker compose down && docker image rm scourjet:test scourjet:old\n", $out);
    }
}
