<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{IdentityTokens, LocationRelevance, SchemaFields};
use App\Lib\Harvester\Validators\{RangeEvidence, RequestRanges, RuleBreaker};
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\NonSourceHosts;

/**
 * Relevance cuts at a pass boundary: the requested ranges, the one item asked for, the subject
 * the row judge found a row off (applySubject), the location, and the conditions the request
 * requires of every row (applyConditions, parked: condition_columns).
 *
 * A row is cut only for a reason that contradicts the request (Simo, 2026-12-08): a value outside a
 * requested range, outside the search's location, another kind of thing, another item. What a
 * check could not confirm is never a reason: the row stays, marked on that value (RowConfirmation),
 * and the next passes follow it to its own page (waitsForFill).
 *
 * Location relevance (LocationRelevance): each row is classified from its
 * evidence and the dataset's saved pages (never fetched). A row `out` of the search's location
 * is cut with the reason "outside <location>" and its evidence in `notes.relevance`: a mark the
 * user can clear, never a deletion. The user's marks win: a row they kept is never cut, a row
 * they cut keeps their reason, and a row they restored after it was cut here is not cut again.
 * A row cut here whose evidence later places it in the location (a phone found since) comes back.
 *
 * A host most of whose rows are `out` (MIN_HOST_ROWS rows or more) is lowered in the frontier
 * (read after the others, never blocked); a host no longer so is raised. Rows the user kept
 * count as in. The tally (per host: rows, out) is kept in the dataset's stats.relevance.
 *
 * Row writes take the row lock (Rows), the frontier write the frontier lock, the stats the
 * record lock, one after another: none is taken inside another.
 */
final class RelevanceCuts
{
    /** Why a host is lowered in the frontier (Frontier::lower). */
    public const LOWERED = 'off_target';

    /** Fewest classified rows a host needs before its share out says anything. */
    public const MIN_HOST_ROWS = 3;

    /** Share of a host's rows out of the location above which it is lowered. */
    public const HOST_OUT_SHARE = 0.5;

    /** The reason code a cut made here carries in `notes.relevance` (what an automatic restore keys on). */
    public const REASON_CODE = 'outside_location';

