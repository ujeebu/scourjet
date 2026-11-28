<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Template;
use App\Lib\Harvester\Understanding\Assignment;

/**
 * A DatasetSynthesizer that can draft from the assignment read before drafting (understand_first):
 * what one row is is the assignment's kind, the search terms come from it, and the reading is
 * kept on the search (sources.understanding).
 */
interface UnderstoodSynthesizer extends DatasetSynthesizer
{
    /**
     * @param list<string> $requiredColumns
     * @return array{name:string, objective:string, schema:array, sources:array, providers:array, dedupKey:array, budget:array}
     */
    public function synthesizeUnderstood(string $prompt, ?Template $hint, array $requiredColumns, Assignment $assignment, ?string $location = null): array;
}
