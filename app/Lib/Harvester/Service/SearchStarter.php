<?php
namespace App\Lib\Harvester\Service;

/** Kicks off planning for a dataset whose search is in the `planning` state (see RunService::planAndBegin). */
interface SearchStarter
{
    public function dispatch(string $datasetId): void;
}
