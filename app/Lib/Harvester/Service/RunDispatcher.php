<?php
namespace App\Lib\Harvester\Service;

interface RunDispatcher
{
    public function dispatch(string $runId): void;
}
