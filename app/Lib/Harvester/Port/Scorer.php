<?php
namespace App\Lib\Harvester\Port;

interface Scorer
{
    /**
     * Score the completeness of a record based on filled fields.
     *
     * @param array<string,mixed> $fields the record fields to evaluate
     * @param array<array<string,mixed>> $schema the expected schema (array of field definitions)
     *
     * @return array{grade:int, perField:array<string,bool>}
     *   - grade: 0-100 integer representing field coverage percentage
     *   - perField: map of field name => whether the field is filled (non-empty)
     */
    public function score(array $fields, array $schema): array;
}
