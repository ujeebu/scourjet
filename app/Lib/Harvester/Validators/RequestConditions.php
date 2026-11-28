<?php
namespace App\Lib\Harvester\Validators;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Field;

/**
 * The conditions a request requires of every row that are no range: a feature, an offer, a
 * service or a status each row must have ("with a <feature>", "that <does something>", "open on
 * <a day>"). The drafter marks each as a yes/no column of the schema (the parked change
 * condition_columns): `condition`, the condition in the request's words, and `expected`, the
 * answer that meets it (yes, or no for a request of rows without it). The column is required.
 * Every condition comes from the drafted schema as data: nothing here names one.
 *
 * They are treated like the request's ranges (RequestRanges):
 * - a row whose answer is unknown (no value, a value its page does not show as the entry's own, or
 *   no yes/no answer) is no result: it waits as a lead for its own page (a gap fill or a detail read);
 * - a row whose own page says it does not meet the condition is cut, reversibly, with a plain reason;
 *   a "no" only another page gives (a listing, an article) is unconfirmed: the row waits for its own page;
 * - a row whose answer meets the condition is a result: given by its own page, or by another page
 *   that shows it in the entry's own block when its own page says nothing against it.
 * The reader is told each condition and to answer it as stated, never with something near it
 * (Extract\LlmExtractor::conditionLines).
 */
final class RequestConditions
{
    /** The parked change that turns the condition columns on (app/Config/parked.json). */
    public const SWITCH = 'condition_columns';

    /** The reason code a cut or a lead made for a condition carries (notes.relevance.code). */
    public const CODE = 'request_condition';

    /** A row's standing on one condition. */
    public const MET = 'met';
    public const UNMET = 'unmet';
    public const OPEN = 'open';

    /** Why a drafted condition mark is refused when its column is no yes/no column (sources.conditions_refused). */
    public const NOT_YES_NO = 'its column is not a yes/no column: a condition is answered yes or no';

    /** The ways a page is read for the entity itself (Enrich\AttemptRecord): its own page. */
    private const OWN_VIAS = ['fill', 'detail', 'reveal'];

    /** Flags a value carries when it is not shown as its entity's own (unverified, another entry's too, its practice's, relayed). */
    private const DOUBTED = [\App\Lib\Harvester\Read\Traceability::FLAG, \App\Lib\Harvester\Attribution\Attribution::SHARED,
        \App\Lib\Harvester\Attribution\Attribution::PRACTICE, \App\Lib\Harvester\Entity\EntityKeys::RELAY_FLAG];

    /**
     * A column's mark as the drafter set it (a stored field) or as a Field carries it: the condition
     * ('' for none) and the answer that meets it (true for yes, false for no; null for none).
     *
     * @return array{condition: string, expected: ?bool}
     */
    public static function mark(mixed $field): array
    {
        if ($field instanceof Field) {
            return $field->condition !== '' && $field->expected !== null ? ['condition' => $field->condition, 'expected' => $field->expected]
                : ['condition' => '', 'expected' => null];
        }
        $f = is_array($field) ? $field : [];
        $condition = is_string($f['condition'] ?? null) ? trim((string) preg_replace('/\s+/u', ' ', $f['condition'])) : '';
        $expected = self::answer($f['expected'] ?? null);
        return $condition !== '' && $expected !== null ? ['condition' => $condition, 'expected' => $expected] : ['condition' => '', 'expected' => null];
    }

