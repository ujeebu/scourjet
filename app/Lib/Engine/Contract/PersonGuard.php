<?php

declare(strict_types=1);

namespace App\Lib\Engine\Contract;

use App\Lib\Engine\Store\Db;

/**
 * People stay per customer (spec 6.8): the one test of whether a column or a stored key is about a person. A
 * column is when it is typed person or role, when the contract flags it (ColumnSpec::$person), or, as a backstop,
 * when its name holds a person word of db.json person_fields as whole tokens ("ceo_name", "CEO name" and "ceoName"
 * all hold "ceo"). The graph, its hard keys and the knowledge store all use it, and it fails closed: no list, no guard.
 */
final class PersonGuard
{
    public const TYPES = ['person', 'role'];

    /** @var list<list<string>> each person word as its tokens */
    private readonly array $words;

    private static ?self $default = null;

    /**
     * @param list<string> $words person words or phrases ("contact person" is the two tokens in that order)
     * @throws \LogicException when there are none: a guard with no list would let people in
     */
    public function __construct(array $words)
    {
        $list = [];
        foreach ($words as $w) {
            $t = self::tokens((string) $w);
            if ($t !== []) {
                $list[] = $t;
            }
        }
        if ($list === []) {
            throw new \LogicException('the person word list is empty: the guard would not refuse person data');
        }
        $this->words = $list;
    }

    /** The guard of db.json person_fields (read once). */
    public static function default(): self
    {
        return self::$default ??= new self(array_map('strval', (array) (Db::config()['person_fields'] ?? [])));
    }

    public function isPersonColumn(ColumnSpec $c): bool
    {
        return $c->person || self::isPersonType($c->type) || $this->namesPerson($c->name);
    }

    public static function isPersonType(string $type): bool
    {
        return in_array(mb_strtolower(trim($type)), self::TYPES, true);
    }

    /** Whether the field or key name holds a person word as whole tokens. */
    public function namesPerson(string $field): bool
    {
        $tokens = self::tokens($field);
        foreach ($this->words as $w) {
            $n = count($w);
            for ($i = 0; $i + $n <= count($tokens); $i++) {
                if (array_slice($tokens, $i, $n) === $w) {
                    return true;
                }
            }
        }
        return false;
    }

    /** @return list<string> lower-case tokens; camelCase splits, any non letter or digit separates */
    private static function tokens(string $s): array
    {
        $s = (string) preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $s);
        return array_values(array_filter(
            preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($s)) ?: [],
            static fn (string $t): bool => $t !== '',
        ));
    }
}
