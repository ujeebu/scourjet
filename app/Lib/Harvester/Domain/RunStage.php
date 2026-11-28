<?php
namespace App\Lib\Harvester\Domain;

enum RunStage: string
{
    case Plan = 'plan';
    case Search = 'search';
    case Discover = 'discover';
    case Extract = 'extract';
    case Score = 'score';
    case Learn = 'learn';
}
