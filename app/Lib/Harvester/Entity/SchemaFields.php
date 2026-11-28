<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Field;

/**
 * Schema helpers the targeted reads and the host knowledge share: the schema as Field objects,
 * its types, the fields a page read can give, and the kind a field is known under across
 * searches.
 */
final class SchemaFields
{
    /** @var list<string>|null field types that say only how a value is stored (app/Config/field_storage_types.json) */
    private static ?array $storageTypes = null;

    /**
     * The schema as Field objects, which is what the page reader reads against (a stored
     * schema holds arrays).
     *
     * @return list<Field>
     */
    public static function fields(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            if ($f instanceof Field) {
                $out[] = $f;
                continue;
            }
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name !== '') {
                // A condition column keeps its mark (Validators\RequestConditions): the reader is told the condition.
                $mark = \App\Lib\Harvester\Validators\RequestConditions::mark($f);
                $out[] = new Field($name, $type, role: $role, condition: $mark['condition'], expected: $mark['expected']);
            }
        }
        return $out;
    }

    /** @return array<string,string> field name => type */
    public static function types(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '') {
                $out[$name] = $type;
            }
        }
        return $out;
    }

    /**
     * The fields a page read can give, in schema order: every field but a url field that is not
     * website-like (only an entity's own link fills a url field).
     *
     * @return list<string>
     */
    public static function pageReadable(array $schema): array
    {
        $website = Normalizer::websiteFieldNames($schema);
        $out = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '' && ($type !== 'url' || in_array($name, $website, true))) {
                $out[] = $name;
            }
        }
        return $out;
    }

    /**
     * The kind a field is known under across searches: its type when the type says what the value
     * is (any type but a storage type), `type:name` when the schema has more than one field of
     * that type (so a price and a sale price stay apart), else `text:name`. Names are lower-cased,
     * every run of other characters than letters and digits made one `_`.
     *
     * @param array $schema the field's schema (empty: the field alone)
     */
    public static function kind(mixed $field, array $schema = []): string
    {
        [$name, $type] = Normalizer::describe($field);
        $norm = trim((string) preg_replace('/[^\p{L}\p{N}]+/u', '_', mb_strtolower($name)), '_');
        if (in_array($type, self::storageTypes(), true)) {
            return 'text:' . $norm;
        }
        $same = 0;
        foreach ($schema as $f) {
            $same += Normalizer::describe($f)[1] === $type ? 1 : 0;
        }
        return $same > 1 ? $type . ':' . $norm : $type;
    }

    /** @return list<string> */
    private static function storageTypes(): array
    {
        if (self::$storageTypes === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/field_storage_types.json'), true);
            self::$storageTypes = array_values(array_map(static fn($t): string => strtolower((string) $t), (array) ($json['types'] ?? [])));
        }
        return self::$storageTypes;
    }
}
