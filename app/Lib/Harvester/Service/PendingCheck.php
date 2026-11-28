<?php
namespace App\Lib\Harvester\Service;

/**
 * Inside the record lock, a patch turned out to change text a person wrote (PersonEdits): it leaves
 * the lock unmade, so the content check (an AI call) runs outside it, and the patch is made again
 * (RunService::patchDataset). Never leaves the facade.
 */
final class PendingCheck extends \RuntimeException
{
    /** @param array<string, string|list<string>> $text */
    public function __construct(public readonly array $text)
    {
        parent::__construct('A change to text a person wrote waits for the content check.');
    }
}
