<?php
namespace App\Lib\Harvester\Validators;

/**
 * Whether a page shows a value as its entity's: the value, as the kind of value it is (a date in
 * any form a page writes one, a number in its written forms), within WINDOW characters of the
 * entity's name. A requested range cuts a row only on a value shown so (Service\RelevanceCuts): a
 * page's own dates (updated, published, today) away from the entity, a relative date ("in 3
 * days"), or a value the page does not give, never cut a row.
 */
final class RangeEvidence
{
    /** How far from the entity's name a value still stands in its block, in characters of page text. */
    public const WINDOW = 600;

    private const MONTHS = ['jan' => 1, 'feb' => 2, 'mar' => 3, 'apr' => 4, 'may' => 5, 'jun' => 6, 'jul' => 7, 'aug' => 8, 'sep' => 9, 'oct' => 10, 'nov' => 11, 'dec' => 12];

    /**
     * @param bool $ownPage the page is the entity's own (read for it, its name confirmed there):
     *        the whole page is its block
     * @param bool $pageDate the entity is the page (an article, a paper, a job post read on its
     *        own page) and the value is its publication date (Validators\PublicationDates): the
     *        date the page gives as published or posted is the entity's, and an updated or
     *        modified date only when the page gives no published one
     */
    public static function shown(string $type, string $value, string $entity, string $page, bool $ownPage = false, string $field = '', bool $pageDate = false): bool
    {
        $units = self::isCount($type) ? self::countedWords($field) : [];
        $text = self::text($page);
        $entity = trim($entity);
        if ($text === '' || ($entity === '' && !$ownPage)) { return false; }
        $blocks = $ownPage ? [$text] : self::blocks($text, $entity);
        if ($blocks === []) { return false; }
        $type = strtolower($type);
        if ($type === 'date') {
            $iso = self::iso($value);
            if ($iso === null) { return false; }
            foreach ($blocks as $b) {
                if (in_array($iso, self::dates($b, $pageDate), true)) { return true; }
            }
            return false;
        }
        $n = RuleValidator::number($value);
        if ($n === null) {
            foreach ($blocks as $b) { if (mb_stripos($b, trim($value)) !== false) { return true; } }
            return false;
        }
        foreach ($blocks as $b) {
            if (preg_match_all('/\d[\d.,\x{00A0}\x{202F} ]*(?:\s*(?:[kmb]|mn|bn)(?![\p{L}])|\s*(?:thousand|million|billion)\b)?/iu', $b, $m, PREG_OFFSET_CAPTURE)) {
                foreach ($m[0] as [$tok, $at]) {
                    $t = RuleValidator::number(trim($tok));
                    if ($t !== null && abs($t - $n) < 0.5 && ($units === [] || self::unitNear($b, (int) $at, strlen($tok), $units))) { return true; }
                }
            }
            // A number the page writes in words ("more than two million subscribers").
            foreach (ValueCleaner::spelledNumbers($b) as [$t, $at, $len]) {
                if (abs($t - $n) < 0.5 && ($units === [] || self::unitNear($b, $at, $len, $units))) { return true; }
            }
        }
        return false;
    }

    /** A number column can be a count (a phone number, an order number are no count). */
    public static function isCount(string $type): bool
    {
        return in_array(strtolower(trim($type)), ['number', 'integer', 'int'], true);
    }

    /** How near a count must be to the word for what it counts, in bytes of page text either side. */
    private const UNIT_REACH = 40;

    /**
     * What a count column counts: its name's words less the words that say it is a count
     * (app/Config/count_words.json): "subscriber_count" counts subscribers, "year" is no count.
     *
     * @return list<string> empty when the column is no count of a named thing
     */
    public static function countedWords(string $field): array
    {
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($field), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $count = self::countWords();
        if (array_intersect($words, $count) === []) { return []; }
        return array_values(array_filter(array_diff($words, $count), static fn(string $w): bool => mb_strlen($w) >= 3));
    }

    /** True when one of $units (or a longer form: subscriber, subscribers) is written within UNIT_REACH of the number at $at. */
    private static function unitNear(string $block, int $at, int $len, array $units): bool
    {
        $from = max(0, $at - self::UNIT_REACH);
        $near = mb_strtolower(substr($block, $from, $at - $from + $len + self::UNIT_REACH));
        foreach ($units as $u) {
            $stem = mb_strlen($u) > 4 && str_ends_with($u, 's') ? mb_substr($u, 0, -1) : $u;
            if (preg_match('/\b' . preg_quote($stem, '/') . '/u', $near) === 1) { return true; }
        }
        return false;
    }

    /** @var list<string>|null */
    private static ?array $countWords = null;

    /** @return list<string> */
    private static function countWords(): array
    {
        if (self::$countWords === null) {
            // Every language's: app/Config/count_words.json through Language\Vocabulary.
            self::$countWords = \App\Lib\Harvester\Language\Vocabulary::words('count_words', 'count');
        }
        return self::$countWords;
    }

    /**
     * The date fields whose values the page does not show as dates next to the entity's name (a
     * page's own updated or today's date, a relative date, a date of another entry): their values
     * are kept, flagged unverified. Empty when there is no page or no name to look by.
     *
     * @param array<string,mixed> $values
     * @param array<string,string> $types field => type
     * @param list<string> $pageDated the fields whose value is the publication date of an entity that is the page (shown's $pageDate)
     * @return list<string>
     */
    public static function untracedDates(array $values, array $types, string $entity, ?string $page, bool $ownPage = false, array $pageDated = []): array
    {
        if ($page === null || trim($page) === '' || (trim($entity) === '' && !$ownPage)) { return []; }
        $out = [];
        foreach ($values as $f => $v) {
            if (strtolower($types[$f] ?? '') !== 'date' || !is_scalar($v) || trim((string) $v) === '') { continue; }
            if (!self::shown('date', (string) $v, $entity, $page, $ownPage, (string) $f, in_array((string) $f, $pageDated, true))) { $out[] = (string) $f; }
        }
        return $out;
    }

