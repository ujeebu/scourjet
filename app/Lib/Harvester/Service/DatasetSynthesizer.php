<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\Template;

/**
 * Turns a plain prompt into the dataset fields a search needs (the prompt-first web path).
 * $hint is an example template the user started from; its columns are a suggestion only —
 * the prompt text decides. $requiredColumns are the user's own column names: they keep their names
 * and order (the first is the identity field), the synthesizer only assigns their types and roles
 * and may add its own columns after them. $location is a place the caller gave (the API): the
 * synthesizer is told it on a labelled line; null asks exactly as before.
 */
interface DatasetSynthesizer
{
    /**
     * @param list<string> $requiredColumns
     * @return array{name:string, objective:string, schema:array, sources:array, providers:array, dedupKey:array, budget:array}
     */
    public function synthesize(string $prompt, ?Template $hint, array $requiredColumns = [], ?string $location = null): array;
}
