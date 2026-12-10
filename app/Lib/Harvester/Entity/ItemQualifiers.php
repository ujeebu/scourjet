<?php
namespace App\Lib\Harvester\Entity;

/**
 * The one specific item a request names (offers or listings of "the iPhone 17 Pro 256 GB, new"):
 * its name and its qualifiers as the request states them, free-form name/value pairs from the
 * drafter or the planner (model, capacity, condition...: data, no vocabulary here). Each qualifier
 * is a wanted column of the search; an offer whose confirmed qualifier is another item's is cut
 * reversibly as "a different item" (Service\RelevanceCuts), an unknown one is flagged and read on
 * the offer's own page.
 *
 * Kept in the dataset's sources (or the plan's body) as `item`: {name, qualifiers: {column: value}}.
 */
final class ItemQualifiers
{
    /** The reason code and text of a cut for another item (notes.relevance). */
    public const CODE = 'different_item';
    public const REASON = 'a different item';

    /**
     * The item as kept, from what the drafter or planner answered ({name, qualifiers: [{name, value}]}
     * or the kept form); null when the request names no specific item.
     *
     * @return ?array{name: string, qualifiers: array<string,string>}
     */
    public static function of(mixed $raw): ?array
    {
        if (!is_array($raw)) { return null; }
        $name = is_scalar($raw['name'] ?? null) ? trim((string) $raw['name']) : '';
        $out = [];
        foreach ((array) ($raw['qualifiers'] ?? []) as $k => $q) {
            [$col, $value] = is_array($q) ? [(string) ($q['name'] ?? ''), (string) ($q['value'] ?? '')] : [(string) $k, is_scalar($q) ? (string) $q : ''];
            $col = trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($col)), '_');
            if ($col !== '' && trim($value) !== '') { $out[$col] = trim($value); }
        }
        return $name === '' && $out === [] ? null : ['name' => $name, 'qualifiers' => $out];
    }

    /**
     * The item with only the qualifiers the request's own wording passes: a qualifier that would
     * cut an offer written as the request writes the item (differs() true: the request lacks a word
     * of the value, or writes it as another word) is no filter of this search, whatever added it
     * (an answer to the search's question narrows its search terms and criteria, never its cuts).
     * Null when nothing is left.
     *
     * @param ?array{name: string, qualifiers: array<string,string>} $item
     * @return ?array{name: string, qualifiers: array<string,string>}
     */
    public static function statedBy(?array $item, string $request): ?array
    {
        if ($item === null) { return null; }
        $item['qualifiers'] = array_filter($item['qualifiers'], static fn(string $v): bool => self::differs($request, $v) !== true);
        return $item['name'] === '' && $item['qualifiers'] === [] ? null : $item;
    }

    /**
     * The item without the qualifiers a range of the request already holds (the parked change fixed_columns): "Cars for around
     * 8000 nis" was drafted with a range on its price column (מחיר, at least 6,000, at most 10,000) and an item qualifier
     * "price: around 8000 NIS" too, which added a second price column ("price") and could cut a row by its words. A qualifier
     * is held by a range when the range's column is named for it or typed as it ("price" and a column typed price). The
     * qualifiers dropped come back with it, said in the plan.
     *
     * @param ?array{name: string, qualifiers: array<string,string>} $item
     * @param list<array<string,mixed>> $schema
     * @param list<array{column: string}> $constraints
     * @return array{0: ?array{name: string, qualifiers: array<string,string>}, 1: list<string>}
     */
    public static function withoutRanged(?array $item, array $schema, array $constraints): array
    {
        if ($item === null || $item['qualifiers'] === [] || $constraints === []) { return [$item, []]; }
        $types = [];
        foreach ($schema as $f) { $types[(string) ($f['name'] ?? '')] = strtolower((string) ($f['type'] ?? '')); }
        $held = [];
        foreach ($constraints as $c) {
            $col = (string) ($c['column'] ?? '');
            $held[trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower($col)), '_')] = true;
            if (($types[$col] ?? '') !== '' && ($types[$col] ?? '') !== 'string') { $held[$types[$col]] = true; }
        }
        $dropped = array_values(array_filter(array_keys($item['qualifiers']), static fn(string $q): bool => isset($held[$q])));
        $item['qualifiers'] = array_diff_key($item['qualifiers'], array_flip($dropped));
        return [$item['name'] === '' && $item['qualifiers'] === [] ? null : $item, $dropped];
    }

    /**
     * The qualifier columns the schema lacks, as stored fields (wanted, never required).
     *
     * @param ?array{name: string, qualifiers: array<string,string>} $item
     * @param list<array<string,mixed>> $schema
     * @return list<array<string,mixed>>
     */
    public static function columns(?array $item, array $schema): array
    {
        $have = array_map(static fn($f): string => strtolower((string) (is_array($f) ? ($f['name'] ?? '') : $f->name)), $schema);
        $out = [];
        foreach (array_keys($item['qualifiers'] ?? []) as $col) {
            if (!in_array($col, $have, true)) { $out[] = ['name' => $col, 'type' => 'string', 'required' => false, 'priority' => 'high', 'role' => 'value']; }
        }
        return $out;
    }

    /**
     * Whether an offer's qualifier is another item's: true when it lacks a word of the wanted value
     * ("Renewed" for "New", "512 GB" for "256 GB"), false when it is the wanted value written
     * another way, null when it holds the wanted value and more words (it may be another variant:
     * flagged, not cut).
     */
    public static function differs(string $value, string $wanted): ?bool
    {
        [$v, $w] = [self::words($value), self::words($wanted)];
        if ($v === [] || $w === []) { return null; }
        $measured = self::measure($v, $w);
        if ($measured !== null) { return $measured; }
        if (array_diff($w, $v) !== []) { return true; }
        return array_diff($v, $w) === [] ? false : null;
    }

    /**
     * Whether a row's own value of a qualifier shows it is another item, the evidence the item cut needs (Service\ItemMatch):
     * true only when the value is another value of the qualifier, false when it is the wanted value (or one of its
     * alternatives), null when its words cannot tell (flagged for its own page, never cut).
     *
     * - Alternatives ("1, 2 or 3", "Go (Golang)", "OLED / QLED"): the value is the wanted one when it is any of them, another
     *   only when it is none.
     * - A number ("3", "2027", a list or span of numbers "1, 2 or 3"): the value is compared as a number when it is one, or
     *   writes one ("Three", "2 stars"): another only when it is a number alone outside them; words that write no number
     *   ("Bib Gourmand") or another number beside other words ("Cohort 18") cannot tell.
     * - A measure ("65 inches", "256 GB"): as differs() reads it.
     * - One defining word ("OLED", "new", "remote"): a value that lacks it is another value ("Mini LED", "Renewed").
     * - A phrase of several words ("specialty tea", "free legal advice for refugees", "retrieval-augmented generation for
     *   question answering"): it describes the kind of thing the request asks for, which a value may write in any words; a
     *   value that lacks one of them (a Maps place's category "Teeladen", an archive's subject "Information Retrieval") is
     *   no evidence of another item. The row's kind and subject checks judge it (Judge\KindCheck, Judge\SubjectCheck).
     */
    public static function otherValue(string $value, string $wanted): ?bool
    {
        $alternatives = self::alternatives($wanted);
        if (count($alternatives) > 1) {
            $all = true;
            foreach ($alternatives as $a) {
                $d = self::otherValue($value, $a);
                if ($d === false) { return false; }
                if ($d !== true) { $all = false; }
            }
            return $all ? true : null;
        }
        [$v, $w] = [self::words($value), self::words($wanted)];
        if ($v === [] || $w === []) { return null; }
        if (($numbers = self::numbersOnly(self::plainWords($wanted))) !== null) { return self::otherNumber($value, self::plainWords($value), $numbers); }
        $measured = self::measure($v, $w);
        if ($measured !== null) { return $measured; }
        if (array_diff($w, $v) === []) { return array_diff($v, $w) === [] ? false : null; }
        return count($w) === 1 ? true : null;
    }

    /**
     * The alternatives a wanted value lists: its parts between commas, semicolons, slashes, bars and brackets ("1, 2 or 3":
     * "1" and "2 or 3"; "Go (Golang)": "Go" and "Golang"); the value itself when it lists none. A number's decimal comma
     * ("2,5") is no list.
     *
     * @return list<string>
     */
    private static function alternatives(string $wanted): array
    {
        $parts = preg_split('/(?<!\d),|,(?!\d)|[;\/|()\[\]]/u', $wanted) ?: [$wanted];
        $parts = array_values(array_filter(array_map('trim', $parts), static fn(string $p): bool => self::words($p) !== []));
        return $parts === [] ? [$wanted] : $parts;
    }

    /** The folded words as written, no number joined to the word after it ("2 or 3" is "2", "or", "3"). @return list<string> */
    private static function plainWords(string $s): array
    {
        return array_values(array_filter(explode(' ', IdentityTokens::fold($s)), 'strlen'));
    }

    /**
     * The numbers a wanted value is made of: one number alone ("2027"), or several joined by short words ("2 or 3", "1 to
     * 3"). Null when it writes no number, a number joined to a unit or beside one ("256gb", "256 GB", "65 inch": a measure),
     * or a word longer than a joining word ("3 stars").
     *
     * @param list<string> $w the wanted value's words (plainWords)
     * @return ?list<float>
     */
    private static function numbersOnly(array $w): ?array
    {
        $out = [];
        foreach ($w as $t) {
            if (preg_match('/^\d+(?:[.,]\d+)?$/', $t) === 1) { $out[] = (float) str_replace(',', '.', $t); continue; }
            if (preg_match('/\d/', $t) === 1 || mb_strlen($t) > 4) { return null; }
        }
        if ($out === [] || (count($out) === 1 && count($w) > 1)) { return null; }
        return $out;
    }

    /**
     * A value against wanted numbers (a list or a span: any number from the least to the most is one of them): false when it
     * writes one of them, true when it is a number alone (in digits or words: "0", "Four") outside them, null otherwise.
     *
     * @param list<string> $v the value's words
     * @param list<float> $numbers
     */
    private static function otherNumber(string $value, array $v, array $numbers): ?bool
    {
        [$least, $most] = [min($numbers), max($numbers)];
        $inside = static fn(float $n): bool => $n >= $least - 1e-9 && $n <= $most + 1e-9;
        $written = [];
        foreach ($v as $t) {
            if (preg_match('/^\d+(?:[.,]\d+)?$/', $t) === 1) { $written[] = (float) str_replace(',', '.', $t); }
        }
        foreach ($written as $n) { if ($inside($n)) { return false; } }
        // A number alone, or written in words alone ("Three"), is the qualifier's value; words beside other numbers are not.
        $alone = count($v) === count($written) ? ($written[0] ?? null) : null;
        if ($alone === null && $written === [] && count($v) <= 2) {
            $spelled = \App\Lib\Harvester\Validators\ValueCleaner::number($value);
            $alone = $spelled !== null ? (float) $spelled : null;
        }
        if ($alone === null) { return null; }
        return $inside($alone) ? false : true;
    }

    /**
     * A wanted value that is one number and its unit ("65 inches", "256 GB") compared as a number:
     * false when the value writes that number (65", "65 Inch", or a list or range of sizes that
     * holds it: a model sold in several sizes is sold in the wanted one), true when it writes only
     * other numbers in that unit or none, null when the value writes words that are not the unit
     * (it is no measure: the word comparison decides, as before) or the wanted value is no measure.
     *
     * @param list<string> $v the value's words
     * @param list<string> $w the wanted value's words
     */
    private static function measure(array $v, array $w): ?bool
    {
        $split = static function (array $words): array {
            [$nums, $rest] = [[], []];
            foreach ($words as $t) {
                if (preg_match('/^(\d+(?:[.,]\d+)?)([a-z]{0,3})$/u', $t, $m) === 1) {
                    $nums[] = (float) str_replace(',', '.', $m[1]);
                    if ($m[2] !== '') { $rest[] = $m[2]; }
                } else { $rest[] = $t; }
            }
            return [$nums, $rest];
        };
        [$wn, $wu] = $split($w);
        if (count($wn) !== 1 || count($wu) > 1) { return null; }
        [$vn, $vu] = $split($v);
        if ($vn === []) { return null; }
        // A unit word written another way (inch, inches; a joined "gb") is the unit; any other word is no measure.
        $unit = static fn(string $a): bool => $wu !== [] && (str_starts_with($a, $wu[0]) || str_starts_with($wu[0], $a)) && min(strlen($a), strlen($wu[0])) >= 2;
        foreach ($vu as $a) {
            if (!$unit($a) && !in_array($a, ['to', 'and', 'or', 'x'], true)) { return null; }
        }
        foreach ($vn as $n) { if (abs($n - $wn[0]) < 1e-9) { return false; } }
        return true;
    }

    /**
     * The condition an offer's own words name that the request does not (renewed, refurbished,
     * prepaid, carrier-locked; a used item's grade, "Excellent", "Good condition", its battery's
     * health; a phone bound to one network, "T-Mobile Only": app/Config/offer_conditions.json, any
     * language listed there): the offer is then another item than the plain product. Null when its
     * words name none, or only one the request names too ("refurbished phones"). A seller's name
     * ($name: the offer's identity) is read for the conditions only, never for a grade or a lock (a
     * shop called "The Good Guys"). Words a page runs together at a change of case ("UnlockedOpen
     * Box") are read apart too.
     */
    public static function condition(string $text, string $objective, bool $name = false): ?string
    {
        $asked = ' ' . implode(' ', self::words($objective)) . ' ';
        foreach (self::variants($text) as $words) {
            foreach (self::conditions() as $c) {
                $c = ' ' . $c . ' ';
                if (str_contains($words, $c) && !str_contains($asked, $c)) { return trim($c); }
            }
            if ($name) { continue; }
            [$phrases, $not] = self::gradesAndLocks();
            foreach ($phrases as $p) {
                foreach (self::hits($words, $p) as $hit) {
                    if (isset($not[$hit]) || str_contains($asked, ' ' . $hit . ' ')) { continue; }
                    return $hit;
                }
            }
        }
        return null;
    }

    /**
     * The conditions an offer's short text values name that the request does not (condition()), in
     * order: a value of at most four words (a condition, a grade, a seller's label), never a
     * description. [] for a plain offer ("New", or none said). The value of $identity (the
     * seller's name) is read as a name.
     *
     * @param array<string,mixed> $fields
     * @return list<string>
     */
    public static function conditionsOf(array $fields, string $objective, ?string $identity = null): array
    {
        $out = [];
        foreach ($fields as $f => $v) {
            if (!is_string($v) || trim($v) === '' || count(self::words($v)) > 4) { continue; }
            if (($c = self::condition($v, $objective, $identity !== null && (string) $f === $identity)) !== null) { $out[$c] = true; }
        }
        $out = array_keys($out);
        sort($out);
        return $out;
    }

    /** The text's folded words as one spaced run (" a b c "): as written, then with words run together at a change of case read apart. @return list<string> */
    private static function variants(string $text): array
    {
        $out = [' ' . implode(' ', self::words($text)) . ' '];
        $apart = (string) preg_replace('/(\p{Ll})(\p{Lu})/u', '$1 $2', $text);
        if ($apart !== $text) { $out[] = ' ' . implode(' ', self::words($apart)) . ' '; }
        return array_values(array_unique($out));
    }

    /** Where a phrase of grades or locks is read in a spaced run of words: the words it covers ("*": one word with a letter). @return list<string> */
    private static function hits(string $words, string $phrase): array
    {
        if (!str_contains($phrase, '*')) { return str_contains($words, ' ' . $phrase . ' ') ? [$phrase] : []; }
        $parts = array_map(static fn(string $w): string => $w === '*' ? '[^ ]*\p{L}[^ ]*' : preg_quote($w, '/'), explode(' ', $phrase));
        if (preg_match_all('/(?<= )' . implode(' ', $parts) . '(?= )/u', $words, $m) < 1) { return []; }
        return array_values(array_unique($m[0]));
    }

    /** @var array{0: list<string>, 1: array<string, true>}|null */
    private static ?array $gradesAndLocks = null;

    /** The grade and lock phrases, folded, longest first, and the phrases written after "!" that are none. @return array{0: list<string>, 1: array<string, true>} */
    private static function gradesAndLocks(): array
    {
        if (self::$gradesAndLocks === null) {
            $phrases = [];
            $not = [];
            foreach ([...\App\Lib\Harvester\Language\Vocabulary::words('offer_conditions', 'grades'), ...\App\Lib\Harvester\Language\Vocabulary::words('offer_conditions', 'locks')] as $w) {
                $w = trim((string) $w);
                $neg = str_starts_with($w, '!');
                $folded = implode(' ', array_map(static fn(string $t): string => $t === '*' ? '*' : implode(' ', self::words($t)), preg_split('/\s+/u', ltrim($w, '!')) ?: []));
                $folded = trim((string) preg_replace('/\s+/u', ' ', $folded));
                if ($folded === '') { continue; }
                if ($neg) { $not[$folded] = true; } else { $phrases[$folded] = true; }
            }
            $phrases = array_keys($phrases);
            usort($phrases, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            self::$gradesAndLocks = [$phrases, $not];
        }
        return self::$gradesAndLocks;
    }

    /**
     * True when a text writes the wanted qualifier's kind of value with another number ("512 GB"
     * in an offer's name for "256 GB"): the same unit after another number; false when it writes
     * the wanted one; null when it writes none.
     */
    public static function differsIn(string $text, string $wanted): ?bool
    {
        if (preg_match('/^(\d+(?:[.,]\d+)?)([a-z]{1,3})$/u', implode('', self::words($wanted)), $w) !== 1) { return null; }
        $found = null;
        foreach (self::words($text) as $t) {
            if (preg_match('/^(\d+(?:[.,]\d+)?)([a-z]{1,3})$/u', $t, $m) !== 1 || $m[2] !== $w[2]) { continue; }
            if ($m[1] === $w[1]) { return false; }
            $found = true;
        }
        return $found;
    }

    /**
     * The model a text names when it is another model of the item's line (CS36): the text names the
     * item's name less its last word as one run of words ("iphone 17" in the address
     * ".../apple-iphone-17-256gb-mist-blue-verizon/...") yet not every word of the name ("pro"):
     * the non-Pro model for a "Pro" request is another item. Null when the text names the whole
     * name (whatever follows it), no run of its line, or when the name cannot tell: a name of one
     * word, a line of one short word or one number, a line that is only the qualifiers' values
     * ("65 inch oled" of a "65-inch OLED TV": the item is a kind, not one model), or a missing word
     * that is a qualifier's value.
     *
     * @param array{name: string, qualifiers: array<string,string>} $item
     */
    public static function otherModel(string $text, array $item): ?string
    {
        $tokens = static fn(string $t): array => array_values(array_filter(explode(' ', IdentityTokens::fold($t)), 'strlen'));
        $name = $tokens((string) ($item['name'] ?? ''));
        if (count($name) < 2) { return null; }
        $line = array_slice($name, 0, -1);
        $values = $tokens(implode(' ', array_map('strval', (array) ($item['qualifiers'] ?? []))));
        // A word of a qualifier's value, written in another form of it ("inch" of "65 inches").
        $isValue = static function (string $w) use ($values): bool {
            foreach ($values as $v) {
                if ($v === $w || (min(mb_strlen($v), mb_strlen($w)) >= 3 && (str_starts_with($v, $w) || str_starts_with($w, $v)))) { return true; }
            }
            return false;
        };
        if (array_filter($line, static fn(string $w): bool => !$isValue($w)) === []) { return null; }
        if (count($line) === 1 && (mb_strlen($line[0]) < 4 || ctype_digit($line[0]))) { return null; }
        $words = $tokens($text);
        $missing = array_diff($name, $words);
        if ($missing === [] || array_filter($missing, $isValue) !== []) { return null; }
        for ($i = 0; $i + count($line) <= count($words); $i++) {
            if (array_slice($words, $i, count($line)) === $line) { return implode(' ', $line); }
        }
        return null;
    }

    /** A link's own words: its address's path, decoded ("/product/apple-iphone-17-256gb" is "product apple iphone 17 256gb"); '' for no link. */
    public static function linkWords(string $url): string
    {
        if (preg_match('#^https?://#i', trim($url)) !== 1) { return ''; }
        return trim((string) preg_replace('/[\/\-_.+]+/', ' ', rawurldecode((string) parse_url(trim($url), PHP_URL_PATH))));
    }

    /** A saved page's own title: its first level-one heading ("# ..."), else its HTML <title>; '' when it shows none. */
    public static function pageTitle(string $body): string
    {
        if (preg_match('/^#\s+(.+)$/m', $body, $m) === 1) { return trim($m[1]); }
        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $body, $m) === 1) { return trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5)); }
        return '';
    }

    /** @var list<string>|null */
    private static ?array $conditions = null;

    /** @return list<string> the condition phrases, folded, longest first */
    private static function conditions(): array
    {
        if (self::$conditions === null) {
            // Every language's (a page may be in any): app/Config/offer_conditions.json through Language\Vocabulary.
            $out = array_values(array_unique(array_filter(array_map(static fn($c): string => implode(' ', self::words((string) $c)), \App\Lib\Harvester\Language\Vocabulary::words('offer_conditions', 'conditions')), 'strlen')));
            usort($out, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            self::$conditions = $out;
        }
        return self::$conditions;
    }

    /** @return list<string> folded words, a number joined to the unit that follows it (256 GB is 256gb) */
    private static function words(string $s): array
    {
        $s = (string) preg_replace('/(\d)\s+([a-z]{1,3})\b/u', '$1$2', IdentityTokens::fold($s));
        return array_values(array_unique(array_filter(explode(' ', $s), 'strlen')));
    }

    /** The item in a few words for the judge: "iPhone 17 Pro (capacity 256 GB, condition new)". */
    public static function phrase(?array $item): string
    {
        if ($item === null) { return ''; }
        $q = implode(', ', array_map(static fn(string $k, string $v): string => str_replace('_', ' ', $k) . ' ' . $v, array_keys($item['qualifiers']), $item['qualifiers']));
        return trim($item['name'] . ($q !== '' ? " ($q)" : ''));
    }
}
