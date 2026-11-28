<?php

declare(strict_types=1);

namespace App\Test\Engine\Memory;

use App\Lib\Engine\Memory\FileSourceMemory;
use App\Lib\Engine\Memory\PgSourceMap;
use App\Lib\Engine\Memory\SourceMap;
use App\Lib\Engine\Store\Db;
use App\Lib\Engine\Store\Schema;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * Where v2's source memory is kept (SourceMap): the file memory unless source_map_db is on and a database is configured;
 * with no database configured (production today) the file memory, cleanly, with no connection tried; the file memory too
 * in a replay, and for the rest of the process once the database failed (said once). With a database, the map.
 */
final class SourceMapTest extends TestCase
{
    private string $dir;
    private string|false $parked;
    private string $log;
    private string|false $previousLog;

    private const TRACE = ['families' => [['family' => 'search:maps', 'steps' => 3, 'cost' => 15.0, 'rows' => 30, 'value' => 24.0, 'pages' => 3, 'settled' => 3, 'paid' => 3, 'left' => null]]];

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_srcmap_');
        $this->parked = getenv('SJ_PARKED_ON');
        $this->log = $this->dir . '/php-error.log';
        $this->previousLog = ini_set('error_log', $this->log);
    }

    protected function tearDown(): void
    {
        putenv($this->parked === false ? 'SJ_PARKED_ON' : 'SJ_PARKED_ON=' . $this->parked);
        ini_set('error_log', $this->previousLog === false ? '' : $this->previousLog);
        TestDir::remove($this->dir, 'sj_srcmap_');
    }

    private static function ds(): Dataset
    {
        return Dataset::fromArray(['id' => 'd1', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'x', 'schema' => [],
            'sources' => ['serp_location' => 'Lille', 'serp_lang' => 'fr'], 'providers' => [], 'budget' => [], 'dedupKey' => [], 'output' => [],
            'status' => DatasetStatus::Draft->value, 'stats' => []]);
    }

    private function file(): FileSourceMemory
    {
        return new FileSourceMemory($this->dir, false, static fn(Dataset $d): string => 'head:bakery');
    }

    public function test_with_no_database_configured_the_file_memory_is_used_and_no_connection_is_tried(): void
    {
        putenv('SJ_PARKED_ON=source_map_db');
        $tried = 0;
        // As inStorage connects: nothing when no database is configured (Db::configured, here an environment with none).
        $map = new SourceMap($this->file(), static function () use (&$tried): ?\PDO {
            $tried++;
            return Db::configured([]) ? throw new \LogicException('never') : null;
        }, false, static fn(): bool => false);
        $map->record(self::ds(), self::TRACE);
        $this->assertInstanceOf(FileSourceMemory::class, $map->store());
        $this->assertFileExists($this->dir . '/knowledge/' . FileSourceMemory::FILE, 'the pass\'s numbers are in the file memory');
        $this->assertSame(['rows' => 30.0, 'cost' => 15.0, 'value' => 24.0], $map->familyPriors(self::ds())['search:maps']);
        $this->assertNotSame([], $map->lines(self::ds()));
        $this->assertSame('knowledge/' . FileSourceMemory::FILE, $map->snapshot(self::ds())['file']);
        $this->assertGreaterThan(0, $tried);
        $this->assertFileDoesNotExist($this->log, 'nothing to say: no database is no failure');
    }

    public function test_the_installs_map_with_no_database_configured_is_the_file_memory_of_its_storage(): void
    {
        putenv('SJ_PARKED_ON=source_map_db');
        $map = SourceMap::inStorage($this->dir, false, []);   // an environment with no connection setting and no settings file
        $this->assertInstanceOf(FileSourceMemory::class, $map->store());
        $this->assertSame($this->dir . '/knowledge/' . FileSourceMemory::FILE, $map->store()->file(self::ds()));
        $this->assertFileDoesNotExist($this->log);
    }

    public function test_the_switch_off_never_reaches_for_a_database(): void
    {
        putenv('SJ_PARKED_ON');
        $map = new SourceMap($this->file(), static fn(): ?\PDO => throw new \LogicException('the switch is off'), false, static fn(): bool => false);
        $map->record(self::ds(), self::TRACE);
        $this->assertSame(['rows' => 30.0, 'cost' => 15.0, 'value' => 24.0], $map->familyPriors(self::ds())['search:maps']);
    }

    public function test_a_database_that_cannot_be_opened_falls_back_to_the_file_memory_said_once(): void
    {
        putenv('SJ_PARKED_ON=source_map_db');
        $tries = 0;
        $map = new SourceMap($this->file(), static function () use (&$tries): ?\PDO {
            $tries++;
            throw new \PDOException('SQLSTATE[08006] could not connect: password authentication failed for user "scourjet" secret-pw');
        }, false, static fn(): bool => false);
        $map->record(self::ds(), self::TRACE);
        $map->record(self::ds(), self::TRACE);
        $this->assertSame(['rows' => 60.0, 'cost' => 30.0, 'value' => 48.0], $map->familyPriors(self::ds())['search:maps'], 'every pass\'s numbers kept, in the file');
        $this->assertSame(1, $tries, 'not tried again in this process');
        $said = (string) file_get_contents($this->log);
        $this->assertSame(1, substr_count($said, 'SJ source map:'));
        $this->assertStringContainsString('the file memory is used for the rest of this process', $said);
        $this->assertStringNotContainsString('secret-pw', $said, 'never the connection\'s words');
    }

    public function test_a_replay_reads_the_file_memory_it_was_given(): void
    {
        putenv('SJ_PARKED_ON=source_map_db');
        $map = new SourceMap($this->file(), static fn(): ?\PDO => throw new \LogicException('a replay never connects'), false, static fn(): bool => true);
        $this->assertInstanceOf(FileSourceMemory::class, $map->store());
        $this->assertFileDoesNotExist($this->log);
    }

    public function test_with_a_database_the_map_is_used(): void
    {
        if (($problem = Db::problem()) !== null) { $this->markTestSkipped('no engine database: ' . $problem); }
        putenv('SJ_PARKED_ON=source_map_db');
        [$db, $name] = Db::throwaway();
        try {
            Schema::migrate($db);
            $map = new SourceMap($this->file(), static fn(): ?\PDO => $db, false, static fn(): bool => false);
            $this->assertInstanceOf(PgSourceMap::class, $map->store());
            $map->record(self::ds(), self::TRACE);
            $this->assertFileDoesNotExist($this->dir . '/knowledge/' . FileSourceMemory::FILE, 'kept in the map, not the file');
            $this->assertSame(1, (int) $db->query("select count(*) from source_map where family = 'search:maps'")->fetchColumn());
            $this->assertSame(['rows' => 30.0, 'cost' => 15.0, 'value' => 24.0], $map->familyPriors(self::ds())['search:maps']);
            // A database that stops answering: the file memory from then on, said once.
            $db->exec('DROP TABLE source_map');
            $this->assertSame([], $map->familyPriors(self::ds()), 'the file memory holds nothing yet');
            $map->record(self::ds(), self::TRACE);
            $this->assertFileExists($this->dir . '/knowledge/' . FileSourceMemory::FILE);
            $this->assertSame(1, substr_count((string) file_get_contents($this->log), 'the database did not answer'));
        } finally {
            $db = null;
            Db::drop($name);
        }
    }

    public function test_a_database_is_configured_by_its_variables_or_its_settings_file(): void
    {
        $this->assertFalse(Db::configured([]), 'production today: no variable, no settings file');
        $this->assertTrue(Db::configured(['SCOURJET_V2_DB_HOST' => '127.0.0.1']));
        $this->assertTrue(Db::configured(['SCOURJET_V2_DB_PASSWORD' => 'x']));
        $this->assertFalse(Db::configured(['SCOURJET_V2_DB_HOST' => '']), 'an empty variable is none');
    }
}
