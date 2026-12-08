<?php
namespace App\Test\Eval\Wins;

/**
 * What a frozen search's rows must keep showing (the wins registry's floors, test/regression/
 * wins.json), measured on the rows a replay or a golden case left (RunReplay::stableRows' shape:
 * fields, reviewState, fieldSources with their flags), independently of the engine's own rules:
 * the range, the kind and the identity are read from the registry's spec of the search, never
 * from the engine's code, so a rule that stops working cannot also stop its check.
 *
 * Metrics (each a number):
 * - rows: rows kept (not cut); leads are not rows and are counted apart (leads);
 * - cut: rows cut (reversibly, with a reason);
 * - stored: every row the search stored, kept or cut (rows + cut): what the pass wrote, the
 *   candidates it holds as leads not included;
 * - outside_range: kept rows whose value for a range the request states is known, not flagged
 *   (a flagged value is kept on purpose until its own page settles it) and outside the range;
 *   outside_range_flagged counts the flagged ones, for the report. A value the row itself marks not
 *   confirmed (its `notes.unconfirmed`, the mark the table shows on the cell) is a flagged one;
 * - marked: kept rows marked not confirmed on a value (`notes.unconfirmed`): rows in the table, never
 *   confirmed ones, the export leaving them out unless all rows are asked for;
 * - other_kind: kept rows of another kind than the entity (the spec's link pattern: a filled own-page
 *   link that is not the entity's kind of page);
 * - identity_copied: kept rows whose name only repeats another of their values (a journal as a
 *   paper's title);
 * - fill.<column>: the share of kept rows with a value in the column (0 to 1);
 * - unverified: values kept flagged unverified (report only);
 * - forbidden_kept: values a golden case says no row may keep (the spec's `forbidden`: a site's own
 *   phone given to its entries, a directory profile as an entity's website);
 * - count_as_name: kept rows a text column of which (not one named for a count) holds only a count
 *   of other entities ("9+ stores": an aggregator's summary taken for a seller);
 * - recurring_price: kept rows whose price column keeps a value the page wrote with a recurrence
 *   ("£44.50/mth", "$30.55/mo", "per month", "monthly") or in instalments ("$45.79 x 24", "24 x"),
 *   read from its field sources' page form, unless the spec says the search asks for such prices
 *   (`price_basis: recurring`, a rent, a salary).
 * - sellers_kept, buyers_cut: with the spec's `labels` ({seller: [names], buyer: [names]}, a person's labels of a search's
 *   rows by name), the kept rows labelled seller and the cut rows labelled buyer (the leads canary: a request for the
 *   buyers of what a subject offers must keep none of its sellers and cut none of its buyers).
 * Both read the words of app/Config/entity_counts.json and price_basis.json (data), with their own
 * matching here, never the engine's.
 */
