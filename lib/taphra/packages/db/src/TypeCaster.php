<?php
namespace Taphra;

/**
 * Maps raw PDO string values to native PHP types based on the column's
 * database type string.
 *
 * Used by SqlAdapter subclasses after fetching rows.
 *
 * Extend or replace via SqlAdapter::setTypeCaster(TypeCaster $tc).
 */
class TypeCaster
{
    /**
     * Cast a single raw value given its database column type string.
     *
     * @param string|null $rawValue
     * @param string      $dbType   e.g. "int", "tinyint(1)", "json", "datetime"
     * @return mixed
     */
    public function cast($rawValue, $dbType)
    {
        if ($rawValue === null) {
            return null;
        }

        $lower = strtolower(trim($dbType));

        // Boolean: tinyint(1) or bool/boolean
        if ($lower === 'tinyint(1)' || $lower === 'bool' || $lower === 'boolean') {
            return (bool)(int)$rawValue;
        }

        // Integers
        if (preg_match('/^(tinyint|smallint|mediumint|int|integer|bigint)\b/i', $lower)) {
            return (int)$rawValue;
        }

        // Floats
        if (preg_match('/^(float|double|decimal|numeric|real)\b/i', $lower)) {
            return (float)$rawValue;
        }

        // JSON
        if ($lower === 'json' || $lower === 'jsonb') {
            $decoded = json_decode($rawValue, true);
            return ($decoded !== null || $rawValue === 'null') ? $decoded : $rawValue;
        }

        // Everything else (varchar, text, datetime, etc.) stays as string
        return $rawValue;
    }

    /**
     * Cast all values in a row array using the provided schema map.
     *
     * @param array $row       Associative array of column => rawValue
     * @param array $schemaMap Associative array of column => dbType string
     * @return array
     */
    public function castRow(array $row, array $schemaMap)
    {
        foreach ($row as $col => $val) {
            if (isset($schemaMap[$col])) {
                $row[$col] = $this->cast($val, $schemaMap[$col]);
            }
        }
        return $row;
    }
}
