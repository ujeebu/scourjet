<?php
namespace App\Lib\Harvester\Service;

/**
 * A DatasetSynthesizer whose drafter is told what earlier searches learned (search types, productive sources): for a
 * search of $workspaceId, only what that search may read (Knowledge\KnowledgeScope: the install's, hosted the
 * workspace's own).
 */
interface ScopedSynthesizer extends DatasetSynthesizer
{
    /** This synthesizer for a search of $workspaceId. */
    public function forWorkspace(string $workspaceId): DatasetSynthesizer;
}