final class Invariants
{
    /**
     * @param list<array<string, mixed>> $rows every row, cut ones included (RunReplay::stableRows)
     * @param list<array<string, mixed>> $schema the dataset's columns (name, type, role)
     * @param array<string, mixed> $spec the frozen search's spec in the registry (ranges, kind, fill)
     * @return array<string, int|float>
     */
    public static function measure(array $rows, array $schema, int $leads, array $spec = []): array
    {
        $columns = array_values(array_filter(array_map(static fn(array $f): string => (string) ($f['name'] ?? ''), $schema)));
        $identity = (string) ($spec['identity'] ?? self::identity($schema));
        $kept = array_values(array_filter($rows, static fn(array $r): bool => ($r['reviewState'] ?? '') !== 'cut'));
        $out = ['rows' => count($kept), 'cut' => count($rows) - count($kept), 'stored' => count($rows), 'leads' => $leads,
            'marked' => 0, 'outside_range' => 0, 'outside_range_flagged' => 0, 'other_kind' => 0, 'identity_copied' => 0, 'unverified' => 0, 'count_as_name' => 0, 'recurring_price' => 0];
        if (isset($spec['forbidden'])) { $out['forbidden_kept'] = 0; }
        if (isset($spec['labels'])) {
            $label = static fn(string $l): array => array_fill_keys(array_map(static fn($n): string => self::fold((string) $n), (array) ($spec['labels'][$l] ?? [])), true);
            [$sellers, $buyers] = [$label('seller'), $label('buyer')];
            $out['sellers_kept'] = 0;
            $out['buyers_cut'] = 0;
            foreach ($rows as $r) {
                $name = self::fold((string) (((array) ($r['fields'] ?? []))[$identity] ?? ''));
                if (($r['reviewState'] ?? '') !== 'cut' && isset($sellers[$name])) { $out['sellers_kept']++; }
                if (($r['reviewState'] ?? '') === 'cut' && isset($buyers[$name])) { $out['buyers_cut']++; }
            }
        }
        $fill = array_fill_keys((array) ($spec['fill'] ?? $columns), 0);
        foreach ($kept as $r) {
            $fields = (array) ($r['fields'] ?? []);
            foreach (array_keys($fill) as $c) {
                if (self::filled($fields[$c] ?? null)) { $fill[$c]++; }
            }
            foreach ((array) ($r['fieldSources'] ?? []) as $seen) {
                foreach ((array) $seen as $e) {
                    if (in_array('unverified', (array) ($e['flags'] ?? []), true)) { $out['unverified']++; }
                }
            }
            if (array_filter((array) ($r['notes']['unconfirmed'] ?? []), 'is_array') !== []) { $out['marked']++; }
            $outside = self::outside($r, (array) ($spec['ranges'] ?? []));
            if ($outside === 'confirmed') { $out['outside_range']++; } elseif ($outside === 'flagged') { $out['outside_range_flagged']++; }
            if (self::otherKind($fields, (array) ($spec['kind'] ?? []))) { $out['other_kind']++; }
            if ($identity !== '' && self::copiesAnother($fields, $identity)) { $out['identity_copied']++; }
            if (self::countAsName($fields, $schema)) { $out['count_as_name']++; }
            if (($spec['price_basis'] ?? '') !== 'recurring' && self::recurringPrice($r, $schema)) { $out['recurring_price']++; }
            foreach ((array) ($spec['forbidden'] ?? []) as $f) {
                $v = $fields[(string) ($f['field'] ?? '')] ?? null;
                // Written another way (+212 522..., +212522...) is the same value.
                if (is_scalar($v) && str_replace(' ', '', self::fold((string) $v)) === str_replace(' ', '', self::fold((string) ($f['value'] ?? '')))) { $out['forbidden_kept']++; }
            }
        }
        foreach ($fill as $c => $n) { $out["fill.$c"] = $kept === [] ? 0.0 : round($n / count($kept), 4); }
        return $out;
    }

    /** True when a text column not named for a count holds only "<number>[+] <plural noun of other entities>". */
    public static function countAsName(array $fields, array $schema): bool
    {
        static $nouns = null;
        $nouns ??= self::vocabulary('entity_counts', ['count_nouns']);
        static $ones = null;
        $ones ??= self::vocabulary('entity_counts', ['one']);
        if ($nouns === []) { return false; }
        $alt = implode('|', array_map(static fn(string $w): string => preg_quote($w, '/'), $nouns));
        $one = implode('|', array_map(static fn(string $w): string => preg_quote($w, '/'), $ones));
        foreach ($schema as $f) {
            $name = (string) ($f['name'] ?? '');
            if (!in_array(strtolower((string) ($f['type'] ?? 'string')), ['string', 'text'], true) || preg_match('/(^|_)(count|number|num|nb|total|qty)(_|$)/i', $name) === 1) { continue; }
            $v = $fields[$name] ?? null;
            if (!is_string($v)) { continue; }
            $v = mb_strtolower(trim($v));
            if (preg_match('/^(?:[\p{L}\']+\s+){0,3}\d[\d.,]*\s*\+?\s*(?:more\s+)?(?:' . $alt . ')\.?$/u', $v) === 1) { return true; }
            if ($one !== '' && preg_match('/^(?:[\p{L}\']+\s+){0,3}1\s*(?:' . $one . ')\.?$/u', $v) === 1) { return true; }
        }
        return false;
    }

