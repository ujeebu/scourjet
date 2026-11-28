<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * A mark as a labelled example (LabelStore): what was marked (the dataset, its search, the row
 * and, for a cell, its column and value), why (the reason code and text), where the value or the
 * row was read (url, host, layout: Reveal\PageLayout), what the search looks for (the entity type
 * and the schema's field kinds), when and by whom.
 */
final class MarkLabels
{
    /** Longest value or field kept in a label, in characters. */
    private const VALUE_MAX = 300;

    /**
     * @param string $mark 'cut', 'keep', 'cell' or 'clear'
     * @param ?string $column the marked cell's column (null: the row)
     * @return array<string,mixed>
     */
    public static function of(Dataset $ds, DatasetRow $row, string $mark, ?string $code, string $text, string $user, ?string $column = null): array
    {
        $types = self::fieldTypes($ds->schema);
        $value = $column !== null ? self::cellValue($row, $column) : self::identity($ds, $row);
        $url = $column !== null ? self::cellUrl($row, $column, $value) : '';
        if ($url === '') {
            $url = (string) ($row->source['url'] ?? '');
        }
        $host = $url !== '' ? PageLayout::host($url) : strtolower((string) ($row->source['host'] ?? ''));
        $label = [
            'user' => $user,
            'dataset' => $ds->id,
            'search' => (string) ($ds->search['id'] ?? ''),
            'row' => $row->id,
            'column' => $column,
            'mark' => $mark,
            'code' => $code,
            'text' => mb_substr(trim($text), 0, 300),
            'value' => $value,
            'url' => $url,
            'host' => str_starts_with($host, 'www.') ? substr($host, 4) : $host,
            'layout' => $url !== '' ? PageLayout::of($url) : '',
            'entity_type' => self::entityType($ds),
            'field_types' => $types,
            'field_type' => $column !== null ? ($types[$column] ?? null) : null,
        ];
        if ($column === null) {
            $label['fields'] = self::fields($row);   // what the row held when marked (a verified keep's values)
        }
        return $label;
    }

    /**
     * What the search looks for, in a word or two: its identity column's name without a trailing
     * "name" (`company_name` => `company`), else the template the dataset was made from.
     */
    public static function entityType(Dataset $ds): string
    {
        foreach ($ds->schema as $f) {
            [$name, , $role] = Normalizer::describe($f);
            if ($role === 'identity' && $name !== '') {
                $n = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower($name)), '_');
                $n = trim((string) preg_replace('/(^|_)(name|title)$/', '', $n), '_');
                if ($n !== '') {
                    return $n;
                }
                break;
            }
        }
        return $ds->templateKey !== '' ? $ds->templateKey : 'entry';
    }

    /** @return array<string,string> field name => the kind it is known under across searches (SchemaFields::kind) */
    public static function fieldTypes(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            if ($name !== '') {
                $out[$name] = SchemaFields::kind($f, $schema);
            }
        }
        return $out;
    }

    /** The row's value of $column, or the value a mark took out of it. */
    public static function cellValue(DatasetRow $row, string $column): ?string
    {
        $v = $row->fields[$column] ?? ($row->cellMarks[$column]['removed'] ?? null);
        return is_scalar($v) && trim((string) $v) !== '' ? mb_substr(trim((string) $v), 0, self::VALUE_MAX) : null;
    }

    private static function identity(Dataset $ds, DatasetRow $row): ?string
    {
        foreach ($ds->schema as $f) {
            [$name, , $role] = Normalizer::describe($f);
            if ($role === 'identity') {
                return self::cellValue($row, $name);
            }
        }
        $first = array_key_first($row->fields);
        return $first !== null ? self::cellValue($row, (string) $first) : null;
    }

    /** The page the cell's value was read on: its latest field source with that value. */
    private static function cellUrl(DatasetRow $row, string $column, ?string $value): string
    {
        $url = '';
        foreach ((array) ($row->fieldSources[$column] ?? []) as $e) {
            if (is_array($e) && $value !== null && trim((string) ($e['value'] ?? '')) === $value && (string) ($e['url'] ?? '') !== '') {
                $url = (string) $e['url'];
            }
        }
        return $url;
    }

    /** @return array<string,string> */
    private static function fields(DatasetRow $row): array
    {
        $out = [];
        foreach ($row->fields as $k => $v) {
            if (is_scalar($v) && trim((string) $v) !== '') {
                $out[(string) $k] = mb_substr(trim((string) $v), 0, self::VALUE_MAX);
            }
        }
        return $out;
    }
}
