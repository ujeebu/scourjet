<?php
namespace App\Lib\Harvester\Domain;

enum PlanStatus: string
{
    case Draft = 'draft';
    case Approved = 'approved';
    case Superseded = 'superseded';
}
