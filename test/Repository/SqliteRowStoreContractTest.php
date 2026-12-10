<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Repository\RowRepository;
use App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** The SQLite store keeps the row store's promises, the same ones as the files. */
#[RequiresPhpExtension('pdo_sqlite')]
final class SqliteRowStoreContractTest extends RowStoreContract
{
    protected function store(string $baseDir): RowRepository
    {
        return new SqliteRowRepository($baseDir);
    }

    protected function storeExpr(string $baseDir): string
    {
        return 'new \App\Lib\Harvester\Repository\Sqlite\SqliteRowRepository(' . var_export($baseDir, true) . ')';
    }
}
