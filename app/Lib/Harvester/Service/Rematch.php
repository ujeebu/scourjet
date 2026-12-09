<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{EntityIndex, EntityKeys, MatchResult, MergePolicy, Normalizer, SearchContext};

/**
 * Runs the resolver over a dataset's stored rows, as if they arrived again in their order: a
 * row the resolver finds to be an earlier one is a duplicate. That catches pairs that only
 * became recognisable after both were saved, for example when a detail read or a fill brought
 * the shared phone later, or when evidence such as a locality is new.
 *
 * A dry run reports the planned merges and changes nothing. Applying them folds each pair with
 * Rows::mergeRows, where user marks decide which row survives or keep the pair apart, and keeps
 * each surviving row's derived locality in `notes.locality`. Two rows whose pair the person
 * dismissed (DuplicateCheck) are never planned together. The work is local and costs no
 * credits. check() is the look after each pass: the pairs a dry run finds, in a time it is given.
 */
final class Rematch
{
    /** Most replays one re-match plans with. */
    private const MAX_ROUNDS = 5;

    public function __construct(
        private readonly Rows $rows,
        private readonly DatasetRecords $records,
        private readonly array $genericTokens = [],
    ) {}

    /**
     * @return array{dry_run: bool, rows_before: int, rows_after: int,
     *     merges: list<array{keep: string, merged: string, via: string, identities: array{0: string, 1: string},
     *         hosts: array{0: list<string>, 1: list<string>}, keys: list<string>, locality: array{0: list<string>, 1: list<string>}}>,
     *     kept_apart: list<array{0: string, 1: string}>}
     *     `rows_*` count the rows the workbook shows (cut rows not included); `kept_apart` lists
     *     the pairs whose marks keep them apart (noted as possible duplicates); `skipped` (with
     *     $only) the pairs asked for that are no longer planned
     *
     * @param list<array{0: string, 1: string}>|null $only apply only these [keep, merged] pairs (a
     *        preview the user saw), each re-validated: a pair the resolver no longer plans is skipped
     * @param bool $models whether the local model's merges join the rules' (model_dedupe on): false for a page the person
     *        waits on (Review, its Merge), which never waits on the models sidecar; a pass's re-match asks it
     */
    public function run(string $datasetId, bool $dryRun = true, ?array $only = null, bool $models = true): array
    {
        $ds = $this->records->get($datasetId);
        $all = Workbook::arrivalOrder($this->rows->rows($datasetId, ['includeCut' => true]));
        $policy = new MergePolicy($ds->schema, Normalizer::forLocation($ds->sources['serp_location'] ?? null), \App\Lib\Harvester\Read\PageLanguage::ofSearch($ds->sources));
        $idField = Normalizer::identityFieldName($ds->schema);

        $dismissed = DismissedPairs::of($ds);
        [$merges, $apart, $current, $index] = $this->rounds($all, $ds, $policy, $idField, $dismissed);
        // Then the rows a local model reads as one entity (the parked model_dedupe), decided by rules; the model not
        // answering leaves the rules' merges alone, said once a process.
        $notice = '';
        if ($models && \App\Lib\Harvester\Entity\ModelDuplicates::on()) {
            [$byModel, $current, $notice] = $this->modelMerges($current, $ds, $policy, $index, $idField, $apart, $dismissed);
            array_push($merges, ...$byModel);
        }

        $before = count(array_filter($all, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $after = count(array_filter($current, static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        if ($dryRun) {
            return ['dry_run' => true, 'rows_before' => $before, 'rows_after' => $after, 'merges' => $merges, 'kept_apart' => $apart] + ($notice !== '' ? ['notice' => $notice] : []);
        }

        $applied = [];
        if ($only !== null) {
            $planned = [];
            foreach ($merges as $plan) { $planned[$plan['keep'] . '|' . $plan['merged']] = $plan; }
            $skipped = 0;
            foreach ($only as $pair) {
                $plan = $planned[(string) ($pair[0] ?? '') . '|' . (string) ($pair[1] ?? '')] ?? null;
                if ($plan === null) { $skipped++; continue; }
                $this->rows->mergeRows($datasetId, $plan['keep'], $plan['merged'], $outcome);
                if ($outcome === 'merged') { $applied[] = $plan; } else { $skipped++; }
            }
            PlaceLists::flag($this->rows, $ds);
            StatusLines::clear($this->rows, $ds);
            return ['dry_run' => false, 'rows_before' => $before, 'rows_after' => count($this->rows->rows($datasetId)),
                'merges' => $applied, 'kept_apart' => [], 'skipped' => $skipped];
        }
        foreach ($merges as $plan) {
            $this->rows->mergeRows($datasetId, $plan['keep'], $plan['merged'], $outcome);
            if ($outcome === 'merged') { $applied[] = $plan; }
        }
        foreach ($apart as [$a, $b]) {
            $this->rows->mergeRows($datasetId, $a, $b, $outcome);   // the marks keep them apart: noted (once)
        }
        // A row whose address names several places is no place of one entity: flagged for the person's check (PlaceLists).
        PlaceLists::flag($this->rows, $ds);
        // An opening-hours column never holds a place's status at read time ("Open · Closes 9 PM": StatusLines).
        StatusLines::clear($this->rows, $ds);
        // The surviving rows' derived locality, as evidence in their notes (no row update: the
        // grid doesn't show notes).
        foreach ($this->rows->rows($datasetId, ['includeCut' => true]) as $row) {
            $tokens = $index->localityOf($row);
            if (array_values((array) ($row->notes['locality'] ?? [])) !== $tokens) {
                $this->rows->noteLocality($datasetId, $row->id, $tokens);
            }
        }
        $left = count($this->rows->rows($datasetId));
        return ['dry_run' => false, 'rows_before' => $before, 'rows_after' => $left, 'merges' => $applied, 'kept_apart' => $apart] + ($notice !== '' ? ['notice' => $notice] : []);
    }

    /**
     * The look after a pass (DuplicateCheck): the [keep, merged] pairs one replay of the stored rows finds, by the rules alone
     * (no local model). The further rounds a merge plans to its fixpoint (pairs a merge made recognisable) are left to Review's
     * full dry run: they are rare, and each costs a replay. Once $seconds pass it stops between two rows with the pairs found so
     * far (`complete` false). A replay of 2,000 stored rows took about 2.5 s where their names share few words, 6 s where they
     * share many (2026-11-29, the bench's made-up places).
     *
     * @return array{pairs: list<array{0: string, 1: string}>, complete: bool, rows: int}
     */
    public function check(string $datasetId, float $seconds): array
    {
        $ds = $this->records->get($datasetId);
        $all = Workbook::arrivalOrder($this->rows->rows($datasetId, ['includeCut' => true]));
        $policy = new MergePolicy($ds->schema, Normalizer::forLocation($ds->sources['serp_location'] ?? null), \App\Lib\Harvester\Read\PageLanguage::ofSearch($ds->sources));
        $deadline = hrtime(true) + (int) round(max(0.0, $seconds) * 1e9);
        [$merges, , , , $complete] = $this->replay($all, $ds, $policy, Normalizer::identityFieldName($ds->schema), DismissedPairs::of($ds), $deadline);
        return ['pairs' => array_map(static fn(array $m): array => [(string) $m['keep'], (string) $m['merged']], $merges), 'complete' => $complete, 'rows' => count($all)];
    }

    /**
     * Replays $rows until nothing more merges, or MAX_ROUNDS: [the merges, the pairs marks keep apart, the rows as they stand
     * after the merges, the last replay's index].
     *
     * @param list<DatasetRow> $rows
     * @return array{0: list<array>, 1: list<array{0: string, 1: string}>, 2: array<string, DatasetRow>, 3: EntityIndex}
     */
    private function rounds(array $rows, \App\Lib\Harvester\Domain\Dataset $ds, MergePolicy $policy, ?string $idField, DismissedPairs $dismissed): array
    {
        // Replayed until nothing more merges: a merge can make a key specific again (fewer
        // distinct entities carry it) or join keys, so one replay may leave pairs a second would
        // find. Planning to that fixpoint makes an applied re-match settle: the next one finds nothing.
        $merges = [];
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            [$found, $apart, $current, $index] = $this->replay($rows, $ds, $policy, $idField, $dismissed);
            array_push($merges, ...$found);
            $rows = Workbook::arrivalOrder(array_values($current));
            if ($found === []) { break; }
        }
        return [$merges, $apart, $current, $index];
    }

    /**
     * The merges the local model proposes among the rows as they stand after the rules' (ModelDuplicates), each made on the
     * plan's rows as Rows::mergeRows will make it: the marks decide which row survives, or keep the two apart (noted with
     * the rules' pairs). [the merges, the rows after them, the notice when the model did not answer].
     *
     * @param array<string, DatasetRow> $current
     * @param list<array{0: string, 1: string}> $apart the pairs marks keep apart, added to
     * @return array{0: list<array<string, mixed>>, 1: array<string, DatasetRow>, 2: string}
     */
    private function modelMerges(array $current, \App\Lib\Harvester\Domain\Dataset $ds, MergePolicy $policy, EntityIndex $index, ?string $idField, array &$apart, DismissedPairs $dismissed): array
    {
        $client = \App\Lib\LocalModels\LocalModels::client();
        $model = new \App\Lib\Harvester\Entity\ModelDuplicates($client, $ds->schema, $index);
        $seen = array_values(array_filter(Workbook::arrivalOrder(array_values($current)), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $plan = $model->plan($seen);
        if ($plan === [] && $model->failure !== '') {
            return [[], $current, \App\Lib\LocalModels\LocalModels::notice($client, 'Duplicates', 'were found by the rules alone')];
        }
        $merges = [];
        $into = [];   // a row merged => the row it went into (a later pair of its entity names the earlier row)
        $resolve = static function (string $id) use (&$into): string {
            while (isset($into[$id])) { $id = $into[$id]; }
            return $id;
        };
        foreach ($plan as $p) {
            $a = $current[$resolve($p['keep'])] ?? null;
            $b = $current[$resolve($p['merged'])] ?? null;
            if ($a === null || $b === null || $a->id === $b->id || $dismissed->apart($a, $b)) { continue; }
            $order = Rows::survivorOrder($a, $b);
            if ($order === null) { $apart[] = [$a->id, $b->id]; continue; }
            [$keep, $gone] = $order;
            $into[$gone->id] = $keep->id;
            $dismissed->joined($keep, $gone);
            $merges[] = ['keep' => $keep->id, 'merged' => $gone->id, 'via' => $p['via'], 'similarity' => $p['similarity'],
                'identities' => [self::identity($keep, $idField), self::identity($gone, $idField)], 'hosts' => [self::hosts($keep), self::hosts($gone)],
                'keys' => [], 'locality' => [$index->localityOf($keep), $index->localityOf($gone)]];
            unset($current[$gone->id]);
            $current[$keep->id] = $policy->absorb($keep, $gone);
        }
        return [$merges, $current, ''];
    }

    /**
     * One replay of $rows in their order: [the merges found, the pairs marks keep apart, the rows
     * as they stand after those merges, the index, whether it went to the last row]. Two rows the
     * person dismissed as a pair are never merged; once $deadline (hrtime) passes it stops between two rows.
     *
     * @param list<DatasetRow> $rows
     * @return array{0: list<array>, 1: list<array{0: string, 1: string}>, 2: array<string, DatasetRow>, 3: EntityIndex, 4: bool}
     */
    private function replay(array $rows, \App\Lib\Harvester\Domain\Dataset $ds, MergePolicy $policy, ?string $idField, DismissedPairs $dismissed, ?int $deadline = null): array
    {
        // Strong keys and the user's own duplicate key only: a synthesized one never re-merges stored rows.
        // The search's kind words tell no one name from another ("Geranium Restaurant" is "Geranium"), and a row naming no place
        // is in the search's city (SearchContext).
        $index = EntityIndex::emptyFor($rows, $ds->schema, $ds->sources['serp_location'] ?? null, $ds->dedupKeyUserSet ? $ds->dedupKey : [], $ds->dedupKeyUserSet,
            SearchContext::with($this->genericTokens, $ds->sources));
        $normalizer = $index->normalizer();

        /** @var array<string, DatasetRow> $current the rows as they stand once the planned merges are made */
        $current = [];
        $merges = [];
        $apart = [];
        foreach ($rows as $i => $row) {
            if ($deadline !== null && $i % 25 === 0 && hrtime(true) > $deadline) {
                return [$merges, $apart, $current, $index, false];
            }
            $m = $index->match($row->fields, self::sightingsOf($row), $row->fieldSources);
            // The best row it is that the marks let it merge into: a row the marks keep apart from it (a cut row, against a row
            // the person sees) is noted, and the next row it is tried (two results that are one entity merge, whatever a cut
            // third says).
            $target = null;
            $order = null;
            foreach ($m->kind === MatchResult::MERGE ? [(string) $m->rowId, ...array_map('strval', $m->possibleDuplicates)] : [] as $rid) {
                $t = $current[$rid] ?? null;
                if ($t === null) { continue; }
                // The person dismissed this pair (Review on the workbook's line): two entities, whatever they share.
                if ($dismissed->apart($t, $row)) { continue; }
                $order = Rows::survivorOrder($t, $row);
                if ($order !== null) { $target = $t; break; }
                $apart[] = [$t->id, $row->id];
            }
            if ($target === null || $order === null) {
                $current[$row->id] = $row;
                $index->addRow($row);
                continue;
            }
            [$keep, $gone] = $order;
            $keys = static fn(DatasetRow $r): EntityKeys => EntityKeys::of($r->fields, $ds->schema, $normalizer, $index->dedupSpec(), $r->fieldSources);
            $agreeing = [];
            foreach ($keys($keep)->agreeingKinds($keys($gone)) as $kind) {
                foreach (array_intersect($keys($keep)->strong[$kind] ?? [], $keys($gone)->strong[$kind] ?? []) as $v) { $agreeing[] = "$kind $v"; }
            }
            $merges[] = [
                'keep' => $keep->id,
                'merged' => $gone->id,
                'via' => (string) $m->via,
                'identities' => [self::identity($keep, $idField), self::identity($gone, $idField)],
                'hosts' => [self::hosts($keep), self::hosts($gone)],
                'keys' => $agreeing,
                'locality' => [$index->localityOf($keep), $index->localityOf($gone)],
            ];
            $merged = $policy->absorb($keep, $gone);
            $dismissed->joined($keep, $gone);
            $index->forget($gone->id);
            unset($current[$gone->id]);
            $current[$keep->id] = $merged;
            $index->addRow($merged);
        }

        return [$merges, $apart, $current, $index, true];
    }

    /** @return list<array> the row's first source and every listing it was seen on */
    private static function sightingsOf(DatasetRow $row): array
    {
        return array_values(array_filter(array_merge([$row->source], $row->sources), 'is_array'));
    }

    private static function identity(DatasetRow $row, ?string $field): string
    {
        $v = $field !== null ? ($row->fields[$field] ?? '') : '';
        return is_scalar($v) ? (string) $v : '';
    }

    /** @return list<string> */
    private static function hosts(DatasetRow $row): array
    {
        $out = [];
        foreach (self::sightingsOf($row) as $s) {
            $h = strtolower((string) ($s['host'] ?? '') ?: (string) (parse_url((string) ($s['url'] ?? ''), PHP_URL_HOST) ?: ''));
            $h = str_starts_with($h, 'www.') ? substr($h, 4) : $h;
            if ($h !== '') { $out[$h] = true; }
        }
        return array_keys($out);
    }
}
