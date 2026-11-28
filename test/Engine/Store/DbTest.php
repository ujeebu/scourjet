<?php

declare(strict_types=1);

namespace App\Test\Engine\Store;

use App\Lib\Engine\Store\Db;
use PHPUnit\Framework\TestCase;

final class DbTest extends TestCase
{
    /** @var list<string> */
    private array $temp = [];

    protected function tearDown(): void
    {
        foreach ($this->temp as $f) {
            @unlink($f);
        }
        $this->temp = [];
    }

    private static function needsDatabase(): void
    {
        $p = Db::problem();
        if ($p !== null) {
            self::markTestSkipped('no engine database: ' . $p);
        }
    }

    /** A settings file with these lines, mode $mode. */
    private function settingsFile(string $text, int $mode = 0600): string
    {
        $f = (string) tempnam(sys_get_temp_dir(), 'v2db-');
        file_put_contents($f, $text);
        chmod($f, $mode);
        return $this->temp[] = $f;
    }

    public function test_an_unreachable_database_is_named_in_one_line_without_its_password(): void
    {
        if (!extension_loaded('pdo_pgsql')) {
            self::assertSame('PHP has no PostgreSQL driver (pdo_pgsql): install php8.4-pgsql', Db::problem([]), 'without the driver, that is the problem');
            self::markTestSkipped('pdo_pgsql not installed: an unreachable server cannot be tried');
        }
        $p = Db::problem(['SCOURJET_V2_DB_HOST' => '127.0.0.1', 'SCOURJET_V2_DB_PORT' => '1', 'SCOURJET_V2_DB_PASSWORD' => 'Secret123secret']);
        self::assertNotNull($p);
        self::assertMatchesRegularExpression('/^the database is unreachable at 127\.0\.0\.1:1 as scourjet: /', $p);
        self::assertStringNotContainsString("\n", $p);
        self::assertStringNotContainsString('Secret123secret', $p);
    }

    public function test_a_reachable_database_has_no_problem(): void
    {
        self::needsDatabase();
        self::assertNull(Db::problem());
    }

    public function test_the_environment_wins_over_the_defaults_and_the_password_comes_only_from_it(): void
    {
        $s = Db::settings(['SCOURJET_V2_DB_HOST' => 'db.internal', 'SCOURJET_V2_DB_PORT' => '6543', 'SCOURJET_V2_DB_USER' => 'sj', 'SCOURJET_V2_DB_PASSWORD' => 'pw']);
        self::assertSame(['host' => 'db.internal', 'port' => 6543, 'user' => 'sj', 'password' => 'pw', 'file' => null], $s);
        $d = Db::settings([]);
        $cfg = Db::config();
        self::assertSame([(string) $cfg['host'], (int) $cfg['port'], (string) $cfg['user'], ''], [$d['host'], $d['port'], $d['user'], $d['password']]);
        self::assertArrayNotHasKey('password', $cfg, 'db.json never holds a password');
    }

    public function test_a_settings_file_gives_the_four_keys_only(): void
    {
        $f = $this->settingsFile("# dev\nSCOURJET_V2_DB_HOST=127.0.0.1\nexport SCOURJET_V2_DB_PORT=5433\nSCOURJET_V2_DB_USER='scourjet'\nSCOURJET_V2_DB_PASSWORD=\"abc\"\nSCOURJET_V2_DB=scourjet_other\nOTHER=1\n");
        self::assertSame(['SCOURJET_V2_DB_HOST' => '127.0.0.1', 'SCOURJET_V2_DB_PORT' => '5433', 'SCOURJET_V2_DB_USER' => 'scourjet', 'SCOURJET_V2_DB_PASSWORD' => 'abc'], Db::readSettings($f));
    }

    public function test_a_settings_file_others_may_read_is_refused(): void
    {
        $f = $this->settingsFile("SCOURJET_V2_DB_PASSWORD=abc\n", 0644);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('chmod 600');
        Db::readSettings($f);
    }

