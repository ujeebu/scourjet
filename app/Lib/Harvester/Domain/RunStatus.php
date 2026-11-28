<?php
namespace App\Lib\Harvester\Domain;

enum RunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case Complete = 'complete';
    case Halted = 'halted';
    case Failed = 'failed';
}
