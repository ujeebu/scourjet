<?php
namespace Taphra\Ai\Schema;

/**
 * A small JSON Schema validator for structured answers.
 *
 * It checks the keywords structured answers rely on: type, enum, const, properties, required,
 * additionalProperties, items, prefixItems, minItems, maxItems, anyOf, oneOf, allOf, not,
 * minLength, maxLength, pattern, minimum, maximum, exclusiveMinimum, exclusiveMaximum, and
 * local $ref ("#/$defs/..." or "#/definitions/..."). Other keywords are ignored, never failed.
 *
 * Values are checked as json_decode($json, true) returns them: a JSON object is an associative
 * array, and an empty array counts as either an empty object or an empty list.
 */
final class JsonSchemaValidator
{
    /** @var array<string, mixed> */
    private array $root = [];

    /**
     * The problems found, each with the JSON path where it was found. Empty when the value is valid.
     *
     * @param array<string, mixed> $schema
     * @return list<string>
     */
    public function errors(mixed $value, array $schema): array
    {
        $this->root = $schema;
        $errors = [];
        $this->check($value, $schema, '$', $errors, 0);
        return $errors;
    }

    /**
     * @param array<string, mixed> $schema
     */
    public function isValid(mixed $value, array $schema): bool
    {
        return $this->errors($value, $schema) === [];
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function check(mixed $value, array $schema, string $path, array &$errors, int $depth): void
    {
        if ($depth > 64) {
            return;
        }

        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $target = $this->resolve($schema['$ref']);
            if ($target !== null) {
                $this->check($value, $target, $path, $errors, $depth + 1);
            }
        }

        if (array_key_exists('type', $schema) && !$this->matchesType($value, $schema['type'])) {
            $errors[] = "$path: expected " . implode(' or ', (array) $schema['type']) . ', got ' . $this->typeOf($value);
            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && !$this->inList($value, $schema['enum'])) {
            $errors[] = "$path: value is not one of the allowed values";
        }
        if (array_key_exists('const', $schema) && !$this->same($value, $schema['const'])) {
            $errors[] = "$path: value does not equal the expected constant";
        }

        if (is_array($value) && $this->isObjectValue($value) && !($value === [] && $this->expectsList($schema))) {
            $this->checkObject($value, $schema, $path, $errors, $depth);
        }
        if (is_array($value) && array_is_list($value)) {
            $this->checkList($value, $schema, $path, $errors, $depth);
        }
        if (is_string($value)) {
            $this->checkString($value, $schema, $path, $errors);
        }
        if ((is_int($value) || is_float($value)) && !is_bool($value)) {
            $this->checkNumber($value, $schema, $path, $errors);
        }

        foreach (['allOf', 'anyOf', 'oneOf'] as $keyword) {
            if (!isset($schema[$keyword]) || !is_array($schema[$keyword])) {
                continue;
            }
            $passed = 0;
            $inner  = [];
            foreach ($schema[$keyword] as $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                $subErrors = [];
                $this->check($value, $sub, $path, $subErrors, $depth + 1);
                if ($subErrors === []) {
                    $passed++;
                } else {
                    $inner = array_merge($inner, $subErrors);
                }
            }
            $count = count(array_filter($schema[$keyword], 'is_array'));
            if ($keyword === 'allOf' && $passed < $count) {
                array_push($errors, ...$inner);
            } elseif ($keyword === 'anyOf' && $passed === 0 && $count > 0) {
                $errors[] = "$path: value matches none of the anyOf schemas";
            } elseif ($keyword === 'oneOf' && $passed !== 1 && $count > 0) {
                $errors[] = "$path: value must match exactly one oneOf schema, matched $passed";
            }
        }

        if (isset($schema['not']) && is_array($schema['not'])) {
            $subErrors = [];
            $this->check($value, $schema['not'], $path, $subErrors, $depth + 1);
            if ($subErrors === []) {
                $errors[] = "$path: value must not match the \"not\" schema";
            }
        }
    }