    /** True when a price column's kept value was written on its page with a recurrence (a "/mth" or "per month" after it). */
    public static function recurringPrice(array $row, array $schema): bool
    {
        static $marks = null;
        $marks ??= self::vocabulary('price_basis', ['month', 'week', 'year', 'instalment']);
        foreach ($schema as $f) {
            if (strtolower((string) ($f['type'] ?? '')) !== 'price') { continue; }
            $name = (string) ($f['name'] ?? '');
            $v = $row['fields'][$name] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') { continue; }
            foreach ((array) ($row['fieldSources'][$name] ?? []) as $e) {
                if ((string) ($e['value'] ?? '') !== (string) $v || !is_string($e['raw'] ?? null)) { continue; }
                $raw = mb_strtolower($e['raw']);
                foreach ($marks as $m) {
                    $m = mb_strtolower($m);
                    $hit = match (true) {
                        str_starts_with($m, '/') => preg_match('#\d[^/]{0,6}/\s*' . preg_quote(substr($m, 1), '#') . '(?!\p{L})#u', $raw) === 1,
                        // A count where '#' stands: "x 24", "24 x", "en 3 fois" (an instalment).
                        str_contains($m, '#') => preg_match('/(?<![\p{L}\p{N}])' . implode('\d{1,3}', array_map(static fn(string $p): string => (string) preg_replace('/\\ /', '\s*', preg_quote($p, '/')), explode('#', $m))) . '(?![\p{L}\p{N}])/u', $raw) === 1,
                        default => preg_match('/(?<!\p{L})' . preg_quote($m, '/') . '(?!\p{L})/u', $raw) === 1,
                    };
                    if ($hit) { return true; }
                }
            }
        }
        return false;
    }

