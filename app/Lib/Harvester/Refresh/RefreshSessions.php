<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Clock;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, Run, SearchState};
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Feedback\CellMarks;
use App\Lib\Harvester\Service\{DatasetRecords, Rows};

/**
 * Refresh sessions (goal F, the parked refresh_core): with the switch on, Find more and a scheduled repeat are a refresh. Its
 * search session reads the dataset's proven sources again first (the listings its rows came from, to their end:
 * Frontier::reopenToRefresh), then discovers within its caps as any pass does; its passes keep a tape of what they read and
 * saw (RefreshTape), and when the session ends its change set is told (ChangeSetBuilder) against the rows as it began
 * (Snapshot): new, changed (which values), unchanged, missing, unconfirmed. A value a source now gives otherwise follows that
 * source, and every version is kept (ValueHistory), so the change is visible and can be undone (restore()).
 *
 * PHP keeps the meaning (what a refresh reads, identity, what counts as a change); the timers are the Go scheduler's
 * (go/internal/schedule) once the switch is on, the cron scheduler's before.
 */
final class RefreshSessions
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'refresh_core';

    /**
     * @param ?\Closure(Dataset, string, string): void $notice the bell, in-app only (title, line)
     */
    public function __construct(
        private readonly RefreshStore $store,
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly ?\Closure $notice = null,
    ) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    public function store(): RefreshStore
    {
        return $this->store;
    }

    /** What a session that is a refresh carries on its search state (SearchState::$refresh). @return array<string, mixed> */
    public static function stateFor(string $by, ?string $occurrence = null): array
    {
        return ['by' => $by, 'at' => Clock::now()] + ($occurrence !== null && $occurrence !== '' ? ['occurrence' => $occurrence] : []);
    }

    /** A refresh session begins: the rows as they are now are its "before" (every row, cut ones too). */
    public function begin(string $datasetId, string $searchId): void
    {
        $this->store->writeSnapshot($datasetId, $searchId, Snapshot::of($searchId, $this->rows->rows($datasetId, ['includeCut' => true]), Clock::now()));
    }

    /**
     * The tape of pass $run, when it is a pass of the dataset's refresh session (and the switch is on); null otherwise.
     */
    public function tapeFor(Dataset $ds, Run $run): ?RefreshTape
    {
        if (!self::on()) { return null; }
        $search = $ds->search;
        $searchId = (string) ($search['id'] ?? '');
        if ($searchId === '' || !is_array($search['refresh'] ?? null) || ($run->summary['search_id'] ?? null) !== $searchId) { return null; }
        $snapshot = $this->store->snapshot($ds->id, $searchId);
        return new RefreshTape($this->store, $ds->id, $searchId, $run->id, $snapshot !== null ? RefreshIdentity::fromSnapshot($snapshot, self::identityFields($ds->schema), self::agreeFields($ds->schema)) : null);
    }

    /**
     * The session's change set, told once when it ends (a second call gives the same set back): the values its sources now
     * give otherwise written, their versions kept, the set saved and, when something changed, said in the bell. Null when the
     * search is no refresh session (or began before the switch was on: no "before" to tell changes against), or has not
     * ended.
     *
     * @return ?array<string, mixed>
     */
    public function finish(string $datasetId, ?SearchState $state = null, bool $replaced = false): ?array
    {
        $ds = $this->records->get($datasetId);
        $state ??= $ds->search !== [] ? SearchState::fromArray($ds->search) : null;
        if ($state === null || $state->refresh === null) { return null; }
        // Told when it ended (done, stopped), or when a new session replaces it ($replaced: a paused one left as it was);
        // never while it runs or waits for its person: what it has not read yet would count as unconfirmed for good.
        if (!$replaced && !in_array($state->status, ['done', 'stopped'], true)) { return null; }
        $searchId = $state->id;
        $set = $this->store->locked($datasetId, function () use ($ds, $datasetId, $searchId, $state): ?array {
            $kept = $this->store->changeSet($datasetId, $searchId);
            if ($kept !== null) { return ['kept' => true] + $kept; }
            $snapshot = $this->store->snapshot($datasetId, $searchId);
            if ($snapshot === null) { return null; }
            $now = [];
            foreach ($this->rows->rows($datasetId, ['includeCut' => true]) as $r) { $now[$r->id] = $r; }
            $merged = array_map(static fn(array $t): string => (string) $t['merged_into'], $this->rows->tombstones($datasetId));
            $compare = ValueCompare::forSchema($ds->schema, $ds->sources['serp_location'] ?? null);
            $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
            $built = (new ChangeSetBuilder($compare, self::nameFields($ds->schema)))->build($snapshot, $this->store->tape($datasetId, $searchId), $now, $merged, [
                'dataset' => $datasetId, 'search' => $searchId, 'at' => $at, 'began' => gmdate('Y-m-d\TH:i:s\Z', (int) ($snapshot['at'] ?? Clock::now())),
                'by' => (string) ($state->refresh['by'] ?? 'find_more'),
            ] + (isset($state->refresh['occurrence']) ? ['occurrence' => (string) $state->refresh['occurrence']] : [])
              + ['credits' => round($state->credits, 2), 'passes' => $state->passes]);
            $this->applyValues($datasetId, $built['apply']);
            $this->keepVersions($datasetId, $searchId, $built['changes'], $at);
            $this->noteVersions($datasetId, array_column($built['changes'], 'row'));
            $this->store->writeChangeSet($datasetId, $searchId, $built['set']);
            return $built['set'];
        });
        if ($set !== null && empty($set['kept'])) { $this->announce($ds, $set); }
        if (is_array($set)) { unset($set['kept']); }
        return $set;
    }

    /**
     * The values a refresh found changed at their source, written (under the row lock, keeping the person's cell marks): the
     * stored value follows the source that gave it, and that source's old reading leaves the field's sources (its version
     * stays in the history), so the merge rules never bring the old value back from it.
     *
     * @param list<array{row: string, field: string, value: mixed, url: string, drop: list<string>, was: mixed}> $apply
     */
    private function applyValues(string $datasetId, array $apply): void
    {
        $ds = $this->records->get($datasetId);
        $compare = ValueCompare::forSchema($ds->schema, $ds->sources['serp_location'] ?? null);
        $byRow = [];
        foreach ($apply as $a) { $byRow[$a['row']][] = $a; }
        foreach ($byRow as $rowId => $list) {
            try {
                $this->rows->updateRow($datasetId, (string) $rowId, static function (DatasetRow $fresh) use ($list, $compare): ?DatasetRow {
                    $fields = $fresh->fields;
                    $sources = $fresh->fieldSources;
                    foreach ($list as $a) {
                        $f = $a['field'];
                        $mark = $fresh->cellMarks[$f] ?? null;
                        if ($a['value'] !== null && !(is_array($mark) && CellMarks::standing($mark))) { $fields[$f] = $a['value']; }
                        if ($a['drop'] !== [] && is_array($sources[$f] ?? null)) {
                            $sources[$f] = array_values(array_filter($sources[$f], static fn($e): bool => !(is_array($e)
                                && in_array((string) ($e['url'] ?? ''), $a['drop'], true) && $compare->same($f, $e['value'] ?? null, $a['was']))));
                        }
                    }
                    if ($fields === $fresh->fields && $sources === $fresh->fieldSources) { return null; }
                    return CellMarks::keep($fresh->with(['fields' => $fields, 'fieldSources' => $sources]), $fresh);
                });
            } catch (\Throwable $e) {
                error_log('SJ refresh: a changed value of row ' . $rowId . ' was not written: ' . $e::class);
            }
        }
    }

    /**
     * The versions of each value the session changed: its first version (the old value, from where and when it was first
     * read) when the history holds none of it yet, then the new one.
     *
     * @param list<array<string, mixed>> $changes ChangeSetBuilder's
     */
    private function keepVersions(string $datasetId, string $searchId, array $changes, string $at): void
    {
        $versions = [];
        $has = [];
        foreach ($this->store->versions($datasetId) as $v) { $has[(string) $v['row'] . "\0" . (string) $v['field']] = true; }
        foreach ($changes as $c) {
            $key = $c['row'] . "\0" . $c['field'];
            if (!isset($has[$key]) && $c['kind'] === 'changed') {
                $versions[] = ['row' => $c['row'], 'field' => $c['field'], 'value' => $c['was'], 'kind' => 'first', 'url' => $c['was_url'],
                    'host' => $c['was_host'], 'at' => $c['was_at']];
            }
            $has[$key] = true;
            $versions[] = ['row' => $c['row'], 'field' => $c['field'], 'value' => $c['now'], 'kind' => $c['kind'], 'was' => $c['was'],
                'url' => $c['url'], 'host' => $c['host'], 'at' => $at, 'search' => $searchId, 'run' => $c['run']];
        }
        $this->store->appendVersions($datasetId, $versions);
    }

    /**
     * Each row's note of which of its values have a history (notes.versions: column => versions kept), so the workbook's cell
     * bar offers it (Workbook::gridRow) and the stream sends the row again.
     *
     * @param list<string> $rowIds
     */
    private function noteVersions(string $datasetId, array $rowIds): void
    {
        if ($rowIds === []) { return; }
        $counts = [];
        foreach ($this->store->versions($datasetId) as $v) {
            $counts[(string) ($v['row'] ?? '')][(string) ($v['field'] ?? '')] = ($counts[(string) ($v['row'] ?? '')][(string) ($v['field'] ?? '')] ?? 0) + 1;
        }
        foreach (array_unique($rowIds) as $id) {
            $want = $counts[$id] ?? [];
            try {
                $this->rows->updateRow($datasetId, (string) $id, static fn(DatasetRow $r): ?DatasetRow
                    => (array) ($r->notes['versions'] ?? []) === $want ? null : $r->with(['notes' => ['versions' => $want] + $r->notes]));
            } catch (\Throwable $e) {
                error_log('SJ refresh: the versions note of row ' . $id . ' was not written: ' . $e::class);
            }
        }
    }

    /** @param array<string, mixed> $set */
    private function announce(Dataset $ds, array $set): void
    {
        if ($this->notice === null) { return; }
        $c = (array) ($set['counts'] ?? []);
        $parts = [];
        foreach (['changed' => 'changed', 'new' => 'new', 'missing' => 'missing', 'unconfirmed' => 'unconfirmed'] as $k => $word) {
            $n = (int) ($c[$k] ?? 0);
            if ($n > 0) { $parts[] = number_format($n) . ' ' . $word; }
        }
        if ($parts === []) { return; }
        try {
            ($this->notice)($ds, 'Your refresh found changes', implode(', ', $parts) . '. Open the search and its Changes view to see them.');
        } catch (\Throwable $e) {
            error_log('SJ refresh notice of ' . $ds->id . ': ' . $e::class);
        }
    }

    /** @return ?array<string, mixed> the newest change set */
    public function latest(string $datasetId): ?array
    {
        return $this->store->latestChangeSet($datasetId);
    }

    /** @return list<array<string, mixed>> the change sets, newest first */
    public function all(string $datasetId): array
    {
        return $this->store->changeSets($datasetId);
    }

    /** @return array<string, int> row id => versions kept of its values */
    public function versionCounts(string $datasetId): array
    {
        try { return $this->store->versionCounts($datasetId); } catch (\Throwable) { return []; }
    }

    /** @return list<array<string, mixed>> the versions of one value, oldest first (ValueHistory::cell) */
    public function cellHistory(string $datasetId, string $rowId, string $field): array
    {
        $r = $this->rows->find($datasetId, $this->rows->resolveId($datasetId, $rowId));
        if ($r === null || $r->datasetId !== $datasetId) { return []; }
        $ds = $this->records->get($datasetId);
        return (new ValueHistory($this->store))->cell($datasetId, $r, $field, ValueCompare::forSchema($ds->schema, $ds->sources['serp_location'] ?? null));
    }

    /**
     * Put version $index of a value back (the person's choice, reversible): the row's value becomes it, and that is kept as a
     * version too (kind restored, by whom). Null when there is no such row or version; the row as it stands when the value is
     * already that one.
     */
    public function restore(string $datasetId, string $rowId, string $field, int $index, string $by = 'person'): ?DatasetRow
    {
        return $this->store->locked($datasetId, function () use ($datasetId, $rowId, $field, $index, $by): ?DatasetRow {
            $id = $this->rows->resolveId($datasetId, $rowId);
            $versions = $this->cellHistory($datasetId, $id, $field);
            $v = $versions[$index] ?? null;
            if ($v === null) { return null; }
            $row = $this->rows->find($datasetId, $id);
            if ($row === null) { return null; }
            if (!empty($v['current'])) { return $row; }
            $was = $row->fields[$field] ?? null;
            if ($this->store->versions($datasetId, $id, $field) === []) {
                // The value held now had no version kept yet: it is kept first, so the restore can be undone too.
                $first = $versions[count($versions) - 1] ?? null;
                if ($first !== null) { $this->store->appendVersions($datasetId, [['row' => $id, 'field' => $field] + array_diff_key($first, ['current' => true])]); }
            }
            $saved = $this->rows->updateRow($datasetId, $id, static fn(DatasetRow $fresh): ?DatasetRow
                => $fresh->with(['fields' => [$field => $v['value']] + $fresh->fields]));
            $this->store->appendVersions($datasetId, [['row' => $id, 'field' => $field, 'value' => $v['value'], 'kind' => 'restored', 'was' => $was,
                'url' => (string) ($v['url'] ?? ''), 'host' => (string) ($v['host'] ?? ''), 'at' => gmdate('Y-m-d\TH:i:s\Z', Clock::now()), 'by' => $by]]);
            $this->noteVersions($datasetId, [$id]);
            return $this->rows->find($datasetId, $id) ?? $saved;
        });
    }

    /**
     * The columns a row is named by in a change set: its identity columns, and when there is one, the first text column that
     * tells two entities of one identity apart (agreeFields: a model beside a brand); else its first column.
     *
     * @param list<array<string, mixed>> $schema
     * @return list<string>
     */
    public static function nameFields(array $schema): array
    {
        $out = self::identityFields($schema);
        if (count($out) === 1 && ($more = self::agreeFields($schema)) !== []) { $out[] = $more[0]; }
        return array_slice($out, 0, 3);
    }

    /** The identity columns (role identity), else the first column: a row's name on its page (RefreshIdentity). @return list<string> */
    public static function identityFields(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            if (is_array($f) && ($f['role'] ?? null) === 'identity' && is_string($f['name'] ?? null)) { $out[] = $f['name']; }
        }
        $first = Normalizer::identityFieldName($schema);
        return $out !== [] ? $out : ($first !== null ? [$first] : []);
    }

    /**
     * The text columns a listing must agree on with a row for its name on the same page to say it is that row
     * (RefreshIdentity): text values that are neither the identity, nor about the record (meta), nor a contact or a place
     * (read in many forms); numbers, prices, dates and yes/no answers may change and still be the same entity.
     *
     * @param list<array<string, mixed>> $schema
     * @return list<string>
     */
    public static function agreeFields(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            if (!is_array($f) || !is_string($f['name'] ?? null)) { continue; }
            $type = strtolower((string) ($f['type'] ?? 'string'));
            $role = (string) ($f['role'] ?? '');
            if (!in_array($type, ['string', 'text'], true) || in_array($role, ['identity', 'meta', 'contact', 'location'], true)) { continue; }
            $out[] = $f['name'];
        }
        return $out;
    }
}
