<?php
namespace App\Lib\Harvester\Llm;

/**
 * Bounds on the lists of a structured answer: the most entries each top-level list may hold. The
 * same bounds go to the model (each list's maxItems in the schema, and one sentence saying them)
 * and are applied to its answer (cut()), since a model does not always keep to a schema's maxItems.
 * Generic: any structured call names its own lists and bounds.
 */
final class ListBounds
{
    /** $schema with each bounded top-level array given its maxItems. @param array<string,int> $bounds */
    public static function schema(array $schema, array $bounds): array
    {
        foreach ($bounds as $name => $max) {
            if (($schema['properties'][$name]['type'] ?? null) === 'array') {
                $schema['properties'][$name]['maxItems'] = $max;
            }
        }
        return $schema;
    }

    /** The bounds in words, for the instructions: "at most 40 seed_queries, at most 20 serp_inputs". @param array<string,int> $bounds */
    public static function words(array $bounds): string
    {
        return implode(', ', array_map(static fn(string $name, int $max): string => "at most $max $name", array_keys($bounds), $bounds));
    }

    /**
     * $answer with each bounded list kept to its first entries: a list of text loses its repeated
     * entries first (the same text, ignoring case and spacing), then what is past its bound.
     *
     * @param array<string,mixed> $answer @param array<string,int> $bounds
     * @return array{0: array<string,mixed>, 1: array<string,int>} the answer, and how many entries each list lost
     */
    public static function cut(array $answer, array $bounds): array
    {
        $lost = [];
        foreach ($bounds as $name => $max) {
            if (!is_array($answer[$name] ?? null) || !array_is_list($answer[$name])) { continue; }
            $list = $answer[$name];
            $before = count($list);
            if ($list !== [] && array_filter($list, 'is_string') === $list) {
                $seen = [];
                $list = array_values(array_filter($list, static function (string $s) use (&$seen): bool {
                    $k = mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
                    if (isset($seen[$k])) { return false; }
                    return $seen[$k] = true;
                }));
            }
            $answer[$name] = array_slice($list, 0, max(0, $max));
            if (count($answer[$name]) < $before) { $lost[$name] = $before - count($answer[$name]); }
        }
        return [$answer, $lost];
    }
}
