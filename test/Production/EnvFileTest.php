<?php

namespace App\Test\Production;

use App\Lib\Production\{EnvFile, Secrets, StartupCheck};
use PHPUnit\Framework\TestCase;

/**
 * Secrets come from the environment or from one file outside the repository (SCOURJET_ENV_FILE);
 * the repository holds names only, and every variable is documented in the launch plan.
 */
class EnvFileTest extends TestCase
{
    private string $dir;
    /** @var list<string> */
    private array $set = [];

    protected function setUp(): void { $this->dir = TempDir::make('sj_envfile_'); }

    protected function tearDown(): void
    {
        foreach ([...$this->set, EnvFile::VAR] as $k) { putenv($k); unset($_ENV[$k]); }
        EnvFile::loadFromEnvironment();   // clears the recorded problem
        TempDir::remove($this->dir, 'sj_envfile_');
    }

    private function file(string $text, int $mode = 0600): string
    {
        $f = $this->dir . '/scourjet-' . bin2hex(random_bytes(3)) . '.env';
        file_put_contents($f, $text);
        chmod($f, $mode);
        return $f;
    }

    public function test_it_sets_what_the_environment_does_not_and_never_replaces_a_real_variable(): void
    {
        $this->set = ['SJ_T_SALT', 'SJ_T_QUOTED', 'SJ_T_EXPORTED', 'SJ_T_REAL'];
        putenv('SJ_T_REAL=from-the-environment');
        $f = $this->file("# a comment\n\nSJ_T_SALT=abc123\nSJ_T_QUOTED=\"two words\"\nexport SJ_T_EXPORTED='x=y'\nSJ_T_REAL=from-the-file\n");
        $this->assertSame(3, EnvFile::load($f));
        $this->assertSame('abc123', getenv('SJ_T_SALT'));
        $this->assertSame('two words', getenv('SJ_T_QUOTED'));
        $this->assertSame('x=y', getenv('SJ_T_EXPORTED'));
        $this->assertSame('from-the-environment', getenv('SJ_T_REAL'));
    }

    public function test_a_file_inside_the_repository_or_open_to_others_is_refused_without_its_values(): void
    {
        try {
            EnvFile::load(dirname(__DIR__, 2) . '/.env.example');
            $this->fail('a file in the repository');
        } catch (\RuntimeException $e) {
            $this->assertSame('SCOURJET_ENV_FILE names a file inside the repository: keep it outside, where git never sees it.', $e->getMessage());
        }
        foreach ([0644, 0604, 0660] as $mode) {
            try {
                EnvFile::load($this->file("SJ_T_X=secret-value\n", $mode));
                $this->fail(decoct($mode));
            } catch (\RuntimeException $e) {
                $this->assertSame('SCOURJET_ENV_FILE names a file others may read or change: chmod 600 (or 640).', $e->getMessage());
            }
        }
        $this->assertSame(0, EnvFile::load($this->file("# nothing\n", 0640)), '640 is allowed (the php-fpm group may read it)');
        try {
            EnvFile::load($this->file("SJ_T_A=1\nthis line holds secret-value\n"));
            $this->fail('a bad line');
        } catch (\RuntimeException $e) {
            $this->assertSame('SCOURJET_ENV_FILE file, line 2: not KEY=value.', $e->getMessage());
            $this->assertStringNotContainsString('secret-value', $e->getMessage());
        }
    }

    public function test_a_refused_file_stops_the_startup_check_in_every_mode(): void
    {
        putenv(EnvFile::VAR . '=' . $this->file("SCOURJET_MODE=production\n", 0644));
        $this->assertSame(0, EnvFile::loadFromEnvironment());
        $this->assertSame(['SCOURJET_ENV_FILE names a file others may read or change: chmod 600 (or 640).'], StartupCheck::problems());
        putenv(EnvFile::VAR);
        EnvFile::loadFromEnvironment();
        $this->assertSame([], StartupCheck::problems(), 'dev with no env file: nothing to refuse');
    }

    public function test_the_salt_keys_the_hashes_of_addresses_and_emails(): void
    {
        $this->set = [Secrets::SALT_ENV];
        $this->assertSame(hash('sha256', 'signup:addr:203.0.113.9'), Secrets::keyedHash('signup:addr:203.0.113.9'), 'no salt (dev, self-hosted): as before');
        putenv(Secrets::SALT_ENV . '=' . str_repeat('k', 40));
        $this->assertSame(hash_hmac('sha256', 'signup:addr:203.0.113.9', str_repeat('k', 40)), Secrets::keyedHash('signup:addr:203.0.113.9'));
    }

    public function test_the_repository_holds_names_only_and_every_variable_is_documented(): void
    {
        $root = dirname(__DIR__, 2);
        $names = [];
        foreach (file($root . '/.env.example', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) { continue; }
            $this->assertMatchesRegularExpression('/^[A-Z][A-Z0-9_]*=$/', $line, '.env.example: a name with no value');
            $names[] = substr($line, 0, -1);
        }
        // Every SCOURJET_ variable the app or a script reads is listed (SCOURJET_TESTS and SCOURJET_TEST_DISK are the test suite's own).
        $read = [];
        foreach ([...glob($root . '/bin/*.php'), ...$this->phpFiles($root . '/app')] as $f) {
            preg_match_all("/['\"](SCOURJET_[A-Z0-9_]+)['\"]/", (string) file_get_contents($f), $m);
            $read = [...$read, ...$m[1]];
        }
        $missing = array_values(array_diff(array_unique($read), $names, ['SCOURJET_TESTS', 'SCOURJET_TEST_DISK']));
        $this->assertSame([], $missing, 'read by the code but not in .env.example');
        // The internal launch plan documents each one (docs/internal: not in the public tree, which checks the rest).
        $planFile = $root . '/docs/internal/launch/beta-launch-plan.md';
        if (is_file($planFile)) {
            $plan = (string) file_get_contents($planFile);
            $section = substr($plan, (int) strpos($plan, '### Environment variables'));
            foreach ($names as $n) { $this->assertStringContainsString('`' . $n . '`', $section, $n . ' is documented'); }
        }
        // And no committed config carries a salt or a known placeholder.
        $this->assertStringNotContainsString('change-me', (string) file_get_contents($root . '/app/Config/app.yml'));
        $this->assertStringNotContainsString('set-a-strong', (string) file_get_contents($root . '/app/Config/app.yml'));
    }

    /** @return list<string> */
    private function phpFiles(string $dir): array
    {
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->isFile() && str_ends_with($f->getFilename(), '.php') && !str_contains($f->getPathname(), '/app/tmp/')) { $out[] = $f->getPathname(); }
        }
        return $out;
    }
}
