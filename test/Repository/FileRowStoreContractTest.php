<?php
namespace App\Test\Repository;

use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Repository\RowRepository;

/** The file store keeps the row store's promises. */
final class FileRowStoreContractTest extends RowStoreContract
{
    protected function store(string $baseDir): RowRepository
    {
        return new FileRowRepository($baseDir);
    }

    protected function storeExpr(string $baseDir): string
    {
        return 'new \App\Lib\Harvester\Repository\File\FileRowRepository(' . var_export($baseDir, true) . ')';
    }
}
