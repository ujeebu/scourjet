<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

/**
 * One row of a quick first answer (ScoutAnswer): its values by column, the page it cites as showing them, and the pages it
 * cites for single values. Never a row of the search: a candidate whose page the pass reads (ScoutReads).
 */
final class ScoutRow
{
    /**
     * @param array<string, string> $values column => value, in the answer's column order
     * @param string $page the page that shows its values (its source_url; '' when it cites none)
     * @param array<string, list<string>> $valueSources column => the pages cited for that value
     */
    public function __construct(
        public readonly array $values,
        public readonly string $page,
        public readonly array $valueSources = [],
    ) {}

    /**
     * What the row is called: its first value that is text (a letter in it, no address, at most 120 characters), in column
     * order; '' when it has none. A rank or a price first is passed over for the name after it.
     */
    public function name(): string
    {
        foreach ($this->values as $v) {
            $v = trim((string) preg_replace('/\s+/u', ' ', $v));
            if ($v === '' || mb_strlen($v) > 120 || preg_match('/\p{L}/u', $v) !== 1 || self::isAddress($v)) { continue; }
            return $v;
        }
        return '';
    }

    /** True for a web address (with its scheme, or a bare host with a path or none): no name. */
    private static function isAddress(string $v): bool
    {
        return preg_match('#^(?:https?://|www\.)#i', $v) === 1 || preg_match('#^[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)*\.\p{L}{2,}(?:/\S*)?$#u', $v) === 1;
    }
}
