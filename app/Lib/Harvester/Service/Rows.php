<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, Run, RunStatus};
use App\Lib\Harvester\DedupKey;
use App\Lib\Harvester\Entity\{MatchResult, MergePolicy, Normalizer};
use App\Lib\Harvester\Feedback\CellMarks;
use App\Lib\Harvester\Frontier\{Cursor, Frontier};
use App\Lib\Harvester\Repository\{RowRepository, RunRepository};

/**
 * A dataset's rows: ids in arrival order, the row rev (the workbook stream's update cursor),
 * inserts and in-place changes under the row lock (RowLock, taken by the row stores), and the row
 * queries (rows, dedup collisions, the Sources view). A row change never runs inside the record
 * lock; the dataset record is read here without it.
 */
final class Rows
{
    /** The Sources view's words for a host's state: why, and what the next pass does about it. */
    private const SOURCE_COPY = [
        'blocked' => ["Couldn't read it. The site likely blocks automated visits.", "Dropped from the next run so no more credits go to it."],
        'thin'    => ['Pages were found but no rows came through.', 'The next run leans toward richer sources.'],
        'dropped' => ['Left out of this search.', null],
        'dry'     => ['This seed found nothing new.', null],
        'skipped' => ['The site guides say it blocks automated visits, so it was never read.', null],
        'empty'   => ['Read, but it gave nothing usable.', 'Dropped from the next run so no more credits go to it.'],
        'not found' => ['Nothing at the address searched: the site answered that it does not exist, so the search found nothing there.', null],
        'dead'    => ['Its last pages added nothing new.', null],
    ];

    /**
     * A provider error as a person reads it: the provider's own message out of its JSON answer
     * ("the site answered 403"), without the API path and status line; as it is otherwise.
     */
    public static function plainError(string $msg): string
    {
        $msg = trim($msg);
        if (preg_match('/\{.*\}/s', $msg, $j)) {
            $d = json_decode($j[0], true);
            $inner = is_array($d) ? trim((string) ($d['error'] ?? $d['message'] ?? '')) : '';
            if ($inner !== '') { return preg_replace('/^The URL could not be fetched: /', '', $inner) ?? $inner; }
        }
        return trim((string) preg_replace('/^Ujeebu \/\w+ returned (HTTP \d+)\s*:?\s*$/', '$1', $msg));
    }

    public function __construct(
        private readonly RowRepository $rows,
        private readonly RunRepository $runs,
        private readonly DatasetRecords $records,
        private readonly FrontierService $frontiers,
    ) {}

    /**
     * Row ids sort in arrival order (13 hex digits of microseconds, then 3 random), so a
     * dataset's rows read back in the order they were found. The workbook stream's row-count
     * cursor depends on that: a new row must always land after the ones a client already has.
     */
    public static function newRowId(): string
    {
        // Strictly increasing within a process, even for rows saved in the same microsecond.
        // One pass worker writes a dataset's rows, so per-process order is arrival order.
        static $last = 0;
        $last = max($last + 1, (int) (Clock::micro() * 1e6));
        return sprintf('%013x', $last) . substr(bin2hex(random_bytes(2)), 0, 3);
    }

    /**
     * Change an existing row in place: under the row lock the row is re-read, $change
     * (fn(DatasetRow): ?DatasetRow) applied, and the result saved with the next row rev and an
     * updatedAt, so the workbook stream re-sends it as a row update and a concurrent user mark
     * is never undone. The row keeps its id and cycle, so its place in the arrival order (the
     * stream's count cursor) never moves. User marks are not row updates: they save through
     * ReviewWorkflow::markRows. Null when the row doesn't exist (or $change returned null: nothing saved).
     */
    public function updateRow(string $datasetId, string $rowId, callable $change): ?DatasetRow
    {
        $saved = false;
        $row = $this->rows->modify($datasetId, $rowId, static function (DatasetRow $fresh) use ($change, &$saved): ?DatasetRow {
            $next = $change($fresh);
            if ($next === null) { return null; }
            $saved = true;
            return $next->with(['updatedAt' => gmdate('Y-m-d\TH:i:s\Z', Clock::now())]);
        });
        return $saved ? $row : null;
    }