    /** Evidence lines kept in a row's notes. */
    private const MAX_EVIDENCE = 6;

    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly FrontierService $frontiers,
        private readonly PageCacheService $pageCaches,
        private readonly ?\App\Lib\Harvester\Judge\KindCheck $kinds = null,
    ) {}

    /**
     * The search's relevance cuts: the requested ranges first (applyRanges), then the location. $scope: the row-kind net asks each
     * row as the request qualifies it too (as kind_qualifier does), for a first look's rows judged again after the plan changed.
     *
     * @return array{location?: string, rows?: int, in?: int, out?: int, unknown?: int, cut?: list<string>, restored?: list<string>,
     *     hosts?: array<string, array{rows: int, out: int}>, lowered?: list<string>, range?: array}|null null when the search
     *     names neither a location nor a range (`range`: what applyRanges did, when the request names one)
     */
    public function apply(string $datasetId, bool $scope = false): ?array
    {
        // The search's languages read its numbers and dates (Language\ValueLocale), as its pass did.
        \App\Lib\Harvester\Language\ValueLocale::forSearch($this->records->get($datasetId)->sources);
        // Each cut is a strictness rule a replay can switch off (Strictness, bin/effect.php).
        // A row cut for a condition the request requires (parked: condition_columns) that no page says no to any more comes back
        // first, so the cuts below check it as they check every result.
        $back = \App\Lib\Harvester\Strictness::on('condition_cut') ? $this->applyConditions($datasetId, true) : null;
        $ranged = \App\Lib\Harvester\Strictness::on('range_cut') ? $this->applyRanges($datasetId) : null;
        $item = \App\Lib\Harvester\Strictness::on('item_cut') ? $this->applyItem($datasetId) : null;
        $subject = \App\Lib\Harvester\Strictness::on('topic_relevance') ? $this->applySubject($datasetId) : null;
        $location = \App\Lib\Harvester\Strictness::on('location_cut') ? $this->applyLocation($datasetId) : null;
        // The row-kind net (parked: kind_net): rows of another kind than the search's, checked all together. Before the row limit,
        // so the rows it cuts leave their places to the next rows, which it checks too.
        $kind = $this->kinds !== null && \App\Lib\Harvester\Parked::on('kind_net') && \App\Lib\Harvester\Strictness::on('entity_kind') ? $this->applyKind($datasetId, $scope) : null;
        // The rows are users or buyers of the request's subject (buyer_sources, parked): one no page names so is marked unconfirmed.
        $evidence = $this->applyEvidence($datasetId);
        // The request's conditions (parked: condition_columns), like its ranges: before the row limit, so the rows cut leave
        // their places to the next rows, and the rows marked not confirmed rank after the confirmed ones.
        $conditions = \App\Lib\Harvester\Strictness::on('condition_cut') ? $this->applyConditions($datasetId, false, $back['restored'] ?? []) : null;
        // A row whose address names several places (a brand's branches summed up) is no place: marked not confirmed (RowChecks).
        $places = PlaceLists::flag($this->rows, $this->records->get($datasetId));
        // An opening-hours column never holds a place's status at read time ("Open · Closes 9 PM").
        StatusLines::clear($this->rows, $this->records->get($datasetId));
        // Last: at most max_rows rows are results, the most complete; the others wait as leads.
        $held = \App\Lib\Harvester\Strictness::on('leads') ? $this->applyRowLimit($datasetId) : null;
        $out = $location;
        if ($held !== null) { $out = ($out ?? []) + ['row_limit' => $held]; }
        if ($conditions !== null) { $out = ($out ?? []) + ['conditions' => $conditions]; }
        if ($ranged !== null) { $out = ($out ?? []) + ['range' => $ranged]; }
        if ($item !== null) { $out = ($out ?? []) + ['item' => $item]; }
        if ($subject !== null) { $out = ($out ?? []) + ['subject' => $subject]; }
        if ($kind !== null) { $out = ($out ?? []) + ['kind' => $kind]; }
        if ($evidence !== null) { $out = ($out ?? []) + ['evidence' => $evidence]; }
        if ($places !== []) { $out = ($out ?? []) + ['several_places' => $places]; }
        return $out;
    }

    /**
     * Whether apply() runs every filter it should here: the row-kind net needs its AI check, wired only where a service has
     * an AI (a billing script's has none). Always true while the net is off.
     */
    public function canCheckKinds(): bool
    {
        return $this->kinds !== null || !(\App\Lib\Harvester\Parked::on('kind_net') && \App\Lib\Harvester\Strictness::on('entity_kind'));
    }

    /**
     * What makes a row count with the reading's choices of what a category word covers (its `scope` assumptions, the person's or
     * its guess: the planner plans with them, the other checks never see them) after it: "<criteria>; Scope: <choice>". For a
     * first look's rows judged again after the person changed one (apply with $scope).
     * @param array<string, mixed> $sources
     */
    private static function withScope(string $criteria, array $sources): string
    {
        $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($sources['understanding'] ?? null);
        $add = [];
        foreach ($a?->assumptions ?? [] as $x) {
            if (($x['about'] ?? '') === 'scope' && trim((string) ($x['chose'] ?? '')) !== '') { $add[] = trim((string) $x['label']) . ': ' . trim((string) $x['chose']); }
        }
        return implode('; ', array_filter([rtrim(trim($criteria), '.; '), ...$add], 'strlen'));
    }

    /**
     * The row-kind net (Judge\KindCheck, the parked change kind_net): the rows that are results or
     * wait over the row limit, not checked yet against the search's resolved kind, are checked all
     * together. A row whose own values show another kind is cut with the reason "another kind of
     * thing: <its kind>, not <the search's>" (code other_kind in notes.relevance, its kind and the
     * value that shows it kept), reversibly; one held over the row limit is cut so (it never comes
     * back as a result). Every verdict is noted on its row (notes.kind), so a row is checked once
     * per kind. The user's marks win: a row they kept, cut or restored is never checked nor cut.
     *
     * @return array{kind: string, checked: int, cut: list<string>, unsure: int, failed: int}|null null when the search says no kind
     */
    private function applyKind(string $datasetId, bool $scope = false): ?array
    {
        $ds = $this->records->get($datasetId);
        $resolved = \App\Lib\Harvester\Judge\KindCheck::resolved($ds->sources);
        $kind = $resolved['kind'];
        if ($kind === '') { return null; }
        \App\Lib\Harvester\Campaign\StepStarted::say('Checking that each row is what the search looks for');   // the row-kind net's AI
        $ours = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']);
        // The relation the rows were checked under (relation_direction): a row checked under another (the person answered the
        // side question otherwise) is checked again, and one cut as the subject's own kind under it comes back first.
        $relation = $resolved['relation'] ?? null;
        // Checked as the request qualifies its rows too (kind_qualifier, parked): a row checked before without it is checked again.
        $qualified = ($scope || \App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Judge\KindCheck::QUALIFIER_SWITCH)) && trim((string) $ds->objective) !== '';
        $identity = (string) \App\Lib\Harvester\Entity\Normalizer::identityFieldName($ds->schema);
        $subjectCode = \App\Lib\Harvester\Judge\KindCheck::SUBJECT_CODE;
        $restored = [];
        $todo = [];
        foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $row) {
            if ($row->reviewState === 'cut' && $row->reviewCode === null && ($row->notes['relevance']['code'] ?? null) === $subjectCode
                && (($row->notes['kind']['kind'] ?? null) !== $kind || ($row->notes['kind']['relation'] ?? null) !== $relation)) {
                $back = $this->rows->updateRow($datasetId, $row->id, static function (DatasetRow $r) use ($subjectCode): ?DatasetRow {
                    if ($r->reviewState !== 'cut' || $r->reviewCode !== null || ($r->notes['relevance']['code'] ?? null) !== $subjectCode) { return null; }
                    return $r->with(['reviewState' => 'pending', 'reviewReason' => null, 'notes' => array_diff_key($r->notes, ['relevance' => 1, 'kind' => 1])]);
                });
                if ($back === null) { continue; }
                $restored[] = $row->id;
                $row = $back;
            }
            if (($row->reviewState !== 'pending' && !self::heldOverLimit($row)) || $ours($row)) { continue; }
            // Checked against this kind before (a verdict as the request qualifies it holds the kind's too).
            if (($row->notes['kind']['kind'] ?? null) === $kind && ($row->notes['kind']['relation'] ?? null) === $relation
                && (!empty($row->notes['kind']['qualified']) || !$qualified)) { continue; }
            // The page's words naming it a user of the request's subject (buyer_sources), judged with its values; and, judged as
            // the request qualifies it (kind_qualifier), what its page says of it where it names it (a row that shows only an acronym).
            $todo[$row->id] = \App\Lib\Harvester\Discovery\BuyerSources::checkValues($row)
                + ($qualified && is_string($row->notes['entry_text'] ?? null) && $row->notes['entry_text'] !== '' ? ['listing_text' => $row->notes['entry_text']] : []);
        }
        // The subject's own kind cut apart from another kind (subject_cut), and the rows brought back by a changed relation (restored).
        $result = ['kind' => $kind, 'checked' => 0, 'cut' => [], 'unsure' => 0, 'failed' => 0]
            + ($relation !== null || $restored !== [] ? ['subject_cut' => [], 'restored' => $restored] : [])
            + ($qualified ? ['unmet' => [], 'unconfirmed' => 0] : []);
        if ($todo === []) { return $result; }
        $criteria = $scope ? self::withScope($resolved['criteria'], $ds->sources) : $resolved['criteria'];
        $verdicts = $this->kinds->check($todo, $kind, $criteria, (string) $ds->objective, $resolved['facts'], $resolved['also'], $resolved['relation'] ?? null, $scope);
        $result['failed'] = $this->kinds->failures();   // calls that got no answer: their rows are left unchecked
        // Rows the model was never asked about (the pass had spent its AI budget before its end): said at the pass end.
        if ($this->kinds->unanswered() > 0) { $result['unchecked'] = $this->kinds->unanswered(); }
        $code = \App\Lib\Harvester\Judge\KindCheck::CODE;
        foreach ($verdicts as $id => $v) {
            $result['checked']++;
            $note = ['kind' => $kind] + ($relation !== null ? ['relation' => $relation] : []) + ($qualified ? ['qualified' => true] : []) + $v;
            if (($v['class'] ?? '') === 'unmet') {
                // Its own values clearly show it is not the kind as the request qualifies it (kind_qualifier): cut, reversibly.
                $reason = \App\Lib\Harvester\Judge\KindCheck::unmetReason((string) $v['row_kind'], $kind);
                $cut = ['class' => 'out', 'cut' => true, 'code' => \App\Lib\Harvester\Judge\KindCheck::UNMET_CODE, 'reason' => $reason,
                    'row_kind' => $v['row_kind'], 'quote' => (string) ($v['qualifier_quote'] ?? $v['quote'])];
                $saved = $this->rows->updateRow($datasetId, (string) $id, static function (DatasetRow $r) use ($ours, $note, $cut, $reason): ?DatasetRow {
                    if ($ours($r) || ($r->reviewState !== 'pending' && !self::heldOverLimit($r))) { return null; }
                    return $r->with(['reviewState' => 'cut', 'reviewReason' => $reason,
                        'notes' => ['relevance' => $cut, 'kind' => $note] + array_diff_key($r->notes, [self::HELD_NOTE => 1])]);
                });
                if ($saved !== null) { $result['unmet'][] = (string) $id; }
                continue;
            }
            if ($qualified && ($v['qualifier'] ?? null) === 'unsure') {
                // Kept, marked unconfirmed: its identity's sources carry the flag the workbook explains.
                $saved = $this->rows->updateRow($datasetId, (string) $id, static fn(DatasetRow $r): DatasetRow => $r->with(['notes' => ['kind' => $note] + $r->notes,
                    'fieldSources' => self::flagIdentity($r, $identity, \App\Lib\Harvester\Judge\KindCheck::UNCONFIRMED)]));
                if ($saved !== null) { $result['unconfirmed']++; }
                if (($v['class'] ?? '') === 'unsure') { $result['unsure']++; }
                continue;
            }
            if ($v['class'] === 'subject') {
                // The request's subject itself under a relation of another kind (relation_direction): a rival among the customers.
                $reason = \App\Lib\Harvester\Judge\KindCheck::subjectReason($v['row_kind'], (string) ($resolved['relation']['word'] ?? $kind));
                $cut = ['class' => 'out', 'cut' => true, 'code' => \App\Lib\Harvester\Judge\KindCheck::SUBJECT_CODE, 'reason' => $reason, 'row_kind' => $v['row_kind'], 'quote' => $v['quote']];
                $saved = $this->rows->updateRow($datasetId, (string) $id, static function (DatasetRow $r) use ($ours, $note, $cut, $reason): ?DatasetRow {
                    if ($ours($r) || ($r->reviewState !== 'pending' && !self::heldOverLimit($r))) { return null; }
                    return $r->with(['reviewState' => 'cut', 'reviewReason' => $reason,
                        'notes' => ['relevance' => $cut, 'kind' => $note] + array_diff_key($r->notes, [self::HELD_NOTE => 1])]);
                });
                if ($saved !== null) { $result['subject_cut'][] = (string) $id; }
                continue;
            }
            if ($v['class'] !== 'other') {
                if ($v['class'] === 'unsure') { $result['unsure']++; }
                $this->rows->updateRow($datasetId, (string) $id, static fn(DatasetRow $r): DatasetRow => $r->with(['notes' => ['kind' => $note] + $r->notes]));
                continue;
            }
            $reason = \App\Lib\Harvester\Judge\KindCheck::reason($v['row_kind'], $kind);
            $cut = ['class' => 'out', 'cut' => true, 'code' => $code, 'reason' => $reason, 'row_kind' => $v['row_kind'], 'quote' => $v['quote']];
            $saved = $this->rows->updateRow($datasetId, (string) $id, static function (DatasetRow $r) use ($ours, $note, $cut, $reason): ?DatasetRow {
                // Still a result, or held over the row limit: never against a mark or another cut made here.
                if ($ours($r) || ($r->reviewState !== 'pending' && !self::heldOverLimit($r))) { return null; }
                return $r->with(['reviewState' => 'cut', 'reviewReason' => $reason,
                    'notes' => ['relevance' => $cut, 'kind' => $note] + array_diff_key($r->notes, [self::HELD_NOTE => 1])]);
            });
            if ($saved !== null) { $result['cut'][] = (string) $id; }
        }
        return $result;
    }

    /**
     * The rows are the users or buyers of the request's subject (Discovery\BuyerSources, the parked change buyer_sources): every
     * result must carry the page that names it one, quoted (notes.evidence). A result with none is kept, its identity flagged
     * NO_EVIDENCE (the workbook explains it); one that has evidence since loses the flag. Null when the change does not apply.
     *
     * @return array{subject: string, rows: int, with: int, flagged: int}|null
     */
    private function applyEvidence(string $datasetId): ?array
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Discovery\BuyerSources::SWITCH)) { return null; }
        $ds = $this->records->get($datasetId);
        $relation = \App\Lib\Harvester\Discovery\BuyerSources::relation($ds->sources);
        if ($relation === null) { return null; }
        $identity = (string) Normalizer::identityFieldName($ds->schema);
        $flag = \App\Lib\Harvester\Discovery\BuyerSources::NO_EVIDENCE;
        $flagged = static fn(DatasetRow $r): bool => in_array($flag, array_merge(...array_map(static fn($e): array => is_array($e) ? (array) ($e['flags'] ?? []) : [], array_values((array) ($r->fieldSources[$identity] ?? [])))), true);
        $out = ['subject' => (string) $relation['subject'], 'rows' => 0, 'with' => 0, 'flagged' => 0];
        foreach ($this->rows->rows($datasetId, ['stored' => true]) as $row) {
            if ($row->reviewState !== 'pending') { continue; }
            $out['rows']++;
            $has = \App\Lib\Harvester\Discovery\BuyerSources::evidence($row) !== null;
            if ($has) {
                $out['with']++;
                if ($flagged($row)) {
                    $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): DatasetRow => $r->with(['fieldSources' => self::unflagIdentity($r, $identity, $flag)]));
                }
                continue;
            }
            $out['flagged']++;
            if (!$flagged($row)) {
                $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): DatasetRow => $r->with(['fieldSources' => self::flagIdentity($r, $identity, $flag)]));
            }
        }
        return $out;
    }

    /** The row's field sources without $flag on those of its identity column. @return array<string, mixed> */
    private static function unflagIdentity(DatasetRow $r, string $identity, string $flag): array
    {
        $sources = $r->fieldSources;
        foreach ((array) ($sources[$identity] ?? []) as $i => $e) {
            if (is_array($e) && isset($e['flags'])) {
                $left = array_values(array_diff((array) $e['flags'], [$flag]));
                if ($left === []) { unset($sources[$identity][$i]['flags']); } else { $sources[$identity][$i]['flags'] = $left; }
            }
        }
        return $sources;
    }

    /**
     * What the evidence check found (buyer_sources), said: the results that carry the page naming them users of the subject,
     * and those kept unconfirmed for want of one. '' when it did not apply or there are no results.
     *
     * @param array<string, mixed>|null $evidence applyEvidence()'s result
     */
    public static function evidenceNotice(?array $evidence): string
    {
        $rows = (int) ($evidence['rows'] ?? 0);
        if ($rows === 0) { return ''; }
        $with = (int) ($evidence['with'] ?? 0);
        $flagged = (int) ($evidence['flagged'] ?? 0);
        $subject = mb_substr(trim((string) ($evidence['subject'] ?? '')), 0, 80);
        $line = $with . ' of ' . $rows . ' ' . ($rows === 1 ? 'row carries' : 'rows carry') . ' the page that names ' . ($rows === 1 ? 'it a user' : 'them users') . ' of ' . $subject . ', quoted.';
        if ($flagged > 0) {
            $line .= ' ' . $flagged . ' ' . ($flagged === 1 ? 'needs' : 'need') . ' a check: no page read names ' . ($flagged === 1 ? 'it' : 'them') . ' so; not in the results until you restore ' . ($flagged === 1 ? 'it' : 'them') . '.';
        }
        return $line;
    }

    /** Values a cut notice quotes for one column, and the characters it keeps of each. */
    private const NOTICE_VALUES = 3;
    private const NOTICE_VALUE_CHARS = 40;

    /**
     * Why the pass end cut rows for the request's ranges and its place, said in the run's Activity (the operator's search
     * 52a7da2e03f4deb1 cut every row it had read and said nothing of why): the rows cut as outside a range, by column, with the
     * range in words and their values; the rows newly marked partly confirmed, a value of theirs not confirmed (they stay in the
     * table); the rows cut as outside the search's place. Only what this pass end did; '' when it did nothing.
     *
     * @param array<string, mixed>|null $cuts apply()'s result
     */
    public static function cutNotice(?array $cuts): string
    {
        $range = (array) ($cuts['range'] ?? []);
        $by = [];
        foreach ((array) ($range['why'] ?? []) as $w) {
            if (!is_array($w) || !isset($w['class'], $w['field'])) { continue; }
            $by[(string) $w['class']][(string) $w['field']][] = trim((string) ($w['value'] ?? ''));
        }
        $quoted = static function (array $values): string {
            $values = array_values(array_unique(array_filter($values, 'strlen')));
            $shown = array_map(static fn(string $v): string => '"' . (mb_strlen($v) > self::NOTICE_VALUE_CHARS ? mb_substr($v, 0, self::NOTICE_VALUE_CHARS) . '...' : $v) . '"',
                array_slice($values, 0, self::NOTICE_VALUES));
            return implode(', ', $shown) . (count($values) > self::NOTICE_VALUES ? ' and ' . (count($values) - self::NOTICE_VALUES) . ' more' : '');
        };
        $bound = static fn(string $field): string => is_string($range['bounds'][$field] ?? null) && $range['bounds'][$field] !== '' ? ' (' . $range['bounds'][$field] . ')' : '';
        $lines = [];
        foreach ($by['out'] ?? [] as $field => $values) {
            $n = count($values);
            $lines[] = $n . ' ' . ($n === 1 ? 'row was cut: its ' : 'rows were cut: their ') . Workbook::labelInSentence((string) $field) . ' is outside the range the request names' . $bound((string) $field)
                . (($q = $quoted($values)) !== '' ? ': ' . $q : '') . '.';
        }
        foreach ($by['unconfirmed'] ?? [] as $field => $values) {
            $n = count($values);
            $lines[] = $n . ' ' . ($n === 1 ? 'row stays in the table, partly confirmed: its ' : 'rows stay in the table, partly confirmed: their ') . Workbook::labelInSentence((string) $field)
                . ' is not confirmed within the range the request names' . $bound((string) $field) . (($q = $quoted($values)) !== '' ? ': ' . $q : ': none read') . '.';
        }
        $out = count((array) ($cuts['cut'] ?? []));
        if ($out > 0 && is_string($cuts['location'] ?? null) && $cuts['location'] !== '') {
            $lines[] = $out . ' ' . ($out === 1 ? 'row was' : 'rows were') . ' cut: outside ' . $cuts['location'] . '.';
        }
        return implode(' ', $lines);
    }

    /**
     * The rows the row-kind net could not check because the pass had spent its AI budget before its end, said: '' when none.
     *
     * @param array<string, mixed>|null $kind applyKind()'s result
     */
    public static function uncheckedNotice(?array $kind): string
    {
        $n = (int) ($kind['unchecked'] ?? 0);
        if ($n <= 0) { return ''; }
        return $n . ' ' . ($n === 1 ? 'row was' : 'rows were') . ' not checked against what one row is: the pass had spent its AI budget before its end.';
    }

    /** The row's field sources with $flag on those of its identity column. @return array<string, mixed> */
    private static function flagIdentity(DatasetRow $r, string $identity, string $flag): array
    {
        $sources = $r->fieldSources;
        foreach ((array) ($sources[$identity] ?? []) as $i => $e) {
            if (is_array($e)) { $sources[$identity][$i]['flags'] = array_values(array_unique([...(array) ($e['flags'] ?? []), $flag])); }
        }
        return $sources;
    }

    /**
     * What the row-kind net cut for the request's own qualifiers (kind_qualifier), said: the rows whose own values clearly show
     * another topic, specialty or role, and those kept unconfirmed. '' when neither or the change is off.
     *
     * @param array<string, mixed>|null $kind applyKind()'s result
     */
    public static function qualifierNotice(?array $kind): string
    {
        $cut = count((array) ($kind['unmet'] ?? []));
        $unsure = (int) ($kind['unconfirmed'] ?? 0);
        $lines = [];
        if ($cut > 0) {
            $lines[] = $cut . ' ' . ($cut === 1 ? 'row was' : 'rows were') . " cut: their own values show they are not what the request asks for (another topic, specialty or role).";
        }
        if ($unsure > 0) {
            $lines[] = $unsure . ' ' . ($unsure === 1 ? 'row needs' : 'rows need') . " a check: their own values do not show they are what the request asks for; not in the results until you restore " . ($unsure === 1 ? 'it' : 'them') . '.';
        }
        return implode(' ', $lines);
    }

    /**
     * What the row-kind net did to the subject's own kind, said apart from its other cuts (relation_direction): the rows cut as
     * the subject itself under a relation of another kind, and those brought back when the relation changed. '' when neither.
     *
     * @param array<string, mixed>|null $kind applyKind()'s result
     */
    public static function subjectNotice(?array $kind): string
    {
        $cut = count((array) ($kind['subject_cut'] ?? []));
        $back = count((array) ($kind['restored'] ?? []));
        $lines = [];
        if ($cut > 0) {
            $lines[] = $cut . ' ' . ($cut === 1 ? 'row was' : 'rows were') . " cut as the request's subject itself (its own kind, not the side asked for); "
                . 'answering the side question the other way brings ' . ($cut === 1 ? 'it' : 'them') . ' back.';
        }
        if ($back > 0) {
            $lines[] = $back . ' ' . ($back === 1 ? 'row' : 'rows') . " cut as the request's subject itself came back: the side asked for changed.";
        }
        return implode(' ', $lines);
    }

    /**
     * The conditions the request requires of every row (Validators\RequestConditions, the parked
     * change condition_columns), treated like its ranges. Each row that is a result, or waits over
     * the row limit, or was cut here, is placed by its standing on every condition:
     * - one its own page says it does not meet: cut with the reason "does not meet the request:
     *   <condition> (its own page says no)" (notes.relevance class out, code request_condition);
     * - one no page settles (no answer, a "no" only another page gives, its own pages disagreeing):
     *   never cut for it (Simo, 2026-12-08). It stays, marked unconfirmed on that column
     *   (notes.unconfirmed, RowConfirmation), and joins the search's leads, so the next pass follows
     *   it to its own page (waitsForFill);
     * - every condition met: confirmed, its marks off; a row cut here comes back.
     * The user's marks win as for the other cuts: a row they kept, cut or restored is never placed
     * here; a cut made here that the user gave a reason of their own stays theirs.
     *
     * Run twice at a pass end: first ($restoreOnly) only the rows cut here that no page says no to
     * any more come back, before the other cuts, which check them as they check every result; then,
     * after the other cuts (a row of another kind or outside the place is cut so, never marked to be
     * followed to its own page), every result is placed.
     *
     * @param list<string> $restored the rows the first run brought back (reported with the second)
     * @return array{rows: int, met: int, unconfirmed: int, unmet: int, cut: list<string>, marked: list<string>, restored: list<string>, columns: array<string, array{met: int, unmet: int, open: int}>}|null null when no condition applies
     */
    private function applyConditions(string $datasetId, bool $restoreOnly = false, array $restored = []): ?array
    {
        $ds = $this->records->get($datasetId);
        $conditions = \App\Lib\Harvester\Validators\RequestConditions::of($ds->schema);
        $code = \App\Lib\Harvester\Validators\RequestConditions::CODE;
        $asMade = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']) && ($r->notes['relevance']['code'] ?? null) === $code
            && $r->reviewReason === ($r->notes['relevance']['reason'] ?? null);
        if ($conditions === []) {
            // No condition (one read before is none now): its marks come off.
            if (!$restoreOnly) { $this->clearMarks($datasetId, $code); }
            return null;
        }
        // A row this check may place: a result, a row held over the row limit, or one cut here as made here.
        $placeable = static fn(DatasetRow $r): bool => ($r->reviewState === 'pending' && empty($r->notes['relevance']['cut']))
            || self::heldOverLimit($r) || ($r->reviewState === 'cut' && $asMade($r));
        $result = ['rows' => 0, 'met' => 0, 'unconfirmed' => 0, 'unmet' => 0, 'cut' => [], 'marked' => [], 'restored' => $restored, 'columns' => []];
        /** @var array<string, DatasetRow> $marked rows newly marked, one per name: they join the leads */
        $marked = [];
        $identity = Normalizer::identityFieldName($ds->schema) ?? '';
        foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $row) {
            if (!$placeable($row) || ($restoreOnly && !($row->reviewState === 'cut' && $asMade($row)))) { continue; }
            $result['rows']++;
            $standing = \App\Lib\Harvester\Validators\RequestConditions::standing($row, $conditions, $ds->schema);
            $open = [];
            $unmet = null;
            foreach ($standing as $col => $st) {
                $result['columns'][$col][$st['state']] = ($result['columns'][$col][$st['state']] ?? 0) + 1;
                if ($st['state'] === \App\Lib\Harvester\Validators\RequestConditions::UNMET) { $unmet ??= (string) $col; }
                if ($st['state'] === \App\Lib\Harvester\Validators\RequestConditions::OPEN) {
                    $open[(string) $col] = ['value' => $st['value'], 'url' => $st['url'], 'condition' => $conditions[$col]['condition']];
                }
            }
            if ($unmet !== null) {
                if ($restoreOnly) { continue; }
                $result['unmet']++;
                $condition = $conditions[$unmet]['condition'];
                $st = $standing[$unmet];
                $reason = \App\Lib\Harvester\Validators\RequestConditions::unmetReason($condition);
                $note = ['class' => 'out', 'cut' => true, 'code' => $code, 'reason' => $reason, 'field' => $unmet, 'condition' => $condition, 'value' => $st['value'], 'url' => $st['url']];
                if ($row->reviewState === 'cut' && $asMade($row) && ($row->notes['relevance'] ?? null) === $note) { continue; }   // as it stands
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => !$placeable($r) ? null
                    : $r->with(['reviewState' => 'cut', 'reviewReason' => $reason,
                        'notes' => ['relevance' => $note] + array_diff_key(self::withMarks($r->notes, $code, []), [self::HELD_NOTE => 1])]));
                if ($saved !== null) { $result['cut'][] = $row->id; }
                continue;
            }
            $result[$open === [] ? 'met' : 'unconfirmed']++;
            $back = $row->reviewState === 'cut' && $asMade($row);
            $before = (array) ($row->notes[RowConfirmation::NOTE] ?? []);
            $was = array_filter($before, static fn($m): bool => is_array($m) && ($m['code'] ?? null) === $code);
            if (!$back && self::withMarks($row->notes, $code, $open) === $row->notes) { continue; }   // as it stands
            // No page says no (any more): a row cut here comes back, marked on what no page settles yet.
            $saved = $this->rows->updateRow($datasetId, $row->id, static function (DatasetRow $r) use ($placeable, $asMade, $code, $open): ?DatasetRow {
                if (!$placeable($r)) { return null; }
                if ($r->reviewState === 'cut' && $asMade($r)) {
                    return $r->with(['reviewState' => 'pending', 'reviewReason' => null,
                        'notes' => self::withMarks(['relevance' => ['class' => 'in', 'cut' => false, 'code' => $code]] + $r->notes, $code, $open)]);
                }
                $notes = self::withMarks($r->notes, $code, $open);
                return $notes === $r->notes ? null : $r->with(['notes' => $notes]);
            });
            if ($saved === null) { continue; }
            if ($back) { $result['restored'][] = $row->id; }
            if ($open !== [] && $was === []) {
                $result['marked'][] = $row->id;
                // One lead per name: rows of one entity that several pages named are followed as one lead.
                $marked[\App\Lib\Harvester\Campaign\LeadBook::key(is_scalar($n = $row->fields[$identity] ?? null) ? (string) $n : '')] ??= $row;
            }
        }
        if ($restoreOnly) { return $result; }
        if ($marked !== [] && \App\Lib\Harvester\Strictness::on('leads')) { $this->addLeads($datasetId, $ds->schema, $identity, array_values($marked), true); }
        $stats = ['rows' => $result['rows'], 'met' => $result['met'], 'unconfirmed' => $result['unconfirmed'], 'unmet' => $result['unmet'],
            'columns' => $result['columns'], 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['conditions' => $stats])]);
        return $result;
    }

    /**
     * A row's notes with its unconfirmed values of one check ($code: a range's or a condition's) set to $open (column =>
     * what was read and where), those of the other checks kept; the note goes when none is left.
     *
     * @param array<string, mixed> $notes @param array<string, array<string, string>> $open
     * @return array<string, mixed>
     */
    private static function withMarks(array $notes, string $code, array $open): array
    {
        $marks = array_filter((array) ($notes[RowConfirmation::NOTE] ?? []), static fn($m): bool => is_array($m) && ($m['code'] ?? null) !== $code);
        foreach ($open as $field => $m) { $marks[(string) $field] = ['code' => $code] + $m; }
        if ($marks === []) {
            unset($notes[RowConfirmation::NOTE]);
            return $notes;
        }
        return [RowConfirmation::NOTE => $marks] + $notes;
    }

    /** Every row's unconfirmed marks of one check ($code) off: the request names no range or condition of it any more. */
    private function clearMarks(string $datasetId, string $code): void
    {
        foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $row) {
            if (self::withMarks($row->notes, $code, []) === $row->notes) { continue; }
            $this->rows->updateRow($datasetId, $row->id, static function (DatasetRow $r) use ($code): ?DatasetRow {
                $notes = self::withMarks($r->notes, $code, []);
                return $notes === $r->notes ? null : $r->with(['notes' => $notes]);
            });
        }
    }

    /**
     * Rows whose confirmed value falls outside a range the request names (RequestRanges: "published in 2025 and 2026",
     * "posted in the last 30 days", "over 100,000 subscribers") are cut with that reason in plain words ("Posted date
     * more than 30 days ago (45 days ago)": RequestRanges::reason), their value kept in `notes.relevance` (code
     * outside_range). A row whose value is unknown (none, or no whole date: "4 days ago") or not shown as the entity's
     * own on a saved page is never cut for it (Simo, 2026-12-08): it stays, marked unconfirmed on that column
     * (notes.unconfirmed, RowConfirmation), and joins the search's leads, so the next pass follows it to its own page.
     * The pass end that reads its value confirmed inside takes the mark off; one that reads it outside cuts it. The
     * user's marks win as for the location; a row cut here whose value now falls inside (a fill corrected it) comes back.
     *
     * @return array{rows: int, out: int, unconfirmed: int, cut: list<string>, marked: list<string>, restored: list<string>, fields: array<string,int>,
     *     notices: list<string>, why: array<string, array{class: string, field: string, value: string}>, bounds: array<string, string>}|null null when the
     *     request names no range and none was cut or marked for one (`why`: each row this pass end cut out of a range or newly marked, its column
     *     and value; `bounds`: each range in words)
     */
    private function applyRanges(string $datasetId): ?array
    {
        $ds = $this->records->get($datasetId);
        $constraints = (array) ($ds->sources['constraints'] ?? []);
        $ranges = RequestRanges::of($ds->objective, $ds->schema, $constraints);
        $types = SchemaFields::types($ds->schema);
        $code = RequestRanges::CODE;
        $ours = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']);
        $asMade = static fn(DatasetRow $r): bool => $ours($r) && ($r->notes['relevance']['code'] ?? null) === $code
            && $r->reviewReason === ($r->notes['relevance']['reason'] ?? null);
        if ($ranges === []) {
            // The request names no range (one read before is no bound of it now: "1, 2 or 3 Michelin stars"): the rows it cut
            // come back, and its marks come off.
            $restored = [];
            foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $row) {
                if ($row->reviewState !== 'cut' || !$asMade($row)) { continue; }
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'cut' || !$asMade($r) ? null
                    : $r->with(['reviewState' => 'pending', 'reviewReason' => null, 'notes' => ['relevance' => ['class' => 'in', 'cut' => false, 'code' => $code]] + $r->notes]));
                if ($saved !== null) { $restored[] = $row->id; }
            }
            $this->clearMarks($datasetId, $code);
            if ($restored === []) { return null; }
            $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_diff_key($d->stats, ['range' => 1])]);
            return ['rows' => 0, 'out' => 0, 'unconfirmed' => 0, 'cut' => [], 'marked' => [], 'restored' => $restored, 'fields' => [], 'notices' => []];
        }
        $result = ['rows' => 0, 'out' => 0, 'unconfirmed' => 0, 'cut' => [], 'marked' => [], 'restored' => [], 'fields' => [], 'why' => [],
            'bounds' => array_map([RequestRanges::class, 'describe'], $ranges)];
        /** @var list<DatasetRow> $marked rows newly marked: they join the leads */
        $marked = [];
        $pages = $this->copies($ds);
        $identity = Normalizer::identityFieldName($ds->schema) ?? '';
        // The publication date columns: on the page that is the entity (its own link), the page's published date is theirs.
        $pageDated = \App\Lib\Harvester\Validators\PublicationDates::columns($types, $ds->objective);
        /** @var array<string, array{known:int, outside:int}> field => values known and outside its range */
        $byField = [];
        $all = $this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]);
        // A row outside the search's location is cut as outside it below (applyLocation), never marked to be followed to
        // its own page for a range: no lead is followed to a place the search does not look in.
        $where = \App\Lib\Harvester\Strictness::on('location_cut') ? LocationRelevance::forSearch(LocationRelevance::rowsPlace($ds->sources), $ds->objective, $ds->schema, $all, $this->pages($ds)) : null;
        $elsewhere = static fn(DatasetRow $r): bool => $where !== null && $where->classify($r)['class'] === LocationRelevance::OUT;
        foreach ($all as $row) {
            $result['rows']++;
            // A date written relative to its reading ("4 days ago") is read from when its value was (Validators\RelativeDate).
            $read = \App\Lib\Harvester\Validators\RelativeDate::readTimes($row);
            foreach (array_keys($ranges) as $f) {
                if (!is_scalar($row->fields[$f] ?? null) || trim((string) $row->fields[$f]) === '') { continue; }
                $byField[$f]['known'] = ($byField[$f]['known'] ?? 0) + 1;
                $byField[$f]['outside'] = ($byField[$f]['outside'] ?? 0) + (RequestRanges::outside([$f => $row->fields[$f]], [$f => $ranges[$f]], $types, $read) !== null ? 1 : 0);
            }
            // Cut here when a page showed the value outside: it stays cut while the value is outside (its page may be gone
            // from the copies since), as made, so its evidence is not looked for again.
            $asCut = $row->reviewState === 'cut' && $asMade($row);
            ['outside' => $out, 'confirmed' => $shown, 'open' => $open] = self::rangeVerdict($row, $ranges, $types, $read, $identity, $pages, $ds->schema, $pageDated, !$asCut, $constraints);
            if ($out !== null && $asCut) {
                $result['out']++;
                $result['fields'][$out['field']] = ($result['fields'][$out['field']] ?? 0) + 1;
                if ($row->reviewReason === RequestRanges::REASON) {   // cut before cuts said why: it says why
                    $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow =>
                        $r->reviewState === 'cut' && $asMade($r) && $r->reviewReason === RequestRanges::REASON ? self::said($r, $out, $ranges, $constraints, $read) : null);
                }
                continue;
            }
            if ($out !== null && !$shown) { $out = null; }
            if ($open !== []) { $result['unconfirmed']++; }
            if ($out !== null) {
                $result['out']++;
                $result['fields'][$out['field']] = ($result['fields'][$out['field']] ?? 0) + 1;
                // Never against a mark (kept, cut by the user, restored by the user) nor another cut made here.
                if ($row->reviewState !== 'pending' || $ours($row)) { continue; }
                ['reason' => $reason, 'note' => $note] = self::rangeCut($out, $ranges, $constraints, $read);
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow =>
                    $r->reviewState !== 'pending' || $ours($r) ? null
                        : $r->with(['reviewState' => 'cut', 'reviewReason' => $reason, 'notes' => ['relevance' => $note] + self::withMarks($r->notes, $code, [])]));
                if ($saved !== null) { $result['cut'][] = $row->id; $result['why'][$row->id] = ['class' => 'out'] + $out; }
                continue;
            }
            // Inside, or not confirmed: a row cut here as made comes back (its value read inside since, or no longer outside
            // as far as a page shows), marked on what is not confirmed.
            $back = $row->reviewState === 'cut' && $asMade($row);
            if (!$back && ($row->reviewState !== 'pending' || $ours($row))) { continue; }
            if ($open !== [] && $elsewhere($row)) { $open = []; }   // cut as outside the location below, never followed for a range
            if (!$back && self::withMarks($row->notes, $code, $open) === $row->notes) { continue; }   // as it stands
            $was = array_filter((array) ($row->notes[RowConfirmation::NOTE] ?? []), static fn($m): bool => is_array($m) && ($m['code'] ?? null) === $code);
            $saved = $this->rows->updateRow($datasetId, $row->id, static function (DatasetRow $r) use ($asMade, $ours, $code, $open): ?DatasetRow {
                if ($r->reviewState === 'cut' && $asMade($r)) {
                    return $r->with(['reviewState' => 'pending', 'reviewReason' => null,
                        'notes' => self::withMarks(['relevance' => ['class' => 'in', 'cut' => false, 'code' => $code]] + $r->notes, $code, $open)]);
                }
                if ($r->reviewState !== 'pending' || $ours($r)) { return null; }
                $notes = self::withMarks($r->notes, $code, $open);
                return $notes === $r->notes ? null : $r->with(['notes' => $notes]);
            });
            if ($saved === null) { continue; }
            if ($back) { $result['restored'][] = $row->id; }
            if ($open !== [] && $was === []) {
                $result['marked'][] = $row->id;
                $marked[] = $row;
                $f = (string) array_key_first($open);
                $result['why'][$row->id] = ['class' => 'unconfirmed', 'field' => $f, 'value' => (string) $open[$f]['value']];
            }
        }
        if ($marked !== [] && \App\Lib\Harvester\Strictness::on('leads')) { $this->addLeads($datasetId, $ds->schema, $identity, $marked, true); }
        // A range of the user's own request is never switched off (Validators\RuleBreaker), but when
        // almost every value read falls outside it, the search says so in plain words.
        $result['notices'] = [];
        foreach ($byField as $f => $c) {
            if ($c['known'] >= RuleBreaker::MIN && $c['outside'] >= RuleBreaker::SHARE * $c['known']) {
                $result['notices'][] = 'Almost every ' . Workbook::labelInSentence((string) $f) . ' read (' . $c['outside'] . ' of ' . $c['known'] . ') is outside the range your request names ('
                    . RuleBreaker::describe($ranges[$f]) . '): those rows are cut or marked not confirmed, the range is kept as you asked.';
            }
        }
        $stats = ['rows' => $result['rows'], 'out' => $result['out'], 'unconfirmed' => $result['unconfirmed'], 'fields' => $result['fields'], 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]
            + ($result['notices'] !== [] ? ['notices' => $result['notices']] : []);
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['range' => $stats])]);
        return $result;
    }

    /**
     * Offers of another item than the one the request names (Entity\ItemQualifiers): a row whose
     * qualifier, confirmed (a field source of it carries no doubting flag), is another value of it
     * ("Renewed" for "New", "512 GB" for "256 GB": ItemQualifiers::otherValue) is cut with the reason
     * "a different item", its value kept to show why; a row whose qualifier is unknown, unconfirmed,
     * holds more words than asked (another variant, maybe) or writes a phrase of the request otherwise
     * stays, flagged in notes.item, for its own page to settle. The user's marks win; a cut made here
     * whose value now matches comes back.
     *
     * @return array{rows: int, cut: list<string>, restored: list<string>, flagged: int}|null null when the request names no item
     */
    private function applyItem(string $datasetId): ?array
    {
        $ds = $this->records->get($datasetId);
        $item = \App\Lib\Harvester\Entity\ItemQualifiers::of($ds->sources['item'] ?? null);
        if ($item === null || $item['qualifiers'] === []) { return null; }
        $code = \App\Lib\Harvester\Entity\ItemQualifiers::CODE;
        $ours = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']);
        $asMade = static fn(DatasetRow $r): bool => $ours($r) && ($r->notes['relevance']['code'] ?? null) === $code;
        $result = ['rows' => 0, 'cut' => [], 'restored' => [], 'flagged' => 0];
        $all = $this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]);
        // The one verdict a pass's row target counts by too (ItemMatch; its place qualifiers checked as places: ItemPlaces).
        $match = ItemMatch::forDataset($ds, $all, $this->pages($ds));
        if ($match === null) { return null; }
        foreach ($all as $row) {
            $result['rows']++;
            ['other' => $other, 'open' => $open] = $match->verdict($row);
            if ($other !== null) {
                if ($row->reviewState !== 'pending' || $ours($row)) { continue; }
                $note = ['class' => 'out', 'cut' => true, 'code' => $code, 'reason' => $other['reason'] ?? \App\Lib\Harvester\Entity\ItemQualifiers::REASON] + $other;
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'pending' || $ours($r) ? null
                    : $r->with(['reviewState' => 'cut', 'reviewReason' => $note['reason'], 'notes' => ['relevance' => $note] + $r->notes]));
                if ($saved !== null) { $result['cut'][] = $row->id; }
                continue;
            }
            if ($row->reviewState === 'cut' && $asMade($row)) {
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'cut' || !$asMade($r) ? null
                    : $r->with(['reviewState' => 'pending', 'reviewReason' => null, 'notes' => array_diff_key($r->notes, ['relevance' => 1])]));
                if ($saved !== null) { $result['restored'][] = $row->id; }
            }
            $flag = $open !== [] ? ['class' => 'unconfirmed', 'fields' => $open] : null;
            if (($row->notes['item'] ?? null) !== $flag) {
                $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): DatasetRow => $r->with(['notes' => $flag !== null ? ['item' => $flag] + $r->notes : array_diff_key($r->notes, ['item' => 1])]));
            }
            if ($flag !== null) { $result['flagged']++; }
        }
        $result['collapsed'] = $this->collapseVariants($datasetId, $ds->schema, $item, $ds->objective, $match->places);
        return $result;
    }

    /**
     * One row per retailer × the item asked: offers of one seller (the primary identity) in one
     * currency and one condition (ItemQualifiers::conditionsOf: a refurbished offer and the new one
     * are two items) whose text names every word of the item and whose every qualifier is the wanted
     * value (ItemQualifiers::differs false: known and the same) are one offer, whatever else
     * their names say (a colour the request does not ask for). They merge into the lowest-priced
     * one (Rows::mergeRows: every value stays in its field sources). Rows the user marked are
     * left as they are.
     *
     * @param array{name: string, qualifiers: array<string,string>} $item
     * @param ?ItemPlaces $places the item's place qualifiers: the same place when the row is in it (ItemPlaces::check)
     * @return int rows merged away
     */
    private function collapseVariants(string $datasetId, array $schema, array $item, string $objective = '', ?ItemPlaces $places = null): int
    {
        $identity = Normalizer::identityFieldName($schema) ?? '';
        $types = SchemaFields::types($schema);
        $price = array_search('price', $types, true);
        $itemWords = array_values(array_filter(explode(' ', IdentityTokens::fold($item['name'])), 'strlen'));
        if ($identity === '' || $itemWords === []) { return 0; }
        $groups = [];
        foreach ($this->rows->rows($datasetId, ['stored' => true]) as $row) {
            if ($row->reviewState !== 'pending' || !empty($row->notes['relevance']['cut'])) { continue; }
            $seller = is_scalar($row->fields[$identity] ?? null) ? IdentityTokens::fold((string) $row->fields[$identity]) : '';
            if ($seller === '') { continue; }
            foreach ($item['qualifiers'] as $col => $wanted) {
                if ($places?->isPlace($col)) {
                    if ($places->check($row, $col)['differs'] !== false) { continue 2; }
                    continue;
                }
                if (!is_scalar($row->fields[$col] ?? null) || \App\Lib\Harvester\Entity\ItemQualifiers::differs((string) $row->fields[$col], $wanted) !== false) { continue 2; }
            }
            $text = ' ' . implode(' ', array_map(static fn($v): string => is_scalar($v) ? IdentityTokens::fold((string) $v) : '',
                array_diff_key($row->fields, [$identity => 1]))) . ' ';
            foreach ($itemWords as $w) { if (!str_contains($text, " $w ")) { continue 2; } }
            // Another model of the line ("Pro Max" for "Pro") holds a word of an item name right after the item's words: not grouped.
            if (preg_match('/ ' . preg_quote(implode(' ', $itemWords), '/') . ' (\p{L}+)/u', $text, $m) === 1 && !self::sharedWord($m[1], $item)) { continue; }
            $currency = is_scalar($row->fields['currency'] ?? null) ? IdentityTokens::fold((string) $row->fields['currency']) : '';
            // A seller's offer in another condition (refurbished, used, renewed against a new one) is another item: never one offer with it.
            $groups[$seller . '|' . $currency . '|' . implode(',', \App\Lib\Harvester\Entity\ItemQualifiers::conditionsOf($row->fields, $objective, $identity))][] = $row;
        }
        $merged = 0;
        foreach ($groups as $rows) {
            if (count($rows) < 2) { continue; }
            $amount = static fn(DatasetRow $r): float => $price !== false && is_scalar($r->fields[$price] ?? null)
                ? (\App\Lib\Harvester\Validators\RuleValidator::number((string) $r->fields[$price]) ?? INF) : INF;
            usort($rows, static fn(DatasetRow $a, DatasetRow $b): int => ($amount($a) <=> $amount($b)) ?: strcmp($a->id, $b->id));   // ids as text: some are numeric strings
            $keep = array_shift($rows);
            foreach ($rows as $r) {
                if ($this->rows->mergeRows($datasetId, $keep->id, $r->id, $outcome) !== null && $outcome === 'merged') { $merged++; }
            }
        }
        return $merged;
    }

    /** The word after the item's name is a word the item or its qualifiers say themselves (a capacity, written on). */
    private static function sharedWord(string $word, array $item): bool
    {
        $all = IdentityTokens::fold($item['name'] . ' ' . implode(' ', $item['qualifiers']));
        return preg_match('/\d/', $word) === 1 || str_contains(" $all ", " $word ");
    }

    /**
     * Rows the row judge kept on target but found off the request's subject (Judge\SubjectCheck,
     * the verdict stored with the row's source) are cut with the reason "not what was asked for",
     * the judge's quote of the row's own value and its reason kept in `notes.relevance` (code
     * off_topic). A row it was unsure of is kept and flagged in `notes.subject`. The user's marks
     * win as for the other cuts: a row they kept, cut or restored is never cut here.
     *
     * @return array{rows: int, cut: list<string>, flagged: int}|null null when no row carries a subject verdict
     */
    private function applySubject(string $datasetId): ?array
    {
        $code = \App\Lib\Harvester\Judge\SubjectCheck::CODE;
        $reason = \App\Lib\Harvester\Judge\SubjectCheck::REASON;
        $ours = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']);
        $result = ['rows' => 0, 'cut' => [], 'flagged' => 0];
        $any = false;
        foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $row) {
            $result['rows']++;
            $verdict = $row->source['subject'] ?? null;
            if (!is_array($verdict) || !in_array($verdict['class'] ?? null, ['off', 'unsure'], true)) { continue; }
            $any = true;
            $evidence = ['quote' => (string) ($verdict['quote'] ?? ''), 'why' => (string) ($verdict['reason'] ?? '')];
            if ($verdict['class'] === 'unsure') {
                $flag = ['class' => 'unsure'] + $evidence;
                if (($row->notes['subject'] ?? null) !== $flag) {
                    $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): DatasetRow => $r->with(['notes' => ['subject' => $flag] + $r->notes]));
                }
                $result['flagged']++;
                continue;
            }
            // Never against a mark (kept, cut by the user, restored by the user) nor another cut made here.
            if ($row->reviewState !== 'pending' || $ours($row)) { continue; }
            $note = ['class' => 'out', 'cut' => true, 'code' => $code, 'reason' => $reason] + $evidence;
            $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'pending' || $ours($r) ? null
                : $r->with(['reviewState' => 'cut', 'reviewReason' => $reason, 'notes' => ['relevance' => $note] + $r->notes]));
            if ($saved !== null) { $result['cut'][] = $row->id; }
        }
        return $any ? $result : null;
    }

    /** The reason a row held back over the search's row limit shows. */
    public const HELD = 'waiting as a lead: the search has its row limit of more complete rows';

    /** The row note a hold over the row limit keeps (notes.held), apart from the other cuts' notes.relevance. */
    public const HELD_NOTE = 'held';

    /**
     * True for a row that waits to be filled: held back over the row limit (applyRowLimit), or in the table with a value
     * for a requested range, or a condition the request requires, not confirmed (notes.unconfirmed: applyRanges,
     * applyConditions). The fills read it and the next pass follows it to its own page (its lead); the pass end brings a
     * held row back once it ranks among the results, and takes a mark off once its value is confirmed.
     */
    public static function waitsForFill(DatasetRow $row): bool
    {
        if (self::heldOverLimit($row)) { return true; }
        if ($row->reviewState !== 'pending') { return false; }
        foreach ((array) ($row->notes[RowConfirmation::NOTE] ?? []) as $m) {
            if (is_array($m) && in_array($m['code'] ?? null, [RequestRanges::CODE, \App\Lib\Harvester\Validators\RequestConditions::CODE], true)) { return true; }
        }
        return false;
    }

    /**
     * True for a row held back that waits (waitsForFill: over the row limit) and was stored after the row target was met on a
     * page already read (the parked keep_accepted_rows: its source
     * marked past_target, Campaign\RowFates): it waits as a lead without a fill, no page read for it while it is not a result;
     * once it ranks among the results (applyRowLimit) it is filled as any result.
     */
    public static function waitsUnfilled(DatasetRow $row): bool
    {
        return !empty($row->source[\App\Lib\Harvester\Campaign\RowFates::PAST_TARGET]) && $row->reviewState === 'cut' && self::waitsForFill($row);
    }

    /** True for a row held back over the search's row limit (applyRowLimit): cut reversibly, filled and promoted later. */
    public static function heldOverLimit(DatasetRow $row): bool
    {
        return $row->reviewState === 'cut' && $row->reviewReason === self::HELD && !empty($row->notes[self::HELD_NOTE]['cut']);
    }

    /**
     * At the pass end at most the search's max_rows rows are results: the rows the user kept, then
     * the rows the search counts (Service\KeptRows), the most complete first (most wanted columns
     * filled), of rows equally complete those confirmed on the entity's own site first
     * (KeptRows::onOwnSite), in the order they were found. The others are held: cut reversibly with the reason
     * HELD (notes.held), joined to the search's leads, not exported and not counted. A held row is
     * still filled by later passes and comes back as soon as it ranks among the max_rows (a row
     * held here, never one the user cut).
     *
     * @return array{limit: int, held: list<string>, restored: list<string>}|null null when the search has no row limit
     */
    private function applyRowLimit(string $datasetId): ?array
    {
        $ds = $this->records->get($datasetId);
        $cap = (int) (\App\Lib\Harvester\Domain\SearchState::rowLimitOf($ds->search, $ds->budget) ?? 0);   // 0: none, or lifted
        if ($cap <= 0) { return null; }
        $wanted = KeptRows::wanted($ds->schema);
        $userKept = 0;
        $pool = [];
        foreach ($this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $i => $row) {
            if ($row->reviewState === 'kept') { $userKept++; continue; }
            if ($row->reviewState !== 'pending' && !self::heldOverLimit($row)) { continue; }
            $filled = 0;
            foreach ($wanted as $f) { $v = $row->fields[$f] ?? null; if ($v !== null && $v !== '' && $v !== []) { $filled++; } }
            $counts = KeptRows::confirmed($row->with(['reviewState' => 'pending']), $ds->schema);
            // Of rows equally complete, one confirmed on the entity's own site first: a row whose every source is a
            // third party's (a listing, a document, a reseller) is the first held. A row read on its own site had its
            // wanted columns tried by that read: it ranks with the rows a fill tried (it is never one a fill reads again).
            $own = KeptRows::onOwnSite($row, $ds->schema);
            $tried = $counts || ($own && $filled === 0 && KeptRows::confirmed($row->with(['reviewState' => 'pending', 'fields' => []]), []));
            $pool[] = [$tried ? 0 : 1, -$filled, $own ? 0 : 1, $i, $row];
        }
        $result = ['limit' => $cap, 'held' => [], 'restored' => []];
        if ($pool === []) { return $result; }
        usort($pool, static fn(array $a, array $b): int => array_slice($a, 0, 4) <=> array_slice($b, 0, 4));
        $room = max(0, $cap - $userKept);
        $hold = [];
        foreach ($pool as $n => [, , , , $row]) {
            if ($n < $room) {
                if (!self::heldOverLimit($row)) { continue; }
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => !self::heldOverLimit($r) ? null
                    : $r->with(['reviewState' => 'pending', 'reviewReason' => null, 'notes' => array_diff_key($r->notes, [self::HELD_NOTE => true])]));
                if ($saved !== null) { $result['restored'][] = $row->id; }
                continue;
            }
            if (self::heldOverLimit($row)) { continue; }
            $note = ['cut' => true, 'reason' => self::HELD, 'limit' => $cap, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
            $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow => $r->reviewState !== 'pending' ? null
                : $r->with(['reviewState' => 'cut', 'reviewReason' => self::HELD, 'notes' => [self::HELD_NOTE => $note] + $r->notes]));
            if ($saved !== null) { $result['held'][] = $row->id; $hold[] = $row; }
        }
        if ($hold !== []) { $this->addLeads($datasetId, $ds->schema, Normalizer::identityFieldName($ds->schema) ?? '', $hold); }
        return $result;
    }

    /**
     * Rows held over the row limit, or marked with a value not confirmed, join the search's leads (stats.leads,
     * Campaign\LeadBook): the next pass follows each to its own page (its link), which settles the value. A marked row
     * is in the table already ($inTable: its lead says so, `in_table`, and the leads notice never names it a lead that is no row).
     *
     * @param list<DatasetRow> $rows
     */
    private function addLeads(string $datasetId, array $schema, string $identity, array $rows, bool $inTable = false): void
    {
        $link = \App\Lib\Harvester\Read\EntityLink::field($schema);
        $add = [];
        foreach ($rows as $r) {
            $name = is_scalar($r->fields[$identity] ?? null) ? trim((string) $r->fields[$identity]) : '';
            if ($name === '') { continue; }
            $url = (string) ($r->source['url'] ?? '');
            $own = $link !== null && is_scalar($r->fields[$link] ?? null) ? trim((string) $r->fields[$link]) : '';
            $add[] = ['name' => $name, 'host' => strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')), 'url' => $url, 'link' => $own,
                'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'corroborates' => false, 'row' => ['data' => $r->fields, 'provenance' => ['url' => $url], 'score' => 0.0, 'missing' => []]]
                + ($inTable ? ['in_table' => true] : []);
        }
        if ($add === []) { return; }
        $this->records->patch($datasetId, static function (Dataset $d) use ($add): array {
            $leads = (array) ($d->stats['leads'] ?? []);
            $items = array_values((array) ($leads['items'] ?? []));
            $known = array_flip(array_map(static fn($l): string => \App\Lib\Harvester\Campaign\LeadBook::key((string) ($l['name'] ?? '')), $items));
            foreach ($add as $l) {
                if (!isset($known[\App\Lib\Harvester\Campaign\LeadBook::key($l['name'])])) { $items[] = $l; }
            }
            $items = array_slice($items, -\App\Lib\Harvester\Campaign\LeadBook::MAX);
            return ['stats' => array_replace($d->stats, ['leads' => ['items' => $items, 'count' => count($items), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]])];
        });
    }

    /** True when a field source of $field gave $value without a doubting flag (shown as the entry's own). */
    private static function sourced(DatasetRow $row, string $field, string $value): bool
    {
        return ItemMatch::sourced($row, $field, $value);
    }

    /**
     * One row's standing on the request's ranges, as the pass end judges it (applyRanges) and a read judges it again
     * (rechecked): `outside`, the first value outside a range (null: none); `confirmed`, whether that value is the
     * entity's own (a provider's record of it, or a saved page that shows it: confirmed()); `open`, the columns not
     * confirmed, each with what was read (a value unknown: none, or no whole date; or the value outside, not confirmed).
     * A value inside a range needs no more than that: whatever source gave it, a provider's record included, it is
     * confirmed, as a value outside on that same record is cut. $evidence false: the evidence of a value outside is not
     * looked for (`confirmed` true, nothing open).
     *
     * @param array<string, int> $read when each value was read (RelativeDate::readTimes)
     * @return array{outside: ?array{field: string, value: string}, confirmed: bool, open: array<string, array{value: string, url: string}>}
     */
    private static function rangeVerdict(DatasetRow $row, array $ranges, array $types, array $read, string $identity, ?callable $pages, array $schema, array $pageDated, bool $evidence = true, array $constraints = []): array
    {
        $out = RequestRanges::outside($row->fields, $ranges, $types, $read);
        if ($out === null) {
            $open = [];
            foreach (RequestRanges::unknown($row->fields, $ranges, is_scalar($row->fields[$identity] ?? null) ? (string) $row->fields[$identity] : '', $read) as $f) {
                $open[$f] = ['value' => is_scalar($row->fields[$f] ?? null) ? trim((string) $row->fields[$f]) : '', 'url' => ''];
            }
            return ['outside' => null, 'confirmed' => false, 'open' => $open];
        }
        // A filter never amplifies a value it can't confirm: outside, but not shown as the entity's own, it is open.
        $shown = !$evidence || self::confirmed($row, $out, $types[$out['field']] ?? 'string', $identity, $pages, $schema, $pageDated);
        // Outside as read, but not shown where a cut needs it: kept, its mark says what it looks like ("Posted more than 30 days
        // ago (34 days ago)"), never a bare "not confirmed" for a value plainly outside (RowConfirmation::valueText).
        $looks = RequestRanges::reason($out['field'], $ranges[$out['field']], $out['value'], $constraints, $read[$out['field']] ?? null);
        return ['outside' => $out, 'confirmed' => $shown, 'open' => $shown ? [] : [$out['field'] => ['value' => $out['value'], 'url' => '', 'looks' => $looks]]];
    }

    /**
     * The cut of a value confirmed outside a range: its reason in plain words (RequestRanges::reason) and its note.
     *
     * @param array{field: string, value: string} $out @param array<string, int> $read
     * @return array{reason: string, note: array<string, mixed>}
     */
    private static function rangeCut(array $out, array $ranges, array $constraints, array $read): array
    {
        $reason = RequestRanges::reason($out['field'], $ranges[$out['field']], $out['value'], $constraints, $read[$out['field']] ?? null);
        return ['reason' => $reason, 'note' => ['class' => 'out', 'cut' => true, 'code' => RequestRanges::CODE, 'reason' => $reason] + $out];
    }

    /**
     * Stored rows as the request's ranges judge them now, for every reader of a search's rows (Rows::rows, RunService::row,
     * the dataset's row stats): the table, its counts and views, the export, the API and a share link. Nothing is saved:
     * the next pass end judges and stores the same (applyRanges, one verdict: rangeVerdict).
     *
     * A row marked not confirmed for a range (notes.unconfirmed, code outside_range: marked by a pass end, or cut "waiting
     * for its own page" before 2026-12-08 and read as marked: DatasetRow::fromArray) is judged again, as the last pass end
     * did, on its date (the run date of `stats.range.at`): a value read relative to its reading ("4 days ago", read on
     * 2026-12-06) now counts from then (release 158). A value inside every range takes its mark off (Confirmed); one
     * outside that a provider's record gives (Google Jobs, Maps, a data API: the entity's own) is cut as the pass end cuts
     * it, with its reason; one still unknown, or outside on a page no saved copy is looked at for here, stays marked.
     * A row the engine cut for a range comes back when its value is no longer outside, marked on what is not confirmed;
     * cut before cuts said why ("outside the requested range"), it says why. The person's marks are never touched: only
     * rows the engine left pending, or cut, are.
     *
     * @param list<DatasetRow> $rows
     * @return list<DatasetRow>
     */
    public static function rechecked(Dataset $ds, array $rows): array
    {
        if (!self::needsRecheck($rows)) { return $rows; }
        return \App\Lib\Harvester\Validators\RunDate::on(self::judgedOn($ds), static function () use ($ds, $rows): array {
            $code = RequestRanges::CODE;
            $constraints = (array) ($ds->sources['constraints'] ?? []);
            $ranges = RequestRanges::of($ds->objective, $ds->schema, $constraints);
            $types = SchemaFields::types($ds->schema);
            $identity = Normalizer::identityFieldName($ds->schema) ?? '';
            $pageDated = \App\Lib\Harvester\Validators\PublicationDates::columns($types, $ds->objective);
            foreach ($rows as $i => $row) {
                $cut = self::rangeCutAsMade($row);
                if (!$cut && !self::rangeMarked($row)) { continue; }
                $read = \App\Lib\Harvester\Validators\RelativeDate::readTimes($row);
                ['outside' => $out, 'confirmed' => $shown, 'open' => $open] = $ranges === [] ? ['outside' => null, 'confirmed' => false, 'open' => []]
                    : self::rangeVerdict($row, $ranges, $types, $read, $identity, null, $ds->schema, $pageDated, !$cut, $constraints);
                if ($cut) {
                    if ($out === null) {
                        $rows[$i] = $row->with(['reviewState' => 'pending', 'reviewReason' => null,
                            'notes' => self::withMarks(['relevance' => ['class' => 'in', 'cut' => false, 'code' => $code]] + $row->notes, $code, $open)]);
                    } elseif ($row->reviewReason === RequestRanges::REASON) {
                        $rows[$i] = self::said($row, $out, $ranges, $constraints, $read);
                    }
                    continue;
                }
                if ($out !== null && $shown) {
                    ['reason' => $reason, 'note' => $note] = self::rangeCut($out, $ranges, $constraints, $read);
                    $rows[$i] = $row->with(['reviewState' => 'cut', 'reviewReason' => $reason, 'notes' => ['relevance' => $note] + self::withMarks($row->notes, $code, [])]);
                    continue;
                }
                // What it was marked with stays as said (the page it was read on); a column newly open is marked as a pass end marks it.
                // What the value looks like against the range ('looks') is today's verdict's, never a stored one.
                $had = (array) ($row->notes[RowConfirmation::NOTE] ?? []);
                foreach ($open as $f => $m) {
                    if (is_array($had[$f] ?? null) && ($had[$f]['code'] ?? null) === $code) {
                        $open[$f] = array_diff_key($had[$f], ['code' => 1, 'looks' => 1]) + $m;
                    }
                }
                $notes = self::withMarks($row->notes, $code, $open);
                if ($notes !== $row->notes) { $rows[$i] = $row->with(['notes' => $notes]); }
            }
            return $rows;
        });
    }

    /**
     * A range cut made before cuts said why ("outside the requested range"), its reason said: the value outside, in plain
     * words (rangeCut), its note's other keys kept. @param array{field: string, value: string} $out @param array<string, int> $read
     */
    private static function said(DatasetRow $row, array $out, array $ranges, array $constraints, array $read): DatasetRow
    {
        ['reason' => $reason, 'note' => $note] = self::rangeCut($out, $ranges, $constraints, $read);
        return $row->with(['reviewReason' => $reason, 'notes' => ['relevance' => $note + (array) ($row->notes['relevance'] ?? [])] + $row->notes]);
    }

    /**
     * What rechecked() depends on besides the rows (a stored count's key part): the request, its columns, its constraints
     * and the date its last pass end judged on.
     */
    public static function recheckKey(Dataset $ds): string
    {
        return substr(md5((string) json_encode([$ds->objective, $ds->schema, $ds->sources['constraints'] ?? null, self::judgedOn($ds)])), 0, 10);
    }

    /** Whether any of $rows is one rechecked() judges again: a range mark on a row the engine left pending, or a range cut the engine made. */
    public static function needsRecheck(array $rows): bool
    {
        foreach ($rows as $r) {
            if ($r instanceof DatasetRow && (self::rangeMarked($r) || self::rangeCutAsMade($r))) { return true; }
        }
        return false;
    }

    /** A row the engine left pending with a value marked not confirmed for a range. */
    private static function rangeMarked(DatasetRow $r): bool
    {
        if ($r->reviewState !== 'pending' || !empty($r->notes['relevance']['cut'])) { return false; }
        foreach ((array) ($r->notes[RowConfirmation::NOTE] ?? []) as $m) {
            if (is_array($m) && ($m['code'] ?? null) === RequestRanges::CODE) { return true; }
        }
        return false;
    }

    /** A row the engine cut for a range, as it made the cut (applyRanges' "as made": its reason the cut's own, no person's). */
    private static function rangeCutAsMade(DatasetRow $r): bool
    {
        $n = $r->notes['relevance'] ?? null;
        return $r->reviewState === 'cut' && is_array($n) && !empty($n['cut']) && ($n['code'] ?? null) === RequestRanges::CODE
            && $r->reviewReason === ($n['reason'] ?? null);
    }

    /** The run date the search's last pass end judged its ranges on (stats.range.at), null when none did: today's. */
    private static function judgedOn(Dataset $ds): ?string
    {
        $at = $ds->stats['range']['at'] ?? null;
        $t = is_string($at) ? strtotime($at, Clock::now()) : false;
        return $t !== false ? gmdate('Y-m-d', $t) : null;
    }

    /** Flags a value carries when it is not shown as its entity's own (ItemMatch::DOUBTED). */
    private const DOUBTED = ItemMatch::DOUBTED;

    /**
     * True when the value a range cuts on is the entity's beyond doubt: one of its field sources
     * carries no doubting flag and either is a provider's record of the entity itself (a Jobs posting,
     * a Maps place, a data API's record: Engine\Evidence\EvidenceGate::recordKind; the value is the
     * record's own, "45 days ago" on the posting) or its page, as saved, shows it as that kind of value
     * next to the entity's name (Validators\RangeEvidence). Otherwise it is not confirmed: the row stays
     * in the table marked, never cut on it (RowConfirmation).
     *
     * @param array{field: string, value: string} $out
     * @param ?callable(string): list<string> $pages every saved copy of a page
     * @param list<string> $pageDated the publication date columns (Validators\PublicationDates): read on a
     *        page that is the entity (one of its own links, read for it), the page's published date is theirs
     */
    private static function confirmed(DatasetRow $row, array $out, string $type, string $identity, ?callable $pages, array $schema = [], array $pageDated = []): bool
    {
        $name = is_scalar($row->fields[$identity] ?? null) ? trim((string) $row->fields[$identity]) : '';
        $sources = (array) ($row->fieldSources[$out['field']] ?? []);
        if ($sources === []) { $sources = [['url' => (string) ($row->source['url'] ?? '')] + (is_array($row->source) ? array_intersect_key($row->source, ['record' => 1]) : [])]; }
        foreach ($sources as $src) {
            if (is_array($src) && \App\Lib\Engine\Evidence\EvidenceGate::recordKind($src) !== '' && array_intersect(self::DOUBTED, (array) ($src['flags'] ?? [])) === []
                && (string) ($src['value'] ?? $out['value']) === (string) $out['value']) { return true; }
        }
        if ($pages === null || $name === '') { return false; }
        foreach ($sources as $src) {
            if (!is_array($src) || array_intersect(self::DOUBTED, (array) ($src['flags'] ?? [])) !== []) { continue; }
            $url = (string) ($src['url'] ?? $row->source['url'] ?? '');
            // A page read for the entity itself (a detail read or a fill: its name confirmed there) is its block whole.
            $own = in_array((string) ($src['via'] ?? ''), ['fill', 'detail'], true);
            $isPage = $own && in_array($out['field'], $pageDated, true)
                && in_array(rtrim($url, '/'), array_map(static fn(string $u): string => rtrim($u, '/'), \App\Lib\Harvester\Enrich\RowPages::detailLinks($row, $schema)), true);
            foreach ($url !== '' ? $pages($url) : [] as $page) {
                if (RangeEvidence::shown($type, $out['value'], $name, $page, $own, $out['field'], $isPage)) { return true; }
            }
        }
        return false;
    }

    /** The location cuts (see the class comment); null when the search names no location. */
    private function applyLocation(string $datasetId): ?array
    {
        $ds = $this->records->get($datasetId);
        $rows = $this->rows->rows($datasetId, ['includeCut' => true, 'stored' => true]);
        $relevance = LocationRelevance::forSearch(LocationRelevance::rowsPlace($ds->sources), $ds->objective, $ds->schema, $rows, $this->pages($ds));
        if ($relevance === null) { return null; }
        $reason = 'outside ' . $relevance->label();

        $tally = ['in' => 0, 'out' => 0, 'unknown' => 0];
        $cut = [];
        $restored = [];
        $hosts = [];
        foreach ($rows as $row) {
            $c = $relevance->classify($row);
            $tally[$c['class']]++;
            $host = self::hostOf($row);
            if ($host !== '') {
                $hosts[$host]['rows'] = ($hosts[$host]['rows'] ?? 0) + 1;
                $out = $c['class'] === LocationRelevance::OUT && $row->reviewState !== 'kept';
                $hosts[$host]['out'] = ($hosts[$host]['out'] ?? 0) + ($out ? 1 : 0);
            }
            $note = ['class' => $c['class'], 'country' => $c['country'], 'evidence' => array_slice($c['evidence'], 0, self::MAX_EVIDENCE)];
            // A cut made here, still as made here: the user neither restored it nor gave it a reason of their own.
            $ours = static fn(DatasetRow $r): bool => !empty($r->notes['relevance']['cut']);
            $asMade = static fn(DatasetRow $r): bool => $ours($r) && ($r->notes['relevance']['code'] ?? null) === self::REASON_CODE
                && $r->reviewReason === ($r->notes['relevance']['reason'] ?? null);
            if ($c['class'] === LocationRelevance::OUT) {
                // Never against a mark: kept, cut by the user, or restored by the user after a cut here.
                if ($row->reviewState !== 'pending' || $ours($row)) { continue; }
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow =>
                    $r->reviewState !== 'pending' || $ours($r) ? null
                        : $r->with(['reviewState' => 'cut', 'reviewReason' => $reason, 'notes' => ['relevance' => $note + ['cut' => true, 'code' => self::REASON_CODE, 'reason' => $reason]] + $r->notes]));
                if ($saved !== null) { $cut[] = $row->id; }
            } elseif ($row->reviewState === 'cut' && $asMade($row)) {
                $saved = $this->rows->updateRow($datasetId, $row->id, static fn(DatasetRow $r): ?DatasetRow =>
                    $r->reviewState !== 'cut' || !$asMade($r) ? null
                        : $r->with(['reviewState' => 'pending', 'reviewReason' => null, 'notes' => ['relevance' => $note + ['cut' => false]] + $r->notes]));
                if ($saved !== null) { $restored[] = $row->id; }
            }
        }

        $lowered = [];
        foreach ($hosts as $host => $h) {
            if ($h['rows'] >= self::MIN_HOST_ROWS && $h['out'] / $h['rows'] > self::HOST_OUT_SHARE) { $lowered[] = (string) $host; }
        }
        sort($lowered);
        $this->frontiers->lowerHosts($datasetId, self::LOWERED, $lowered);

        $result = ['location' => $relevance->label(), 'rows' => count($rows)] + $tally
            + ['cut' => $cut, 'restored' => $restored, 'hosts' => $hosts, 'lowered' => $lowered];
        $stats = ['location' => $result['location'], 'rows' => $result['rows'], 'in' => $tally['in'], 'out' => $tally['out'], 'unknown' => $tally['unknown'],
            'hosts' => $hosts, 'lowered' => $lowered, 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())];
        $this->records->patch($datasetId, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['relevance' => $stats])]);
        return $result;
    }

    /** @return ?callable(string): list<string> every saved copy of a page by url (nothing is fetched), or null when pages aren't saved */
    private function copies(Dataset $ds): ?callable
    {
        $cache = $this->pageCaches->pageCache($ds);
        if ($cache === null) { return null; }
        return static fn(string $url): array => array_values(array_filter(array_map(
            static fn(array $c): string => is_string($c['body'] ?? null) ? $c['body'] : '', $cache->copiesOf($url)), static fn(string $b): bool => $b !== ''));
    }

    /** A saved page's HTML by url (any saved copy; nothing is fetched), or null when pages aren't saved. */
    private function pages(Dataset $ds): ?callable
    {
        $cache = $this->pageCaches->pageCache($ds);
        if ($cache === null) { return null; }
        return static function (string $url) use ($cache): ?string {
            foreach ($cache->copiesOf($url) as $copy) {
                if (is_string($copy['body'] ?? null) && $copy['body'] !== '') { return $copy['body']; }
            }
            return null;
        };
    }

    /** The bare host the row was first listed on ('' for a search engine or a social host). */
    private static function hostOf(DatasetRow $row): string
    {
        $h = strtolower((string) ($row->source['host'] ?? '') ?: (string) parse_url((string) ($row->source['url'] ?? ''), PHP_URL_HOST));
        $h = str_starts_with($h, 'www.') ? substr($h, 4) : $h;
        return $h === '' || NonSourceHosts::contains($h) ? '' : $h;
    }
}