    public function test_a_malformed_settings_line_is_named_without_its_value(): void
    {
        $f = $this->settingsFile("SCOURJET_V2_DB_HOST=127.0.0.1\nnot a line with hunter2\n");
        try {
            Db::readSettings($f);
            self::fail('accepted a malformed line');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('line 2: not KEY=value', $e->getMessage());
            self::assertStringNotContainsString('hunter2', $e->getMessage());
        }
    }

    public function test_the_settings_file_is_found_under_the_storage(): void
    {
        $dir = sys_get_temp_dir() . '/v2db-storage-' . bin2hex(random_bytes(4));
        mkdir($dir . '/settings', 0700, true);
        file_put_contents($dir . '/' . Db::SETTINGS_FILE, "SCOURJET_V2_DB_PORT=5999\n");
        chmod($dir . '/' . Db::SETTINGS_FILE, 0600);
        $old = getenv('SCOURJET_STORAGE');
        $oldPort = getenv('SCOURJET_V2_DB_PORT');
        putenv('SCOURJET_STORAGE=' . $dir);
        putenv('SCOURJET_V2_DB_PORT');
        try {
            self::assertSame($dir . '/' . Db::SETTINGS_FILE, Db::settingsFile());
            self::assertSame(5999, Db::settings()['port']);
            putenv('SCOURJET_V2_DB_PORT=6001');
            self::assertSame(6001, Db::settings()['port'], 'the environment wins over the file');
        } finally {
            putenv($old === false ? 'SCOURJET_STORAGE' : 'SCOURJET_STORAGE=' . $old);
            putenv($oldPort === false ? 'SCOURJET_V2_DB_PORT' : 'SCOURJET_V2_DB_PORT=' . $oldPort);
            unlink($dir . '/' . Db::SETTINGS_FILE);
            rmdir($dir . '/settings');
            rmdir($dir);
        }
    }