    /**
     * Set a row's review mark in place: under the row lock the row is re-read and $change
     * (fn(DatasetRow): ?DatasetRow) applied, so a concurrent merge into it is kept. Marks are not
     * row updates: they take no row rev and no updatedAt. Null when the row doesn't exist or
     * $change returned null (nothing saved).
     */
    public function markRow(string $datasetId, string $rowId, callable $change): ?DatasetRow
    {
        // A row merged into another since the client loaded it: the mark goes to the row it became.
        return $this->rows->modify($datasetId, $this->resolveId($datasetId, $rowId), $change, false);
    }

    /** Note keys that are lists of entries (resolver notes and derived evidence): merged entry by entry. */
    private const LIST_NOTES = ['shared_key', 'possible_duplicate', 'locality', 'merged_from'];

    /**
     * Fold stored row $mergedId into stored row $keepId, under the row lock in rev order. User
     * marks win:
     * - one row kept and the other cut, both kept, or one cut and the other unmarked: never
     *   merged; each row records the other as `possible_duplicate` instead;
     * - one row kept and the other unmarked: the kept row survives;
     * - both unmarked (or both cut): the row with more filled fields survives ($keepId on a tie).
     * The survivor takes the other's sources, field sources and notes through MergePolicy::absorb
     * (no value is discarded) and is saved with the next row rev, so the workbook stream re-sends
     * it as a row update. The other row is removed and leaves a tombstone {merged_into} (its own
     * rev: the stream announces the removal), and the notes of rows that pointed at it point at
     * the survivor.
     *
     * @param string|null $outcome set to 'merged', 'noted' (marks kept them apart) or 'missing'
     * @return DatasetRow|null the surviving row when merged
     */
    public function mergeRows(string $datasetId, string $keepId, string $mergedId, ?string &$outcome = null): ?DatasetRow
    {
        $outcome = 'missing';
        $ds = $this->records->get($datasetId);
        $policy = new MergePolicy($ds->schema, Normalizer::forLocation($ds->sources['serp_location'] ?? null), \App\Lib\Harvester\Read\PageLanguage::ofSearch($ds->sources));
        $result = null;
        $saved = $this->rows->mergeRows($datasetId, $keepId, $mergedId, static function (DatasetRow $a, DatasetRow $b) use ($policy, &$result): ?array {
            $order = self::survivorOrder($a, $b);
            if ($order === null) {
                $result = 'noted';
                $na = MatchResult::addNotes($a->notes, ['possible_duplicate' => [$b->id]]);
                $nb = MatchResult::addNotes($b->notes, ['possible_duplicate' => [$a->id]]);
                $save = [];
                if ($na !== $a->notes) { $save[] = $a->with(['notes' => $na]); }
                if ($nb !== $b->notes) { $save[] = $b->with(['notes' => $nb]); }
                return ['save' => $save];
            }
            [$keep, $gone] = $order;
            $result = 'merged';
            $kept = $policy->absorb($keep, $gone);
            // The user's cell marks of both rows stay, and no value they removed comes back.
            $kept = CellMarks::keep($kept->with(['notes' => self::mergedNotes($keep, $gone)]), $keep, $gone);
            return ['save' => [$kept], 'remove' => $gone->id, 'into' => $keep->id];
        });
        if ($saved === null) { return null; }
        $outcome = (string) $result;
        if ($outcome !== 'merged') { return null; }
        $kept = $saved[0];
        $goneId = $kept->id === $keepId ? $mergedId : $keepId;
        $this->repointNotes($datasetId, $goneId, $kept);
        return $kept;
    }

    /**
     * Which of two rows survives a merge, by their marks: [survivor, merged], or null when the
     * marks keep them apart (kept and cut, both kept, or one cut and the other unmarked: a cut
     * never swallows a row the user still sees). A row waiting to be filled (RelevanceCuts::waitsForFill)
     * is no mark: the result it duplicates survives.
     *
     * @return array{0: DatasetRow, 1: DatasetRow}|null
     */
    public static function survivorOrder(DatasetRow $a, DatasetRow $b): ?array
    {
        // A row waiting to be filled (RelevanceCuts::waitsForFill: held over the row limit, or marked with a value a range or a
        // condition of the request needs not confirmed) is no mark: it is one entity with its duplicate as any unmarked row is,
        // and the result it duplicates survives (the next pass end places the rows again). Before, a hold kept a duplicate of
        // a result apart ("Avila Spaces" read again by Find more), and so did a wait: Maps' "Kadeau" at its address, its
        // Michelin stars not confirmed, beside the guides' "Kadeau" that give them.
        $ha = RelevanceCuts::waitsForFill($a);
        $hb = RelevanceCuts::waitsForFill($b);
        $ma = !$ha && in_array($a->reviewState, ['kept', 'cut'], true) ? $a->reviewState : '';
        $mb = !$hb && in_array($b->reviewState, ['kept', 'cut'], true) ? $b->reviewState : '';
        if (($ma === 'cut') !== ($mb === 'cut') || ($ma === 'kept' && $mb === 'kept')) { return null; }
        if ($ma !== $mb) { return $ma !== '' ? [$a, $b] : [$b, $a]; }
        if ($ha !== $hb) { return $ha ? [$b, $a] : [$a, $b]; }
        return self::filledCount($b) > self::filledCount($a) ? [$b, $a] : [$a, $b];
    }

