<?php
namespace App\Test\Local\Container;

use App\Lib\Local\Container\Serve;
use PHPUnit\Framework\TestCase;

/**
 * The self-hosted image's files agree with each other and with the design's defaults: the base images pinned by digest;
 * FPM's two pools on the sockets nginx sends to, each with the environment file the container writes; the live stream on
 * its own pool, unbuffered; compose.yaml on 127.0.0.1, read-only, no capabilities, the tmpfs mounts the image's user
 * owns, the stop grace above the supervisor's; the repository's install.sh names no image and no source tarball (the release
 * stamps them; InstallerSourceTest runs both ways).
 */
class ImageConfigTest extends TestCase
{
    private static function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }

    public function test_the_base_images_are_pinned_by_digest_and_the_image_runs_as_its_fixed_user(): void
    {
        $d = self::read('Dockerfile');
        $this->assertMatchesRegularExpression('/^ARG PHP_IMAGE=php:8\.4\.\d+-fpm-[a-z]+@sha256:[0-9a-f]{64}$/m', $d);
        $this->assertMatchesRegularExpression('/^ARG COMPOSER_IMAGE=composer:2\.\d+\.\d+@sha256:[0-9a-f]{64}$/m', $d);
        $this->assertMatchesRegularExpression('/^USER 10001:10001$/m', $d);
        $this->assertStringContainsString('ENTRYPOINT ["/usr/bin/tini", "--", "/usr/local/bin/scourjet-entrypoint"]', $d);
        $this->assertStringContainsString('HEALTHCHECK', $d);
        $this->assertStringContainsString('SCOURJET_MAX_PASSES_PER_SERVER=1', $d);
        $this->assertStringContainsString('PASSWORD_ARGON2ID', $d, 'the build test');
        $this->assertStringNotContainsString('docker.sock', $d . self::read('deploy/selfhost/compose.yaml'));
        $this->assertStringContainsString("\nhosted/\n", self::read('.dockerignore'), 'the hosted overlay never goes in');
    }

    public function test_fpm_pools_nginx_and_the_container_agree(): void
    {
        $fpm = self::read('deploy/selfhost/image/php-fpm.conf');
        $nginx = self::read('deploy/selfhost/image/nginx.conf');
        foreach (['ui', 'stream'] as $pool) {
            $this->assertStringContainsString('[' . $pool . "]\nlisten = /run/scourjet/fpm-" . $pool . '.sock', $fpm);
            $this->assertStringContainsString('fastcgi_pass unix:/run/scourjet/fpm-' . $pool . '.sock;', $nginx);
        }
        $this->assertSame(2, substr_count($fpm, 'clear_env = yes'));
        $this->assertSame(2, substr_count($fpm, 'env[SCOURJET_ENV_FILE] = ' . Serve::ENV_FILE));
        $this->assertStringNotContainsString("\nuser", $fpm, 'no pool names a user: FPM runs as the image\'s');
        // The live stream: its own location and pool, unbuffered, uncompressed, a long read timeout.
        $stream = substr($nginx, (int) strpos($nginx, 'location = /sj-live-stream'));
        $stream = substr($stream, 0, (int) strpos($stream, '}'));
        foreach (['internal;', 'gzip off;', 'fastcgi_buffering off;', 'fastcgi_read_timeout 3600s;', 'fpm-stream.sock'] as $s) {
            $this->assertStringContainsString($s, $stream);
        }
        $this->assertStringContainsString('listen 8080', $nginx);
        $this->assertStringContainsString('pid /run/scourjet/nginx.pid;', $nginx);
        $this->assertStringContainsString('pid = /run/scourjet/php-fpm.pid', $fpm);
    }

    public function test_compose_binds_loopback_and_locks_the_container_down(): void
    {
        $c = self::read('deploy/selfhost/compose.yaml');
        $this->assertStringContainsString('"${SCOURJET_BIND:-127.0.0.1}:${SCOURJET_PORT:-8080}:8080"', $c);
        $this->assertStringContainsString('read_only: true', $c);
        $this->assertMatchesRegularExpression('/cap_drop:\s*\n\s*- ALL/', $c);
        $this->assertStringContainsString('no-new-privileges:true', $c);
        $this->assertStringContainsString('env_file: .env', $c);
        $this->assertStringContainsString('- data:/data', $c);
        foreach (['/run/scourjet', '/app/app/tmp'] as $mount) {
            $this->assertMatchesRegularExpression('#- ' . preg_quote($mount, '#') . ':size=\d+m,uid=10001,gid=10001,mode=0700#', $c);
        }
        $this->assertStringContainsString('${SCOURJET_MEMORY:-1536m}', $c);
        // The stop's longest path (5 s tick + 30 s workers + 2 x 8 s servers) fits in the grace Docker gives.
        preg_match('/stop_grace_period: (\d+)s/', $c, $m);
        $this->assertGreaterThanOrEqual(51, (int) ($m[1] ?? 0));
        $this->assertStringNotContainsString('profiles:', $c, 'the models and Go profiles come in 1.1');
    }

    public function test_the_repository_installer_names_no_image_and_is_posix_sh(): void
    {
        $i = self::read('deploy/selfhost/install.sh');
        $this->assertStringStartsWith("#!/bin/sh\n", $i);
        foreach (['SJ_IMAGE', 'SJ_SOURCE_URL', 'SJ_SOURCE_SHA256'] as $stamp) {
            $this->assertMatchesRegularExpression("/^$stamp=''$/m", $i, 'the release stamps it (release-assets.sh)');
        }
        $this->assertMatchesRegularExpression('/^main "\$@"\n$/', substr($i, -10), 'a cut download runs nothing');
        $this->assertStringNotContainsString('[[', $i);
        $this->assertStringNotContainsString('sudo ', $i);
        $this->assertStringContainsString('umask 077', $i);
        $this->assertStringContainsString('/app/deploy/selfhost/compose.yaml', $i, 'compose.yaml comes from the image');
        $this->assertStringContainsString('COPY deploy/selfhost/compose.yaml /app/deploy/selfhost/compose.yaml', self::read('Dockerfile'));
    }
}