    public function test_a_host_port_or_user_that_could_reach_into_the_dsn_is_refused(): void
    {
        foreach ([['SCOURJET_V2_DB_HOST' => '127.0.0.1;dbname=other'], ['SCOURJET_V2_DB_HOST' => 'h host=x'], ['SCOURJET_V2_DB_PORT' => '5432;x'], ['SCOURJET_V2_DB_PORT' => '70000'],
            ['SCOURJET_V2_DB_USER' => "sj' password='x"], ['SCOURJET_V2_DB_USER' => 'Robert;']] as $env) {
            try {
                Db::connect(Db::maintenance(), $env);
                self::fail('accepted ' . json_encode($env));
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_only_test_prefixed_databases_can_be_dropped(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Db::drop('scourjet_v2');
    }

    public function test_a_test_prefixed_name_with_odd_characters_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Db::drop('scourjet_t_x"; drop database scourjet_v2; --');
    }

    public function test_a_throwaway_database_exists_until_dropped(): void
    {
        self::needsDatabase();
        [$pdo, $name] = Db::throwaway();
        try {
            self::assertMatchesRegularExpression('/^scourjet_t_[0-9a-f]{8}$/', $name);
            self::assertSame($name, $pdo->query('select current_database()')->fetchColumn());
            self::assertTrue(Db::exists($name));
        } finally {
            Db::drop($name);   // with $pdo still open: the drop ends it
        }
        self::assertFalse(Db::exists($name));
    }

    public function test_production_picks_the_production_database_without_an_override(): void
    {
        self::assertSame('scourjet_v2', Db::databaseName(['SCOURJET_MODE' => 'prod']));
    }

    public function test_dev_and_staging_pick_the_dev_database(): void
    {
        self::assertSame('scourjet_dev', Db::databaseName(['SCOURJET_MODE' => 'dev']));
        self::assertSame('scourjet_dev', Db::databaseName(['SCOURJET_MODE' => 'stg']));
        self::assertSame('scourjet_dev', Db::databaseName([]));
    }

    public function test_the_override_wins_in_every_mode(): void
    {
        self::assertSame('scourjet_x', Db::databaseName(['SCOURJET_MODE' => 'prod', 'SCOURJET_V2_DB' => 'scourjet_x']));
    }

    public function test_a_bad_database_name_is_refused_before_the_dsn(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Db::databaseName(['SCOURJET_V2_DB' => 'x;host=evil']);
    }

    public function test_ensure_creates_a_missing_database_once_and_connects(): void
    {
        self::needsDatabase();
        $name = (string) Db::config()['test_prefix'] . 'e' . bin2hex(random_bytes(4));
        try {
            self::assertFalse(Db::exists($name));
            $pdo = Db::ensure($name);
            self::assertTrue(Db::exists($name));
            self::assertSame($name, $pdo->query('select current_database()')->fetchColumn());
            self::assertSame($name, Db::ensure($name)->query('select current_database()')->fetchColumn(), 'a second ensure finds it');
            $r = $pdo->query('select pg_encoding_to_char(encoding) as enc, datcollate from pg_database where datname = current_database()')->fetch();
            self::assertSame(['enc' => 'UTF8', 'datcollate' => 'C'], $r);
        } finally {
            Db::drop($name);
        }
        self::assertFalse(Db::exists($name));
    }

    public function test_ensure_refuses_a_name_outside_the_engine_prefix_or_with_odd_characters(): void
    {
        foreach (['other_db', 'postgres', 'template1', 'information_schema', 'scourjet_x"; drop database scourjet_v2; --', 'scourjet-x', 'scourjet_X', ''] as $bad) {
            try {
                Db::ensure($bad);
                self::fail("accepted $bad");
            } catch (\InvalidArgumentException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_both_clis_create_their_database_through_ensure_only(): void
    {
        // bin/model-watch.php is an evaluation tool the public tree leaves out (app/Config/public-exclude.txt).
        foreach (['bin/model-watch.php', 'bin/v2-migrate-knowledge.php'] as $cli) {
            if ($cli === 'bin/model-watch.php' && !is_file(dirname(__DIR__, 3) . '/' . $cli)) { continue; }
            $src = (string) file_get_contents(dirname(__DIR__, 3) . '/' . $cli);
            self::assertStringContainsString('Db::ensure(', $src, $cli);
            self::assertStringNotContainsStringIgnoringCase('CREATE DATABASE', $src, $cli);
        }
    }

    public function test_the_store_code_holds_no_mysql_only_sql(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/app/Lib/Engine/Store/*.php') ?: [] as $f) {
            $src = (string) file_get_contents($f);
            foreach (['/ON\s+DUPLICATE\s+KEY/i', '/INSERT\s+IGNORE/i', '/\bVALUES\(\s*[a-z_]+\s*\)/i', '/JSON_EXTRACT/i', '/AUTO_INCREMENT/i', '/\bUNSIGNED\b/i',
                '/\bENGINE\s*=/i', '/utf8mb4/i', '/unix_socket/i', '/\bmysql:/i', '/LIMIT\s+\d+\s*,/i', '/`/'] as $mysql) {
                self::assertDoesNotMatchRegularExpression($mysql, $src, basename($f) . ' holds ' . $mysql);
            }
        }
    }

    public function test_the_launch_doc_states_the_database_the_code_picks(): void
    {
        $file = dirname(__DIR__, 3) . '/docs/internal/launch/beta-launch-plan.md';
        if (!is_file($file)) {
            self::markTestSkipped('the launch plan is an internal document (docs/internal), not in this tree');
        }
        $doc = (string) file_get_contents($file);
        self::assertSame(1, preg_match('/^\| `SCOURJET_V2_DB` \|.*$/m', $doc, $m));
        $prod = Db::databaseName(['SCOURJET_MODE' => 'prod']);
        $dev = Db::databaseName(['SCOURJET_MODE' => 'dev']);
        self::assertStringContainsString("`$prod`", $m[0]);
        self::assertStringContainsString("`$dev`", $m[0]);
        self::assertStringNotContainsString('production sets it', $m[0]);
        self::assertStringContainsString('PostgreSQL', $m[0]);
        foreach (Db::ENV as $key) {
            self::assertMatchesRegularExpression('/^\| `' . $key . '` \|/m', $doc, $key . ' has its line in the launch doc');
        }
    }
}