    /** @param list<string> $categories @return list<string> every language's words of these categories of app/Config/<file>.json */
    private static function vocabulary(string $file, array $categories): array
    {
        $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . "/app/Config/$file.json"), true);
        $out = [];
        foreach ($categories as $c) {
            foreach ((array) ($j['categories'][$c] ?? []) as $words) { foreach ((array) $words as $w) { if (is_string($w) && $w !== '') { $out[$w] = true; } } }
        }
        return array_keys($out);
    }

    /** The schema's first identity column (its name), else its first column. */
    public static function identity(array $schema): string
    {
        foreach ($schema as $f) {
            if (($f['role'] ?? '') === 'identity') { return (string) $f['name']; }
        }
        return (string) ($schema[0]['name'] ?? '');
    }

    private static function filled(mixed $v): bool
    {
        return $v !== null && $v !== [] && !(is_string($v) && trim($v) === '');
    }

    /**
     * Whether the row is outside one of the ranges the request states: 'confirmed' (a value known
     * and not flagged), 'flagged' (only a flagged value is outside), or null (inside, or unknown).
     *
     * @param list<array<string, mixed>> $ranges
     */
    public static function outside(array $row, array $ranges): ?string
    {
        $verdict = null;
        foreach ($ranges as $range) {
            $field = (string) ($range['field'] ?? '');
            $v = $row['fields'][$field] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') { continue; }
            if (self::inside((string) $v, $range) !== false) { continue; }
            if (!self::isFlagged($row, $field, (string) $v)) { return 'confirmed'; }
            $verdict = 'flagged';
        }
        return $verdict;
    }

    /** True inside, false outside, null when the value says nothing about the range. */
    public static function inside(string $value, array $range): ?bool
    {
        if (isset($range['years'])) {
            [$lo, $hi] = array_map('intval', (array) $range['years']);
            preg_match_all('/(?<!\d)(1[89]\d\d|2[01]\d\d)(?!\d)/', $value, $m);
            if ($m[1] === []) { return null; }
            foreach ($m[1] as $y) {
                if ((int) $y >= $lo && (int) $y <= $hi) { return true; }
            }
            return false;
        }
        if (isset($range['min']) || isset($range['max'])) {
            $n = self::number($value);
            if ($n === null) { return null; }
            return !((isset($range['min']) && $n < (float) $range['min']) || (isset($range['max']) && $n > (float) $range['max']));
        }
        if (isset($range['in'])) {
            $folded = self::fold($value);
            foreach ((array) $range['in'] as $allowed) {
                $forms = [(string) $allowed, ...array_map('strval', (array) ($range['aliases'][$allowed] ?? []))];
                foreach ($forms as $form) {
                    $f = self::fold($form);
                    if ($f !== '' && ($folded === $f || str_contains(" $folded ", " $f "))) { return true; }
                }
            }
            return false;
        }
        return null;
    }

    /** A count or an amount as a number: "2.1M", "149K", "100,000+", "1.2 million". */
    public static function number(string $value): ?float
    {
        if (!preg_match('/(\d[\d,.\s]*)\s*(k|m|b|thousand|million|billion)?\b/i', $value, $m)) { return null; }
        $digits = preg_replace('/[\s,]/', '', $m[1]) ?? '';
        if (substr_count($digits, '.') > 1) { $digits = str_replace('.', '', $digits); }
        if (!is_numeric($digits)) { return null; }
        $mult = match (strtolower($m[2] ?? '')) { 'k', 'thousand' => 1e3, 'm', 'million' => 1e6, 'b', 'billion' => 1e9, default => 1.0 };
        return (float) $digits * $mult;
    }

    /** Every recorded source of the field's current value carries a flag (unverified, shared, incomplete, ...). */
    private static function isFlagged(array $row, string $field, string $value): bool
    {
        if (is_array($row['notes']['unconfirmed'][$field] ?? null)) { return true; }
        $seen = array_values(array_filter((array) ($row['fieldSources'][$field] ?? []),
            static fn($e): bool => is_array($e) && is_scalar($e['value'] ?? null) && (string) $e['value'] === $value));
        if ($seen === []) { return false; }
        foreach ($seen as $e) {
            if ((array) ($e['flags'] ?? []) === []) { return false; }
        }
        return true;
    }

    /** A filled own-page link that is not the entity's kind of page (the spec's pattern). */
    private static function otherKind(array $fields, array $kind): bool
    {
        $field = (string) ($kind['field'] ?? '');
        $pattern = (string) ($kind['pattern'] ?? '');
        if ($field === '' || $pattern === '') { return false; }
        $v = $fields[$field] ?? null;
        if (!is_string($v) || trim($v) === '') { return false; }
        return preg_match('~' . str_replace('~', '\~', $pattern) . '~i', $v) !== 1;
    }

    /** The row's name is another of its values, written the same (a journal given as a paper's title). */
    private static function copiesAnother(array $fields, string $identity): bool
    {
        $name = is_scalar($fields[$identity] ?? null) ? self::fold((string) $fields[$identity]) : '';
        if (mb_strlen($name) < 3) { return false; }
        foreach ($fields as $k => $v) {
            if ($k === $identity || str_starts_with((string) $k, '_') || !is_scalar($v)) { continue; }
            if (self::fold((string) $v) === $name) { return true; }
        }
        return false;
    }

    /** Lower case, accents and punctuation folded to single spaces. */
    public static function fold(string $s): string
    {
        $s = mb_strtolower($s);
        if (class_exists(\Normalizer::class)) {
            $s = preg_replace('/\p{Mn}+/u', '', \Normalizer::normalize($s, \Normalizer::FORM_D) ?: $s) ?? $s;
        }
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $s) ?? '');
    }
}
