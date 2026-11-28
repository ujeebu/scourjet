<?php

namespace App\Lib\Share;

use App\Lib\Engine\Contract\{ColumnSpec, PersonGuard};
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Entity\Normalizer;

/**
 * What never leaves the account through a share link or an example (design section 3): a column about a person (PersonGuard:
 * typed person or role, flagged person, or a person word in its name) and every phone and email column (by its type, its
 * validator, or the type's word in its name). A search whose row is a person (PersonGuard on the row kind's words, or its
 * identity column is about a person) is never shared at all.
 */
final class ColumnPrivacy
{
    /** The reasons a column stays out, as the preview says them. */
    public const PERSON = 'about a person';
    public const CONTACT = 'phone or email';

    /** The validators of a phone number or an email address (ValidatorRegistry). */
    private const CONTACT_VALIDATORS = ['phone', 'email'];
    /** The words a phone or email column goes by, as its type or in its name (the types, FieldAliases, Field::inferRole). */
    private const CONTACT_WORDS = ['phone', 'email', 'tel', 'telephone', 'mobile', 'fax'];

    /** @param ?PersonGuard $kinds the kinds of row that are people (app/Config/person-kinds.json), matched on the row kind */
    public function __construct(private readonly PersonGuard $guard, private readonly ?PersonGuard $kinds = null) {}

    public static function default(): self
    {
        $file = dirname(__DIR__, 2) . '/Config/person-kinds.json';
        $kinds = (array) (json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR)['kinds'] ?? []);
        return new self(PersonGuard::default(), new PersonGuard(array_map('strval', $kinds)));
    }

    /**
     * Why a schema column cannot leave: PERSON, CONTACT, or '' when it may.
     * @param array<string, mixed> $field a dataset schema column ({name, type, validator, person, ...})
     */
    public function why(array $field): string
    {
        $name = trim((string) ($field['name'] ?? ''));
        $type = mb_strtolower(trim((string) ($field['type'] ?? '')));
        if ($this->guard->isPersonColumn(new ColumnSpec($name, $type, false, person: !empty($field['person'])))) {
            return self::PERSON;
        }
        $validator = mb_strtolower(explode(':', trim((string) ($field['validator'] ?? '')), 2)[0]);
        if (in_array($type, self::CONTACT_WORDS, true) || in_array($validator, self::CONTACT_VALIDATORS, true)
            || array_intersect(self::tokens($name), self::CONTACT_WORDS) !== []) {
            return self::CONTACT;
        }
        return '';
    }

    /** True when one row of the search is a person: its row kind's words, or its identity column, is about a person. */
    /**
     * Whether one row of the search is a person. Every place the row kind is said is read, as older searches say it in fewer
     * of them: the setup's entity type, the request's reading (its kind), the plan's entity type ($planKind), and the
     * identity column, by its type and flags (why) and by its name ("dentist_name" names a dentist).
     */
    public function rowIsPerson(Dataset $ds, string $planKind = ''): bool
    {
        $s = $ds->sources;
        $kinds = [$s['entity_type'] ?? null, is_array($s['understanding'] ?? null) ? ($s['understanding']['kind'] ?? null) : null, $planKind];
        foreach ($kinds as $kind) {
            $kind = is_scalar($kind) ? trim((string) $kind) : '';
            if ($kind !== '' && ($this->guard->namesPerson($kind) || PersonGuard::isPersonType($kind) || $this->kindIsPeople($kind))) {
                return true;
            }
        }
        $identity = Normalizer::identityFieldName($ds->schema);
        foreach ($ds->schema as $f) {
            if (is_array($f) && $identity !== null && (string) ($f['name'] ?? '') === $identity) {
                return $this->why($f) === self::PERSON || $this->kindIsPeople($identity);
            }
        }
        return false;
    }

    /** @return list<string> lower-case tokens of a name; camelCase splits, any non letter or digit separates (as PersonGuard) */
    /** The row kind names a kind of person (person-kinds.json), as written or with each word in the singular ("dentists"). */
    private function kindIsPeople(string $kind): bool
    {
        if ($this->kinds === null) { return false; }
        // Lower case first: a brand-cased word ("YouTuber") is one word here, not two.
        $kind = mb_strtolower($kind);
        $singular = implode(' ', array_map(static fn(string $t): string => (string) preg_replace(['/ies$/u', '/(ch|sh|ss|x)es$/u', '/(?<!s)s$/u'], ['y', '$1', ''], $t), self::tokens($kind)));
        return $this->kinds->namesPerson($kind) || $this->kinds->namesPerson($singular);
    }

    private static function tokens(string $s): array
    {
        $s = (string) preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $s);
        return array_values(array_filter(preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s)) ?: [], static fn(string $t): bool => $t !== ''));
    }
}
