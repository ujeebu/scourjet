<?php
namespace App\Lib\Harvester\Service;

/**
 * A change to read had no words (RunService::readChange): only spaces, of any kind. Nothing was checked, read or charged. A
 * RuntimeException, as every other reason a change is not read, so a caller that maps those maps this one too (PlanChange).
 */
final class NoChangeWords extends \RuntimeException
{
    public function __construct()
    {
        parent::__construct('No change to read.');
    }
}