    /** The fields of a row that hold a value. */
    public static function filledCount(DatasetRow $r): int
    {
        return count(array_filter($r->fields, static fn($v): bool => !($v === null || $v === [] || (is_string($v) && trim($v) === ''))));
    }

    /**
     * Keep a row's derived locality tokens (LocalityEvidence) in `notes.locality`. Evidence, not
     * a value the grid shows: no row rev, no updatedAt.
     *
     * @param list<string> $tokens
     */
    public function noteLocality(string $datasetId, string $rowId, array $tokens): void
    {
        $this->rows->modify($datasetId, $rowId, static function (DatasetRow $r) use ($tokens): ?DatasetRow {
            if (array_values((array) ($r->notes['locality'] ?? [])) === $tokens) { return null; }
            $notes = $r->notes;
            unset($notes['locality']);
            return $r->with(['notes' => $tokens !== [] ? ['locality' => $tokens] + $notes : $notes]);
        }, false);
    }

    /** The row a removed row was merged into (following a chain of merges); the id itself otherwise. */
    public function resolveId(string $datasetId, string $rowId): string
    {
        $tombs = $this->rows->tombstones($datasetId);
        for ($i = 0; $i < 32 && isset($tombs[$rowId]); $i++) { $rowId = $tombs[$rowId]['merged_into']; }
        return $rowId;
    }

    /** @return array<string, array{merged_into: string, rev: int, cycle: int}> rows removed by a merge */
    public function tombstones(string $datasetId): array
    {
        return $this->rows->tombstones($datasetId);
    }

    /**
     * The survivor's notes with the merged row's: list notes entry by entry (references between
     * the two dropped), the others keyed as they are with the survivor's own entries winning.
     */
    private static function mergedNotes(DatasetRow $keep, DatasetRow $gone): array
    {
        $ids = [$keep->id => true, $gone->id => true];
        $clean = static function (array $notes) use ($ids): array {
            if (isset($notes['possible_duplicate'])) {
                $notes['possible_duplicate'] = array_values(array_filter((array) $notes['possible_duplicate'], static fn($id): bool => !isset($ids[(string) $id])));
            }
            if (isset($notes['shared_key'])) {
                $kept = [];
                foreach ((array) $notes['shared_key'] as $e) {
                    $rows = array_values(array_filter((array) ($e['rows'] ?? []), static fn($id): bool => !isset($ids[(string) $id])));
                    if ($rows !== []) { $kept[] = ['rows' => $rows] + (array) $e; }
                }
                $notes['shared_key'] = $kept;
            }
            return array_filter($notes, static fn($v): bool => $v !== []);
        };
        $notes = $clean($keep->notes);
        $other = $clean($gone->notes);
        // A row that waited (held over the row limit, or marked not confirmed: RelevanceCuts::waitsForFill) merged into a
        // result: its wait and its marks are no notes of the result's (the next pass end marks what the result leaves unconfirmed).
        if (RelevanceCuts::waitsForFill($gone) && !RelevanceCuts::waitsForFill($keep)) {
            unset($other['relevance'], $other[RelevanceCuts::HELD_NOTE], $other[RowConfirmation::NOTE]);
        }
        $list = [];
        foreach ($other as $k => $v) {
            if (in_array($k, self::LIST_NOTES, true)) {
                $list[$k] = $v;
            } elseif (!isset($notes[$k])) {
                $notes[$k] = $v;
            } elseif (is_array($notes[$k]) && is_array($v)) {
                $notes[$k] = array_replace_recursive($v, $notes[$k]);
            }
        }
        $list['merged_from'] = array_merge([$gone->id], (array) ($other['merged_from'] ?? []));
        return MatchResult::addNotes($notes, $list);
    }