    /** @var array{0: string, 1: string}|null the last page's hash and its text (a page is checked for several values in a row) */
    private static ?array $last = null;

    /** The page's text: tags out (script and attribute data kept as text), entities decoded, spaces collapsed. */
    private static function text(string $page): string
    {
        $key = md5($page);
        if (self::$last !== null && self::$last[0] === $key) { return self::$last[1]; }
        $text = self::stripped($page);
        self::$last = [$key, $text];
        return $text;
    }

    private static function stripped(string $page): string
    {
        $t = (string) preg_replace('#<style\b[^>]*>.*?</style>#is', ' ', $page);
        $t = (string) preg_replace('/<[^>]+>/', ' ', $t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** @return list<string> the text around each place the entity is named */
    private static function blocks(string $text, string $entity): array
    {
        $out = [];
        $offset = 0;
        $len = mb_strlen($entity);
        while (($at = mb_stripos($text, $entity, $offset)) !== false && count($out) < 20) {
            $start = max(0, $at - self::WINDOW);
            $out[] = mb_substr($text, $start, $at - $start + $len + self::WINDOW);
            $offset = $at + $len;
        }
        return $out;
    }

    /** The ISO day of a date value (an ISO date, or one naming its day, month and year); null when it names none. */
    private static function iso(string $v): ?string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m)) { return "{$m[1]}-{$m[2]}-{$m[3]}"; }
        $dates = self::dates($v);
        return count($dates) === 1 ? $dates[0] : null;
    }

    /**
     * The days a text gives as dates: ISO days, "15 Nov 2026", "15–19 Nov 2026", "November 24 to
     * 27, 2026", "Nov 15, 2026", and a day.month.year whose day is past 12 (never an ambiguous one).
     *
     * @return list<string>
     */
    private static function dates(string $t, bool $pageDate = false): array
    {
        // A date the page gives as its own (updated, published, listed, today) is no entity's,
        // unless the entity is the page: then its published date is the entity's, and an updated
        // one only when the page gives no published one.
        // The words are data in each language (app/Config/dates.json through Language\Vocabulary).
        $w = static fn(string $category): string => implode('|', array_map(static fn(string $x): string => preg_quote($x, '/'), \App\Lib\Harvester\Language\Vocabulary::words('dates', $category)));
        [$published, $updated, $other] = [$w('published'), $w('updated'), $w('page_other')];
        $stamp = static fn(string $words): string => '/(?:' . $words . ')(?![\p{L}\p{N}_])(?:\W|\s*by\s+[^.;|]{0,40}?\s+on\b){0,6}\s*(?:on\s+)?'
            . '(?:\d{4}-\d{2}-\d{2}[^\s",}]*|\d{1,2}\s+\p{L}+\.?,?\s+\d{4}|\p{L}+\.?\s+\d{1,2},?\s+\d{4}|\d{1,2}[.\/]\d{1,2}[.\/]\d{4})/iu';
        if (!$pageDate) {
            $t = (string) preg_replace($stamp($updated . '|' . $published . '|' . $other), ' ', $t);
        } else {
            $t = (string) preg_replace($stamp($other), ' ', $t);
            if (preg_match($stamp($published), $t) === 1) { $t = (string) preg_replace($stamp($updated), ' ', $t); }
        }
        $out = [];
        // A search not wholly in English: the dates its languages write too (Language\LocaleDates).
        if (!\App\Lib\Harvester\Language\ValueLocale::englishOnly()) { $out = \App\Lib\Harvester\Language\LocaleDates::all($t); }
        $add = static function (int $y, int $mo, int $d) use (&$out): void {
            if ($mo >= 1 && $mo <= 12 && $d >= 1 && $d <= 31 && checkdate($mo, $d, $y)) { $out[] = sprintf('%04d-%02d-%02d', $y, $mo, $d); }
        };
        $month = '(jan|feb|mar|apr|may|jun|jul|aug|sep|oct|nov|dec)[a-z]*\.?';
        preg_match_all('/(?<!\d)(\d{4})-(\d{2})-(\d{2})(?!\d)/', $t, $m, PREG_SET_ORDER);
        foreach ($m as $x) { $add((int) $x[1], (int) $x[2], (int) $x[3]); }
        preg_match_all('/\b(\d{1,2})(?:\s*(?:–|-|to)\s*(\d{1,2}))?\s+' . $month . ',?\s+(\d{4})\b/iu', $t, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $mo = self::MONTHS[strtolower($x[3])];
            $add((int) $x[4], $mo, (int) $x[1]);
            if ($x[2] !== '') { $add((int) $x[4], $mo, (int) $x[2]); }
        }
        preg_match_all('/\b' . $month . '\s+(\d{1,2})(?:\s*(?:–|-|to)\s*(\d{1,2}))?,?\s+(\d{4})\b/iu', $t, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            $mo = self::MONTHS[strtolower($x[1])];
            $add((int) $x[4], $mo, (int) $x[2]);
            if ($x[3] !== '') { $add((int) $x[4], $mo, (int) $x[3]); }
        }
        preg_match_all('#\b(\d{1,2})[./](\d{1,2})[./](\d{4})\b#', $t, $m, PREG_SET_ORDER);
        foreach ($m as $x) {
            if ((int) $x[1] > 12) { $add((int) $x[3], (int) $x[2], (int) $x[1]); }
            elseif ((int) $x[2] > 12) { $add((int) $x[3], (int) $x[1], (int) $x[2]); }
        }
        return array_values(array_unique($out));
    }
}
