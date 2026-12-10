<?php
namespace App\Test\Support;

use App\Lib\Harvester\Store\Schema;
use PHPUnit\Framework\TestCase;
use Taphra\DataStore;
use Taphra\PackageWiring;
use Taphra\SqlDatabaseConnection;

abstract class StoreTestCase extends TestCase
{
    protected ?string $dbFile = null;

    /** @var ?callable the connection config the framework wired (databases.yml), given back after the test */
    private $wired = null;

    protected function setUp(): void
    {
        if (!extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite not installed (run: sudo apt-get install -y php8.4-sqlite3)');
        }

        // Shared temp FILE (not :memory:) so every DataStore instance — each of which
        // opens its own connection — sees the same database.
        $this->dbFile = sys_get_temp_dir() . '/harvester_test_' . uniqid() . '.db';

        // The app's own wiring (databases.yml) is applied on the first DataStore made in a process, over any resolver set
        // before it: applied here first, so the test's database below is the one every DataStore uses, and the framework's
        // resolver is kept to be given back after the test.
        // Its schema cache too (it reads the app's settings, which this app does not define): no cache for the test's tables.
        if (class_exists(PackageWiring::class)) {
            PackageWiring::applyTo(DataStore::class);
        }
        $this->wired = DataStore::getConfigResolver();
        DataStore::setSchemaCache(static fn(string $key): mixed => false, static function (string $key, mixed $val): void {});
        DataStore::configure(['main' => [
            'type' => 'sqlite', 'host' => '', 'port' => '',
            'name' => $this->dbFile, 'user' => '', 'password' => '',
        ]]);

        // Build the schema via a direct connection BEFORE any DataStore is constructed
        // (DataStore construction introspects its table, which must already exist).
        $conn = new SqlDatabaseConnection('sqlite', false, false, $this->dbFile, 'utf8', '', '', '', false, []);
        Schema::create($conn);
    }

    protected function tearDown(): void
    {
        DataStore::flushConnections();
        if ($this->wired !== null) { DataStore::setConfigResolver($this->wired); }
        if ($this->dbFile && file_exists($this->dbFile)) {
            @unlink($this->dbFile);
        }
    }
}