    /**
     * The schema's condition columns: marked, and typed yes/no. Whatever the parked change says.
     *
     * @param array $schema stored fields (arrays) or Field objects
     * @return array<string, array{condition: string, expected: bool}> column => its condition
     */
    public static function marked(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            $mark = self::mark($f);
            if ($name === '' || $mark['condition'] === '' || !in_array($type, ['boolean', 'bool'], true) || $role === 'identity') { continue; }
            $out[$name] = ['condition' => $mark['condition'], 'expected' => (bool) $mark['expected']];
        }
        return $out;
    }

    /**
     * The condition columns a search applies: those of marked() while the parked change is on, none
     * otherwise (a schema drafted with it on keeps its marks; with it off they do nothing).
     *
     * @param array $schema stored fields (arrays) or Field objects
     * @return array<string, array{condition: string, expected: bool}>
     */
    public static function of(array $schema): array
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH) ? self::marked($schema) : [];
    }

    /**
     * A value as a yes/no answer: a truth value, or one of the words such a value may be
     * (Read\InlineKeys::booleanValue, app/Config/field_synonyms.json); null for anything else (no
     * value, or a phrase that says neither).
     */
    public static function answer(mixed $value): ?bool
    {
        if (is_bool($value)) { return $value; }
        if (is_int($value) && in_array($value, [0, 1], true)) { return $value === 1; }
        if (!is_string($value) || trim($value) === '') { return null; }
        return \App\Lib\Harvester\Read\InlineKeys::booleanValue($value);
    }

    /**
     * An entry's condition columns its own values leave unsettled, as a page gave it (before it is
     * stored): no yes/no answer, or one its page does not show as the entry's own (a doubting flag).
     *
     * @param array<string,mixed> $fields the entry's values
     * @param array<string, list<string>> $flags field => the flags its value was read with
     * @param array<string, array{condition: string, expected: bool}> $conditions of()
     * @return list<string>
     */
    public static function unknown(array $fields, array $flags, array $conditions): array
    {
        $out = [];
        foreach ($conditions as $col => $c) {
            if (self::answer($fields[$col] ?? null) === null || array_intersect((array) ($flags[$col] ?? []), self::DOUBTED) !== []) { $out[] = (string) $col; }
        }
        return $out;
    }

    /**
     * The condition columns an entry's own answer does not meet (the opposite of what is expected),
     * whatever page gave it: such an entry is no row the search counts until its own page settles it.
     *
     * @param array<string,mixed> $fields @param array<string, array{condition: string, expected: bool}> $conditions
     * @return list<string>
     */
    public static function unmet(array $fields, array $conditions): array
    {
        $out = [];
        foreach ($conditions as $col => $c) {
            $a = self::answer($fields[$col] ?? null);
            if ($a !== null && $a !== $c['expected']) { $out[] = (string) $col; }
        }
        return $out;
    }

    /**
     * A stored row's standing on each condition, from its field sources (each value with the page
     * it was read on): MET, UNMET (its own page says it does not meet it) or OPEN (unknown, or a
     * "no" only another page gives, or its own pages disagree). A value with a doubting flag is not
     * counted. Its own page: one read for the entity itself (a gap fill, a detail read, a reveal), one
     * of its detail pages (Enrich\RowPages::detailLinks: the link a listing gave to its own page, the
     * page a lead is followed to), a page of its own website (Attribution\OwnWebsite), or the schema's
     * link to its own page.
     *
     * @param array<string, array{condition: string, expected: bool}> $conditions
     * @param array $schema stored fields (arrays) or Field objects
     * @return array<string, array{state: string, value: string, url: string, own: bool}>
     */
    public static function standing(DatasetRow $row, array $conditions, array $schema): array
    {
        [$hosts, $ownLink] = self::ownPages($row, $schema);
        // Its detail pages (the links its listings gave to its own page, its own-page link): the pages a lead is followed to and
        // a gap fill or a detail read reads for it.
        $details = array_map(static fn(string $u): string => rtrim($u, '/'), \App\Lib\Harvester\Enrich\RowPages::detailLinks($row, $schema));
        $out = [];
        foreach ($conditions as $col => $c) {
            $entries = array_values(array_filter((array) ($row->fieldSources[$col] ?? []), 'is_array'));
            if ($entries === [] && self::answer($row->fields[$col] ?? null) !== null) {
                $entries = [['value' => $row->fields[$col], 'url' => (string) ($row->source['url'] ?? '')]];
            }
            $said = ['own' => [], 'other' => []];
            $first = ['own' => [], 'other' => []];
            foreach ($entries as $e) {
                if (array_intersect((array) ($e['flags'] ?? []), self::DOUBTED) !== []) { continue; }
                $a = self::answer($e['value'] ?? null);
                if ($a === null) { continue; }
                $url = (string) ($e['url'] ?? '');
                $own = in_array((string) ($e['via'] ?? ''), self::OWN_VIAS, true) || self::onOwnPage($url, $hosts, $ownLink)
                    || ($url !== '' && in_array(rtrim($url, '/'), $details, true));
                $meets = $a === $c['expected'];
                $said[$own ? 'own' : 'other'][$meets ? 'yes' : 'no'] = true;
                $first[$own ? 'own' : 'other'][$meets ? 'yes' : 'no'] ??= ['value' => is_scalar($e['value']) ? (string) $e['value'] : ($a ? 'yes' : 'no'), 'url' => $url];
            }
            if (isset($said['own']['no']) && !isset($said['own']['yes'])) {
                $out[(string) $col] = ['state' => self::UNMET] + $first['own']['no'] + ['own' => true];
            } elseif (isset($said['own']['yes']) && !isset($said['own']['no'])) {
                $out[(string) $col] = ['state' => self::MET] + $first['own']['yes'] + ['own' => true];
            } elseif ($said['own'] === [] && isset($said['other']['yes']) && !isset($said['other']['no'])) {
                $out[(string) $col] = ['state' => self::MET] + $first['other']['yes'] + ['own' => false];
            } else {
                $any = $first['own']['no'] ?? $first['other']['no'] ?? ['value' => '', 'url' => ''];
                $out[(string) $col] = ['state' => self::OPEN] + $any + ['own' => isset($first['own']['no'])];
            }
        }
        return $out;
    }

    /** The reason a row cut for a condition its own page says it does not meet shows. */
    public static function unmetReason(string $condition): string
    {
        return 'does not meet the request: ' . $condition . ' (its own page says no)';
    }

    /** The reason a row waiting for its own page to settle a condition shows. */
    public static function awaitsReason(string $condition): string
    {
        return 'waiting for its own page: not confirmed that it meets the request: ' . $condition;
    }

    /**
     * What the pass end's condition check held back, in plain words for the search's activity ('' when
     * nothing): the rows that wait as leads for their own page, and those cut because it says no.
     *
     * @param ?array{awaiting?: int, unmet?: int} $result RelevanceCuts' conditions result
     */
    public static function notice(?array $result): string
    {
        $wait = (int) ($result['awaiting'] ?? 0);
        $cut = (int) ($result['unmet'] ?? 0);
        if ($wait === 0 && $cut === 0) { return ''; }
        $parts = [];
        if ($wait > 0) { $parts[] = $wait . ($wait === 1 ? ' row waits' : ' rows wait') . ' as ' . ($wait === 1 ? 'a lead' : 'leads') . ' until ' . ($wait === 1 ? 'its' : 'their') . ' own page confirms what the request requires of every row'; }
        if ($cut > 0) { $parts[] = $cut . ($cut === 1 ? ' row was' : ' rows were') . ' cut because ' . ($cut === 1 ? 'its' : 'their') . ' own page says ' . ($cut === 1 ? 'it doesn\'t' : 'they don\'t') . ' meet it'; }
        return ucfirst(implode('; ', $parts)) . '.';
    }

    /** True for a row waiting as a lead for its own page to settle a condition (cut here, as made here). */
    public static function awaits(DatasetRow $row): bool
    {
        $n = (array) ($row->notes['relevance'] ?? []);
        return $row->reviewState === 'cut' && ($n['code'] ?? null) === self::CODE && ($n['class'] ?? null) === 'unconfirmed'
            && !empty($n['cut']) && $row->reviewReason === ($n['reason'] ?? null);
    }

    /**
     * The hosts of the row's own website (a website column whose value is its own site) and the
     * schema's link to its own page, as the row gives them.
     *
     * @return array{0: array<string, true>, 1: string}
     */
    private static function ownPages(DatasetRow $row, array $schema): array
    {
        $id = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schema) ?? '';
        $name = is_scalar($row->fields[$id] ?? null) ? (string) $row->fields[$id] : '';
        $hosts = [];
        foreach (\App\Lib\Harvester\Entity\Normalizer::websiteFieldNames($schema) as $f) {
            $v = $row->fields[$f] ?? null;
            if (is_string($v) && trim($v) !== '' && \App\Lib\Harvester\Attribution\OwnWebsite::verdict($v, $name) === \App\Lib\Harvester\Attribution\OwnWebsite::OWN
                && ($h = self::bareHost(trim($v))) !== '') { $hosts[$h] = true; }
        }
        $link = \App\Lib\Harvester\Read\EntityLink::field($schema);
        $ownLink = $link !== null && is_string($row->fields[$link] ?? null) ? rtrim(trim($row->fields[$link]), '/') : '';
        return [$hosts, $ownLink];
    }

    /** @param array<string, true> $hosts */
    private static function onOwnPage(string $url, array $hosts, string $ownLink): bool
    {
        if ($url === '') { return false; }
        return isset($hosts[self::bareHost($url)]) || ($ownLink !== '' && rtrim($url, '/') === $ownLink);
    }

    private static function bareHost(string $u): string
    {
        $host = strtolower((string) (parse_url(preg_match('#^[a-z][a-z0-9+.-]*://#i', $u) === 1 ? $u : 'https://' . $u, PHP_URL_HOST) ?: ''));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
