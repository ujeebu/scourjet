<?php
namespace App\Lib\Harvester;

final class Field
{
    /** @param array<string,mixed> $rules declarative validation rules (regex/in/min/max/contains) */
    public readonly string $role;
    /** The schema declared the role (false: inferred from the column's name and type). */
    public readonly bool $roleDeclared;
    public function __construct(
        public readonly string $name,
        public readonly string $type = 'string',
        public readonly bool $required = false,
        public readonly string $priority = 'med',
        public readonly ?string $validator = null,
        public readonly array $rules = [],
        ?string $role = null,
        /**
         * A condition column's mark (Validators\RequestConditions, the parked change condition_columns): what every
         * row must have, in the request's words ('' for any other column), and the answer that meets it.
         */
        public readonly string $condition = '',
        public readonly ?bool $expected = null,
    ) {
        $this->roleDeclared = $role !== null && $role !== '';
        $this->role = $this->roleDeclared
            ? strtolower($role)
            : self::inferRole($name, $type);
    }

    /**
     * A field's rules as they check values: a `contains` rule whose text is only a word of the
     * field's own name ("retailer_name" must contain "retailer") describes the column, never a
     * value, and is left out.
     *
     * @param array<string,mixed> $rules
     * @return array<string,mixed>
     */
    public static function valueRules(string $name, array $rules): array
    {
        $needle = is_scalar($rules['contains'] ?? null) ? mb_strtolower(trim((string) $rules['contains'])) : '';
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($needle !== '' && in_array($needle, $words, true)) {
            unset($rules['contains']);
        }
        return $rules;
    }

    /** Generic (non-domain) role inference for configs that don't declare one. */
    public static function inferRole(string $name, string $type): string
    {
        $n = strtolower($name); $t = strtolower($type);
        if ($n === 'url' || $t === 'url') return 'meta';
        if (in_array($t, ['phone', 'email'], true)
            || in_array($n, ['phone', 'email', 'address', 'tel', 'mobile', 'fax', 'contact'], true)) return 'contact';
        if (in_array($n, ['name', 'title', 'fullname', 'full_name', 'company', 'product', 'product_name', 'label'], true)) return 'identity';
        return 'value';
    }
}