    /** Rows whose notes named the removed row now name the survivor (never themselves). */
    private function repointNotes(string $datasetId, string $goneId, DatasetRow $kept): void
    {
        $refs = [];
        foreach ((array) ($kept->notes['possible_duplicate'] ?? []) as $id) { $refs[(string) $id] = true; }
        foreach ((array) ($kept->notes['shared_key'] ?? []) as $e) {
            foreach ((array) ($e['rows'] ?? []) as $id) { $refs[(string) $id] = true; }
        }
        unset($refs[$kept->id], $refs[$goneId]);
        foreach (array_keys($refs) as $otherId) {
            $this->rows->modify($datasetId, (string) $otherId, static function (DatasetRow $r) use ($goneId, $kept): ?DatasetRow {
                $swap = static fn($id) => (string) $id === $goneId ? $kept->id : (string) $id;
                $notes = $r->notes;
                if (isset($notes['possible_duplicate'])) {
                    $notes['possible_duplicate'] = array_values(array_unique(array_filter(array_map($swap, (array) $notes['possible_duplicate']), static fn($id) => $id !== $r->id)));
                }
                if (isset($notes['shared_key'])) {
                    foreach ($notes['shared_key'] as $i => $e) {
                        $notes['shared_key'][$i]['rows'] = array_values(array_unique(array_filter(array_map($swap, (array) ($e['rows'] ?? [])), static fn($id) => $id !== $r->id)));
                    }
                }
                return $notes === $r->notes ? null : $r->with(['notes' => $notes]);
            });
        }
    }

    public function find(string $datasetId, string $rowId): ?DatasetRow
    {
        return $this->rows->findIn($datasetId, $rowId);
    }

    /** Delete every row of the dataset. @return int the rows deleted */
    public function deleteAll(string $datasetId): int
    {
        return $this->rows->deleteForDataset($datasetId);
    }

    /**
     * The dataset's row rev: the latest rev any row insert or in-place update took. This is
     * the workbook stream's update cursor. It lives in the row repository's own counter, never
     * in the dataset record, so no dataset write can take it back. (stats.rev mirrors it for
     * display, refreshed with the other row stats at the end of a pass.)
     */
    public function rowRev(string $datasetId): int
    {
        return $this->rows->currentRev($datasetId);
    }

    /** $compute()'s value for the rows as they are and $key, worked out once per change (RowRepository::cachedValue). */
    public function cached(string $datasetId, string $what, string $key, callable $compute): mixed
    {
        return $this->rows->cachedValue($datasetId, $what, $key, $compute);
    }

    /**
     * How many rows are in the table: those rows() shows (cut ones hidden), confirmed or partly confirmed (RowConfirmation),
     * as the workbook's count says them. From the store's stored count: no row is read while the rows stay as they are.
     */
    public function visibleCount(string $datasetId): int
    {
        return $this->rows->cachedCount($datasetId, 'rows' . $this->judgedKey($datasetId), fn(): int => count($this->rows($datasetId)));
    }

    /**
     * How many of them are confirmed (RowConfirmation): the rows the default export, a share link and the API give. From the
     * store's stored count, as visibleCount.
     */
    public function confirmedCount(string $datasetId): int
    {
        return $this->rows->cachedCount($datasetId, 'confirmed:' . RowChecks::stateKey() . $this->judgedKey($datasetId),
            fn(): int => count(array_filter($this->rows($datasetId), [RowConfirmation::class, 'confirmed'])));
    }

    /**
     * The first moment any of a search's rows' data expires under its data API's terms (unix seconds; 0: none), from the store's
     * stored count: no row is read while the rows stay as they are (Engine\DataApi\ValueExpiry, the parked data_api_terms).
     *
     * @param callable(DatasetRow): ?int $earliest a row's first expiry
     */
    public function nextExpiry(string $datasetId, callable $earliest): int
    {
        return $this->rows->cachedCount($datasetId, 'data_api_expiry', function () use ($datasetId, $earliest): int {
            $first = 0;
            foreach ($this->rows($datasetId, ['includeCut' => true, 'stored' => true]) as $r) {
                $x = $earliest($r);
                if ($x !== null && ($first === 0 || $x < $first)) { $first = $x; }
            }
            return $first;
        });
    }

