<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Repository\RowRepository;
use App\Lib\Harvester\Repository\RowStores;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/** The router with the switch on keeps the row store's promises: each search converts on its first write, then lives in its database. */
#[RequiresPhpExtension('pdo_sqlite')]
final class RowStoresContractTest extends RowStoreContract
{
    protected function store(string $baseDir): RowRepository
    {
        return new RowStores($baseDir, true);
    }

    protected function storeExpr(string $baseDir): string
    {
        return 'new \App\Lib\Harvester\Repository\RowStores(' . var_export($baseDir, true) . ', true)';
    }
}
