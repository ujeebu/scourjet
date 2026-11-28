<?php

declare(strict_types=1);

namespace App\Test\Engine\Store;

use App\Lib\Engine\Store\Db;
use App\Lib\Engine\Store\Schema;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * A test case with its own throwaway database, dropped when the class is done, pass or fail. Skipped, with the
 * reason, where no engine database answers (CI, a machine without Docker: bin/v2-db-dev.sh start makes one).
 */
abstract class DbTestCase extends TestCase
{
    protected static ?PDO $db = null;
    protected static string $dbName = '';

    public static function setUpBeforeClass(): void
    {
        $problem = Db::problem();
        if ($problem !== null) {
            self::markTestSkipped('no engine database: ' . $problem);
        }
        [self::$db, self::$dbName] = Db::throwaway();
        Schema::migrate(self::$db);
    }

    public static function tearDownAfterClass(): void
    {
        $name = self::$dbName;
        self::$db = null;
        self::$dbName = '';
        if ($name !== '') {
            Db::drop($name);
        }
    }
}