    /**
     * A stored count's key part for what the rows are judged by besides themselves (RelevanceCuts::recheckKey): the request,
     * its columns and constraints, its last pass end's date. '' for a search gone.
     */
    private function judgedKey(string $datasetId): string
    {
        try {
            return '@' . RelevanceCuts::recheckKey($this->records->get($datasetId));
        } catch (\Throwable) {
            return '';
        }
    }

    /** Insert or update a row with the next row rev (the repository's atomic counter). */
    public function commitRow(DatasetRow $row): DatasetRow
    {
        return $this->rows->saveWithNextRev($row);
    }

    /**
     * Merge a listing into stored row $rowId, re-read under the row lock so a concurrent user
     * mark is never undone (MergePolicy never touches marks). The row is saved, with the next
     * row rev and updatedAt = $seen['at'], only when the merge changed it. Returns the row as
     * it now stands, or null when it no longer exists.
     *
     * @param array{host:string, url:string, at:string} $seen
     * @param bool|null $changed set to whether the row was saved
     * @param list<string>|null $filled set to the fields the merge filled
     * @param list<string> $locality the listing's derived locality tokens, added to `notes.locality`
     */
    public function mergeIntoRow(MergePolicy $policy, string $datasetId, string $rowId, array $fields, array $seen, MatchResult $match, ?bool &$changed, ?array &$filled, array $locality = []): ?DatasetRow
    {
        $changed = false;
        $filled = [];
        $row = $this->rows->modify($datasetId, $rowId, static function (DatasetRow $fresh) use ($policy, $fields, $seen, $match, $locality, &$changed, &$filled): ?DatasetRow {
            $f = [];
            // A value the user marked wrong (a cell mark) is not brought back by a new sighting of it.
            $next = CellMarks::keep($policy->merge($fresh, $fields, $seen, $f), $fresh);
            $next = $next->with(['notes' => MatchResult::addNotes($next->notes, $match->notes() + ($locality !== [] ? ['locality' => $locality] : []))]);
            $same = static fn(DatasetRow $r): array => array_diff_key($r->toArray(), ['updatedAt' => 0, 'rev' => 0]);
            if ($same($next) === $same($fresh)) { return null; }
            $changed = true;
            $filled = $f;
            return $next->with(['updatedAt' => $seen['at']]);
        });
        if ($row !== null) { $this->noteOtherRows($datasetId, $match, $row->id); }
        return $row;
    }

    /** The resolver's notes on the other rows involved (shared key, possible duplicate), pointing at $rowId. */
    public function noteOtherRows(string $datasetId, MatchResult $match, string $rowId): void
    {
        foreach ($match->reciprocalNotes($rowId) as $otherId => $notes) {
            if ((string) $otherId === $rowId) { continue; }
            $this->rows->modify($datasetId, (string) $otherId, static function (DatasetRow $r) use ($notes): ?DatasetRow {
                $n = MatchResult::addNotes($r->notes, $notes);
                return $n === $r->notes ? null : $r->with(['notes' => $n]);
            });
        }
    }

