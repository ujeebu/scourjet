<?php
namespace Taphra\Ai\Schema;

/**
 * JSON Schema helpers shared by the providers.
 *
 * PHP arrays cannot tell an empty JSON object from an empty list, so a schema written as
 * ['type' => 'object', 'properties' => []] would be sent as "properties": [], which providers
 * reject. forWire() fixes those spots before a schema is encoded.
 */
final class JsonSchema
{
    /** Keywords whose value maps names to schemas. */
    private const SCHEMA_MAPS = ['properties', 'patternProperties', '$defs', 'definitions', 'dependentSchemas'];

    /** Keywords whose value is a list of schemas. */
    private const SCHEMA_LISTS = ['anyOf', 'oneOf', 'allOf', 'prefixItems'];

    /** Keywords whose value is one schema. */
    private const SCHEMA_SINGLE = ['additionalProperties', 'not', 'if', 'then', 'else', 'contains', 'propertyNames'];

    /**
     * A tool's input schema, ready to encode: an empty schema becomes an object with no
     * properties, and a schema with properties but no type gets type "object".
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function forToolInput(array $schema): array
    {
        if ($schema === []) {
            $schema = ['type' => 'object', 'properties' => []];
        } elseif (!isset($schema['type']) && isset($schema['properties'])) {
            $schema = ['type' => 'object'] + $schema;
        }
        return self::forWire($schema);
    }

    /**
     * The schema with every map of sub-schemas (properties, $defs, ...) that is empty turned into
     * an object, so it encodes as {} and not [].
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function forWire(array $schema): array
    {
        foreach ($schema as $key => $value) {
            if (!is_array($value)) {
                continue;
            }
            if (in_array($key, self::SCHEMA_MAPS, true)) {
                if ($value === []) {
                    $schema[$key] = new \stdClass();
                    continue;
                }
                foreach ($value as $name => $sub) {
                    if (is_array($sub)) {
                        $value[$name] = self::forWire($sub);
                    }
                }
                $schema[$key] = $value;
            } elseif (in_array($key, self::SCHEMA_LISTS, true)) {
                $schema[$key] = array_map(fn($sub) => is_array($sub) ? self::forWire($sub) : $sub, $value);
            } elseif ($key === 'items') {
                $schema[$key] = array_is_list($value) && $value !== []
                    ? array_map(fn($sub) => is_array($sub) ? self::forWire($sub) : $sub, $value)
                    : ($value === [] ? new \stdClass() : self::forWire($value));
            } elseif (in_array($key, self::SCHEMA_SINGLE, true)) {
                $schema[$key] = $value === [] ? new \stdClass() : self::forWire($value);
            }
        }
        return $schema;
    }

    /**
     * True when the schema meets OpenAI's strict mode rules: the root is an object, and every
     * object in it is closed (additionalProperties false) with all of its properties required.
     *
     * @param array<string, mixed> $schema
     */
    public static function fitsStrict(array $schema): bool
    {
        return self::isObject($schema) && self::strictAll($schema);
    }

    /**
     * The schema with additionalProperties set to false on every object that does not say
     * otherwise (Anthropic's structured output requires closed objects).
     *
     * @param array<string, mixed> $schema
     * @return array<string, mixed>
     */
    public static function closeObjects(array $schema): array
    {
        if (self::isObject($schema) && !array_key_exists('additionalProperties', $schema)) {
            $schema['additionalProperties'] = false;
        }
        foreach (self::children($schema) as [$key, $name, $sub]) {
            $closed = self::closeObjects($sub);
            if ($name === null) {
                $schema[$key] = $closed;
            } else {
                $schema[$key][$name] = $closed;
            }
        }
        return $schema;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public static function isObject(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        return $type === 'object'
            || (is_array($type) && in_array('object', $type, true))
            || ($type === null && isset($schema['properties']) && is_array($schema['properties']));
    }

    /**
     * @param array<string, mixed> $schema
     */
    private static function strictAll(array $schema): bool
    {
        if (self::isObject($schema)) {
            if (($schema['additionalProperties'] ?? null) !== false) {
                return false;
            }
            $properties = is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : [];
            $required   = is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : [];
            if (array_diff($properties, $required) !== []) {
                return false;
            }
        }
        foreach (self::children($schema) as [, , $sub]) {
            if (!self::strictAll($sub)) {
                return false;
            }
        }
        return true;
    }

    /**
     * The sub-schemas of a schema, each as [keyword, name or index (null for a single schema), schema].
     *
     * @param array<string, mixed> $schema
     * @return list<array{0: string, 1: string|int|null, 2: array<string, mixed>}>
     */
    private static function children(array $schema): array
    {
        $found = [];
        foreach (self::SCHEMA_MAPS as $key) {
            if (is_array($schema[$key] ?? null)) {
                foreach ($schema[$key] as $name => $sub) {
                    if (is_array($sub)) {
                        $found[] = [$key, $name, $sub];
                    }
                }
            }
        }
        foreach (self::SCHEMA_LISTS as $key) {
            if (is_array($schema[$key] ?? null)) {
                foreach ($schema[$key] as $i => $sub) {
                    if (is_array($sub)) {
                        $found[] = [$key, $i, $sub];
                    }
                }
            }
        }
        $items = $schema['items'] ?? null;
        if (is_array($items) && $items !== []) {
            if (array_is_list($items)) {
                foreach ($items as $i => $sub) {
                    if (is_array($sub)) {
                        $found[] = ['items', $i, $sub];
                    }
                }
            } else {
                $found[] = ['items', null, $items];
            }
        }
        foreach (['additionalProperties', 'not'] as $key) {
            if (is_array($schema[$key] ?? null) && $schema[$key] !== []) {
                $found[] = [$key, null, $schema[$key]];
            }
        }
        return $found;
    }
}
