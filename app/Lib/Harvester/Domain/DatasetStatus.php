<?php
namespace App\Lib\Harvester\Domain;

enum DatasetStatus: string
{
    case Draft = 'draft';
    case Running = 'running';
    case Complete = 'complete';
}
