<?php
namespace App\Lib\Harvester\Port\Default;

use App\Lib\Harvester\Port\Scorer;

final class CoverageScorer implements Scorer
{
    public function score(array $fields, array $schema): array
    {
        $perField = [];
        $fieldNames = [];

        // Extract field names from schema
        foreach ($schema as $fieldDef) {
            if (isset($fieldDef['name']) && is_string($fieldDef['name'])) {
                $fieldNames[] = $fieldDef['name'];
            }
        }

        // Grade 100 when schema is empty
        if (empty($fieldNames)) {
            return [
                'grade' => 100,
                'perField' => [],
            ];
        }

        // Evaluate each field in the schema
        $filled = 0;
        foreach ($fieldNames as $name) {
            $isFilled = !empty($fields[$name]);
            $perField[$name] = $isFilled;
            if ($isFilled) {
                $filled++;
            }
        }

        // Calculate grade as percentage of filled fields
        $grade = (int) round(100 * $filled / count($fieldNames));

        return [
            'grade' => $grade,
            'perField' => $perField,
        ];
    }
}