    /**
     * Per-field provenance for a row's own values: each non-empty field gets one entry
     * {value, host, url, at} from where it was seen.
     *
     * @param array{host:string, url:string, at:string} $seen
     * @return array<string, list<array{value:mixed, host:string, url:string, at:string}>>
     */
    public static function fieldSourcesFor(array $fields, array $seen): array
    {
        // Per field: the page a value was read from when it is not the listing (`field_urls`), and whether that is a
        // provider's record (`field_records`: its kind, '' for a page; evidence_gate), the flags it was read with (`flags`,
        // e.g. unverified), and the page's own form of it (`raw`). A data API record's value names the record's fields it came
        // from (`record_fields`: Engine\DataApi\RecordMapper).
        $perField = array_intersect_key($seen, ['flags' => true, 'raw' => true, 'field_urls' => true, 'field_records' => true, 'record_fields' => true]);
        $base = array_diff_key($seen, $perField + ['record_text' => true]);
        // A data API record's identity keys are its sighting's (Entity\EntityIndex), not each value's.
        if (is_array($base['record'] ?? null)) { unset($base['record']['keys']); }
        $out = [];
        foreach ($fields as $name => $value) {
            if ($value === null || $value === [] || (is_string($value) && trim($value) === '')) { continue; }
            $name = (string) $name;
            $entry = ['value' => $value] + $base;
            $url = $perField['field_urls'][$name] ?? null;
            if (is_string($url) && $url !== '' && $url !== ($base['url'] ?? '')) {
                $entry['url'] = $url;
                $entry['host'] = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ($base['host'] ?? '')));
                unset($entry['record'], $entry['expires_at']);   // read on another page than the listing's record
            }
            // Cited to another of the row's sources by the evidence gate: a provider's record (its kind), or a page.
            if (is_array($perField['field_records'] ?? null) && array_key_exists($name, $perField['field_records'])) {
                $rec = (string) $perField['field_records'][$name];
                // A record's expiry (data_api_terms) is its own values': a value cited elsewhere does not carry it.
                if ($rec !== \App\Lib\Engine\Evidence\EvidenceGate::recordKind($base)) { unset($entry['expires_at']); }
                if ($rec !== '') { $entry['record'] = $rec; } else { unset($entry['record'], $entry['readable']); }
            }
            $flags = array_values(array_unique(array_map('strval', (array) ($perField['flags'][$name] ?? []))));
            if ($flags !== []) { $entry['flags'] = $flags; }
            $raw = $perField['raw'][$name] ?? null;
            if (is_scalar($raw) && (string) $raw !== (string) (is_scalar($value) ? $value : '')) { $entry['raw'] = (string) $raw; }
            $paths = array_values(array_filter(array_map(static fn($p): string => is_scalar($p) ? (string) $p : '', (array) ($perField['record_fields'][$name] ?? [])), 'strlen'));
            if ($paths !== []) { $entry['record_field'] = $paths; }
            $out[$name] = [$entry];
        }
        return $out;
    }

    /**
     * The rows a pass's automatic gap fill works on: those its search inserted (a row from one of
     * the search's passes) or merged into (updated since the search started). Older rows the
     * search never touched are filled only by an explicit Fill now. Outside a search: the rows of
     * this run.
     *
     * @return callable(DatasetRow):bool
     */
    public function rowsOfSearch(string $datasetId, Dataset $ds, Run $run): callable
    {
        $searchId = $run->summary['search_id'] ?? null;
        $cycles = [$run->cycle => true];
        if (is_string($searchId) && $searchId !== '') {
            foreach ($this->runs->forDataset($datasetId) as $r) {
                if (($r->summary['search_id'] ?? null) === $searchId) { $cycles[$r->cycle] = true; }
            }
        }
        $since = is_string($searchId) && ($ds->search['id'] ?? null) === $searchId ? (string) ($ds->search['startedAt'] ?? '') : (string) $run->startedAt;
        $since = $since !== '' ? strtotime($since, Clock::now()) : false;
        return static function (DatasetRow $r) use ($cycles, $since): bool {
            if (isset($cycles[$r->cycle])) { return true; }
            $at = $r->updatedAt !== null ? strtotime($r->updatedAt, Clock::now()) : false;
            return $since !== false && $at !== false && $at >= $since;
        };
    }

    /**
     * The dataset's rows as the request judges them now (RelevanceCuts::rechecked: a value marked not confirmed for a range
     * judged again, as the last pass end did): what the table, its counts, the export, the API and a share link show.
     * `stored`: the rows as stored, for the pass end's own judges (RelevanceCuts), which store what they judge.
     * `includeCut`: the cut rows too (hidden otherwise); `reviewState`, `cycle`: those rows only.
     *
     * @return list<DatasetRow>
     */
    public function rows(string $datasetId, array $filters = []): array
    {
        $includeCut = ($filters['includeCut'] ?? false) === true;
        $stored = ($filters['stored'] ?? false) === true;
        unset($filters['includeCut'], $filters['stored']);
        // cycle: only the rows one pass added (the Runs tab's pass filter). Query strings arrive as text.
        if (array_key_exists('cycle', $filters)) { $filters['cycle'] = (int) $filters['cycle']; }
        // A state asked for is the state judged now: a row stored pending may read cut, and the other way round.
        $state = $filters['reviewState'] ?? null;
        if (!$stored) { unset($filters['reviewState']); }
        $rows = $this->rows->forDataset($datasetId, $filters);
        if (!$stored) {
            $rows = $this->checked($datasetId, $rows);
            if ($state !== null) { $rows = array_values(array_filter($rows, static fn($r) => $r->reviewState === $state)); }
        }
        // Cut rows persist (they still block re-discovery) but are hidden by default.
        if (!$includeCut && $state !== 'cut') {
            $rows = array_values(array_filter($rows, static fn($r) => $r->reviewState !== 'cut'));
        }
        return $rows;
    }

    /**
     * $rows of $datasetId as the request judges them now (RelevanceCuts::rechecked): every reader of a search's rows sees
     * the same rows, counts and states. The dataset is read only when a row needs it.
     *
     * @param list<DatasetRow> $rows
     * @return list<DatasetRow>
     */
    public function checked(string $datasetId, array $rows): array
    {
        if (!RelevanceCuts::needsRecheck($rows)) { return $rows; }
        try {
            $ds = $this->records->get($datasetId);
        } catch (\Throwable) {
            return $rows;   // a search gone: its rows as stored
        }
        return RelevanceCuts::rechecked($ds, $rows);
    }

    /**
     * Rows that would count as duplicates under the dedup key $spec (candidates; "a+b" is a
     * composite key): every row whose key an earlier row already has. Cut rows count, because
     * they still block re-discovery. An empty spec keys rows on all their fields.
     */
    public function dedupCollisions(string $datasetId, array $spec): int
    {
        $spec = array_values(array_filter(array_map('strval', $spec), static fn(string $c): bool => trim($c) !== ''));
        $rows = $this->rows($datasetId, ['includeCut' => true]);
        $keys = [];
        foreach ($rows as $r) { $keys[DedupKey::for($r->fields, $spec)] = true; }
        return count($rows) - count($keys);
    }

    /**
     * The Sources view: each host with the rows it contributed and how it is doing, from the
     * rows (source.host), the search's frontier (Frontier::hostTotals: pages, new entities,
     * merges and credits per host) and the latest run's engine diagnostics. States:
     *  - working     contributed rows in the latest pass (or earlier, with a reason saying so)
     *  - filling in  adding rows to the pass that is running now
     *  - open        in the frontier with pages left to read
     *  - used up     in the frontier, walked to its end
     *  - dry         in the frontier, its last pages added nothing new
     *  - thin        found pages but no rows came through, or a seed that found nothing
     *  - blocked     fetched but nothing could be read (likely bot-walled); dropped next pass
     *  - dropped     excluded from the search (sources.exclude_hosts)
     *  - skipped     never read: the site guides mark it blocked or behind a login wall
     * Sorted by rows, most first.
     *
     * @return list<array{host:string,rows:int,state:string,reason:?string,next:?string,pages:?int,new:?int,merged:?int,credits:?float}>
     *         pages/new/merged/credits are null for a host not in the frontier
     */
    public function sourcesFor(string $datasetId): array
    {
        $ds     = $this->records->get($datasetId);
        $latest = $this->runs->forDataset($datasetId)[0] ?? null;   // newest first
        $live   = $latest !== null && in_array($latest->status, [RunStatus::Queued, RunStatus::Running], true);

        $total = [];
        $inLatest = [];
        foreach ($this->rows($datasetId) as $r) {
            $host = trim((string) ($r->source['host'] ?? ''));
            if ($host === '') { continue; }
            $total[$host] = ($total[$host] ?? 0) + 1;
            if ($latest !== null && $r->cycle === $latest->cycle) { $inLatest[$host] = true; }
        }

        $out = [];
        $put = function (string $host, string $state, ?string $reason, ?string $next) use (&$out, &$total): void {
            $out[$host] = ['host' => $host, 'rows' => (int) ($total[$host] ?? 0), 'state' => $state, 'reason' => $reason, 'next' => $next,
                'pages' => null, 'new' => null, 'merged' => null, 'credits' => null];
        };
        foreach ($total as $host => $n) {
            $host = (string) $host;
            if ($live && isset($inLatest[$host])) { $put($host, 'filling in', null, null); }
            elseif ($latest === null || isset($inLatest[$host])) { $put($host, 'working', null, null); }
            else { $put($host, 'working', 'No new rows in the latest run.', null); }
        }

        // The search's frontier, when it has one: each host's walk as the engine left it, with
        // its pages, new entities, merges and credits. It knows a host better than one pass's
        // diagnostics do.
        $walked = [];
        foreach (Frontier::hostTotals($this->frontiers->frontier($datasetId)) as $h) {
            $host = $h['host'];
            if ($host === '') { continue; }   // web searches read no host's pages
            [$state, $reason] = match ($h['state']) {
                Cursor::OPEN      => [$live && isset($inLatest[$host]) ? 'filling in' : 'open', null],
                Cursor::EXHAUSTED => ['used up', null],
                Cursor::DEAD      => ['dry', self::SOURCE_COPY['dead'][0]],
                default           => ['blocked', $h['error'] !== null ? "Couldn't read it. Last error: " . self::plainError((string) $h['error']) : self::SOURCE_COPY['blocked'][0]],
            };
            $put($host, $state, $reason, null);
            $out[$host] = array_replace($out[$host], array_intersect_key($h, ['pages' => 0, 'new' => 0, 'merged' => 0, 'credits' => 0]));
            $walked[$host] = true;
        }

        // The engine's coverage diagnostics for the latest run (this was the old Coverage panel).
        $summary = $latest?->summary ?? [];
        $diag = (array) ($summary['retrospective']['source_diagnostics'] ?? []);
        // The engine's "blocked" lumps sites that refused us with sites read fine that gave nothing:
        // only a host with a provider error of its own is said to be unreadable (below); one
        // without is "empty".
        $errored = array_filter((array) ($diag['last_errors'] ?? []), static fn($e): bool => trim((string) (((array) $e)['error'] ?? '')) !== '');
        foreach (['thin', 'blocked', 'skipped', 'not_found'] as $kind) {
            foreach (array_unique(array_map('strval', (array) ($diag[$kind] ?? []))) as $host) {
                if ($host === '' || ($kind !== 'skipped' && isset($walked[$host])) || ($kind === 'not_found' && isset($out[$host]))) { continue; }
                $state = $kind === 'blocked' && !isset($errored[$host]) ? 'empty' : ($kind === 'not_found' ? 'not found' : $kind);
                $put($host, $state, ...self::SOURCE_COPY[$state]);
            }
        }
        // A blocked host's last provider error explains it (SERP errors live under 'serp', not a host).
        foreach ((array) ($diag['last_errors'] ?? []) as $host => $err) {
            $msg = trim((string) (((array) $err)['error'] ?? ''));
            if ($msg !== '' && isset($out[$host]) && $out[$host]['state'] === 'blocked' && !isset($walked[$host])) {
                $out[$host]['reason'] = "Couldn't read it. Last error: " . self::plainError($msg);
            }
        }

        // A plateau halt: too many seeds found nothing. Name the dry seeds and the tolerance.
        if (($summary['stopReason'] ?? '') === 'unproductive_sources') {
            $sp  = (array) ($summary['retrospective']['seed_productivity'] ?? []);
            $tol = (int) ($sp['tolerance_pct'] ?? 0);
            $next = sprintf('Stopped once %d of %d seeds found nothing, past your %d%% plateau tolerance. Raise it in Setup to push on.',
                (int) ($sp['dry'] ?? 0), (int) ($sp['planned'] ?? 0), $tol);
            foreach ((array) ($sp['dry_seeds'] ?? []) as $seed) {
                $seed = trim((string) $seed);
                $host = (string) (parse_url($seed, PHP_URL_HOST) ?: $seed);
                if ($host !== '' && !isset($out[$host])) { $put($host, 'thin', self::SOURCE_COPY['dry'][0], $next); }
            }
        }

        foreach (array_unique(array_map('strval', (array) ($ds->sources['exclude_hosts'] ?? []))) as $host) {
            if ($host !== '') { $put($host, 'dropped', ...self::SOURCE_COPY['dropped']); }
        }

        // The detail pages a learned recipe read on each host, over the dataset's passes (no AI call for them).
        $byRecipe = [];
        foreach ($this->runs->forDataset($datasetId) as $run) {
            foreach ((array) ($run->summary['recipes']['by_host'] ?? []) as $host => $pages) {
                $byRecipe[(string) $host] = ($byRecipe[(string) $host] ?? 0) + (int) $pages;
            }
        }
        foreach ($byRecipe as $host => $pages) {
            $key = isset($out[$host]) ? $host : (isset($out['www.' . $host]) ? 'www.' . $host : null);
            if ($key !== null && $pages > 0) { $out[$key]['recipe_pages'] = $pages; }
        }

        $out = array_values($out);
        usort($out, static fn(array $a, array $b): int => [$b['rows'], $a['host']] <=> [$a['rows'], $b['host']]);
        return $out;
    }
}