    /**
     * @param array<mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkObject(array $value, array $schema, string $path, array &$errors, int $depth): void
    {
        foreach ((array) ($schema['required'] ?? []) as $name) {
            if (!array_key_exists((string) $name, $value)) {
                $errors[] = "$path: missing required property \"$name\"";
            }
        }

        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : [];
        foreach ($properties as $name => $sub) {
            if (is_array($sub) && array_key_exists($name, $value)) {
                $this->check($value[$name], $sub, $path . '.' . $name, $errors, $depth + 1);
            }
        }

        $additional = $schema['additionalProperties'] ?? null;
        if ($additional === false || is_array($additional)) {
            foreach ($value as $name => $item) {
                if (array_key_exists($name, $properties)) {
                    continue;
                }
                if ($additional === false) {
                    $errors[] = "$path: unexpected property \"$name\"";
                } else {
                    $this->check($item, $additional, $path . '.' . $name, $errors, $depth + 1);
                }
            }
        }
    }

    /**
     * @param list<mixed> $value
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkList(array $value, array $schema, string $path, array &$errors, int $depth): void
    {
        $count = count($value);
        if (isset($schema['minItems']) && $count < (int) $schema['minItems']) {
            $errors[] = "$path: expected at least {$schema['minItems']} items, got $count";
        }
        if (isset($schema['maxItems']) && $count > (int) $schema['maxItems']) {
            $errors[] = "$path: expected at most {$schema['maxItems']} items, got $count";
        }

        $prefix = is_array($schema['prefixItems'] ?? null) ? $schema['prefixItems'] : [];
        $items  = $schema['items'] ?? null;
        if (is_array($items) && array_is_list($items) && $items !== []) {
            // Older tuple form: "items" as a list of schemas.
            $prefix = $items;
            $items  = null;
        }
        foreach ($value as $i => $item) {
            $sub = $prefix[$i] ?? $items;
            if (is_array($sub)) {
                $this->check($item, $sub, $path . '[' . $i . ']', $errors, $depth + 1);
            } elseif ($sub === false && $i >= count($prefix)) {
                $errors[] = "$path: unexpected item at index $i";
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkString(string $value, array $schema, string $path, array &$errors): void
    {
        $length = mb_strlen($value);
        if (isset($schema['minLength']) && $length < (int) $schema['minLength']) {
            $errors[] = "$path: string shorter than {$schema['minLength']} characters";
        }
        if (isset($schema['maxLength']) && $length > (int) $schema['maxLength']) {
            $errors[] = "$path: string longer than {$schema['maxLength']} characters";
        }
        if (isset($schema['pattern']) && is_string($schema['pattern'])) {
            $regex = '/' . str_replace('/', '\/', $schema['pattern']) . '/u';
            $match = @preg_match($regex, $value);
            if ($match === 0) {
                $errors[] = "$path: string does not match the pattern {$schema['pattern']}";
            }
        }
    }

    /**
     * @param array<string, mixed> $schema
     * @param list<string> $errors
     */
    private function checkNumber(int|float $value, array $schema, string $path, array &$errors): void
    {
        if (isset($schema['minimum']) && is_numeric($schema['minimum']) && $value < $schema['minimum']) {
            $errors[] = "$path: $value is below the minimum {$schema['minimum']}";
        }
        if (isset($schema['maximum']) && is_numeric($schema['maximum']) && $value > $schema['maximum']) {
            $errors[] = "$path: $value is above the maximum {$schema['maximum']}";
        }
        if (isset($schema['exclusiveMinimum']) && is_numeric($schema['exclusiveMinimum']) && $value <= $schema['exclusiveMinimum']) {
            $errors[] = "$path: $value must be above {$schema['exclusiveMinimum']}";
        }
        if (isset($schema['exclusiveMaximum']) && is_numeric($schema['exclusiveMaximum']) && $value >= $schema['exclusiveMaximum']) {
            $errors[] = "$path: $value must be below {$schema['exclusiveMaximum']}";
        }
    }

    /**
     * Whether $value matches the schema type, or one of the types when it is a list. A float
     * with no fraction counts as an integer, an empty array as both an array and an object, and
     * an unknown type name matches anything.
     */
    private function matchesType(mixed $value, mixed $type): bool
    {
        foreach ((array) $type as $t) {
            $ok = match ($t) {
                'string'  => is_string($value),
                'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX),
                'number'  => (is_int($value) || is_float($value)),
                'boolean' => is_bool($value),
                'null'    => $value === null,
                'array'   => is_array($value) && array_is_list($value),
                'object'  => is_array($value) && $this->isObjectValue($value),
                default   => true,
            };
            if ($ok) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<mixed> $value
     */
    private function isObjectValue(array $value): bool
    {
        return $value === [] || !array_is_list($value);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function expectsList(array $schema): bool
    {
        $type = $schema['type'] ?? null;
        return $type === 'array' || (is_array($type) && in_array('array', $type, true) && !in_array('object', $type, true));
    }

    /**
     * The JSON type name of $value for error messages. An empty array is reported as 'object'.
     */
    private function typeOf(mixed $value): string
    {
        return match (true) {
            $value === null                       => 'null',
            is_bool($value)                       => 'boolean',
            is_int($value)                        => 'integer',
            is_float($value)                      => 'number',
            is_string($value)                     => 'string',
            is_array($value) && array_is_list($value) && $value !== [] => 'array',
            is_array($value)                      => 'object',
            default                               => gettype($value),
        };
    }

    /**
     * @param array<mixed> $list
     */
    private function inList(mixed $value, array $list): bool
    {
        foreach ($list as $allowed) {
            if ($this->same($value, $allowed)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Equality for enum and const: numbers compare by value (1 equals 1.0), anything else must be
     * identical, so arrays must match with their keys in the same order.
     */
    private function same(mixed $a, mixed $b): bool
    {
        if ((is_int($a) || is_float($a)) && (is_int($b) || is_float($b))) {
            return $a == $b;
        }
        return $a === $b;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolve(string $ref): ?array
    {
        if (!str_starts_with($ref, '#')) {
            return null;
        }
        $node = $this->root;
        foreach (array_filter(explode('/', substr($ref, 1)), fn($p) => $p !== '') as $part) {
            $part = str_replace(['~1', '~0'], ['/', '~'], $part);
            if (!is_array($node) || !array_key_exists($part, $node)) {
                return null;
            }
            $node = $node[$part];
        }
        return is_array($node) ? $node : null;
    }
}
