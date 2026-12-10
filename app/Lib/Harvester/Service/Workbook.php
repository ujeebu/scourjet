<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Clock;
use App\Lib\Harvester\Steering\SteeringNotes;
use App\Lib\Harvester\Domain\{Dataset, DatasetRow, Run, SearchState, TimeLimit};
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Service\Spend\{LimitDecision, PlanEstimate, PlanEstimator, RetryCost, SpendCopy, SpendLedger, SpendPricing, SpendRoot, SpendSummary};

/**
 * What the workbook screen shows for a dataset: its grid rows (in arrival order) and the
 * state view model behind the pill, the activity line and the strip. Shared by the page
 * render and the search stream, so a reload and a live update always agree.
 *
 * Datasets created before searches existed ($ds->search === []) read like SearchListing
 * reads them: Running while their latest run is running/queued, otherwise Done, with no
 * stop reason (so no strip).
 */
final class Workbook
{
    /** @var array<string, LogRedactor> dataset id => the redactor its lines are shown through */
    private array $redactors = [];

    /** @var \Closure(): SpendPricing the price spend is shown at, asked once a state() (a render, a stream's frame) */
    private readonly \Closure $pricing;

    /** The cost lines the spend is read from, kept for this workbook's life (a request, a stream). */
    private readonly SpendLedger $ledger;
    /** The plan card's estimate: the card, the plan-ready line and the strip's run line say its words (SpendRoot). */
    private readonly PlanEstimator $estimator;

    /**
     * @param ?\Closure(): SpendPricing $pricing the pricing source; null: the composition root's (SpendRoot::pricing)
     * @param ?SpendLedger $ledger the spend's cost lines; null: the composition root's (SpendRoot::ledger)
     */
    public function __construct(private readonly RunService $svc, ?\Closure $pricing = null, ?SpendLedger $ledger = null, ?PlanEstimator $estimator = null)
    {
        $this->pricing = $pricing ?? SpendRoot::pricing();
        $this->ledger = $ledger ?? SpendRoot::ledger($svc);
        $this->estimator = $estimator ?? SpendRoot::planEstimator();
    }

    /** @return list<string> schema field names, in schema order */
    public static function columns(Dataset $ds): array
    {
        $out = [];
        foreach ($ds->schema as $f) {
            $n = trim((string) ($f['name'] ?? ''));
            if ($n !== '') { $out[] = $n; }
        }
        return $out === [] ? ['name'] : $out;
    }

    /** @return list<string> columns the user hid from the grid (output.hidden_columns), still in the schema */
    public static function hidden(Dataset $ds): array
    {
        $names = self::columns($ds);
        $hidden = array_map('strval', (array) ($ds->output['hidden_columns'] ?? []));
        return array_values(array_filter($names, static fn(string $c): bool => in_array($c, $hidden, true)));
    }

    /**
     * Whether the user hid the read-only Sources count column. It is not a schema field, so it
     * is stored as its own flag (output.sources_hidden) rather than in output.hidden_columns,
     * where a user column could share its name.
     */
    public static function sourcesHidden(Dataset $ds): bool
    {
        return !empty($ds->output['sources_hidden']);
    }

    /**
     * What the grid's header shows, as one value: the named columns in schema order, the hidden
     * ones and whether Sources shows. The header carries it (tr.letters data-sig, _column_menu) and
     * the page's stream is given it back, so a change to the dataset's columns made anywhere else (the
     * planner writing a new search's columns, a pass adding the request's own, another tab) makes
     * the page render its header and rows again instead of streaming rows the header has no names for.
     */
    public static function headSig(Dataset $ds): string
    {
        $named = array_values(array_filter($ds->schema, static fn($f): bool => trim((string) ($f['name'] ?? '')) !== ''));
        return md5((string) json_encode([array_column($named, 'name'), self::hidden($ds), !self::sourcesHidden($ds)]));
    }

    /** "phone_number" -> "Phone number". */
    public static function label(string $field): string
    {
        return ucfirst(str_replace('_', ' ', $field));
    }

    /** A column's label inside a sentence: "their deadline is outside..." (an acronym kept: "their URL"). */
    public static function labelInSentence(string $field): string
    {
        $label = self::label($field);
        return preg_match('/^[A-Z][a-z]/', $label) === 1 ? lcfirst($label) : $label;
    }

    /** Spreadsheet column letter for a 0-based index: 0 -> A, 25 -> Z, 26 -> AA. */
    public static function letter(int $i): string
    {
        $s = '';
        for ($n = $i + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $s = chr(65 + ($n - 1) % 26) . $s;
        }
        return $s;
    }

    /**
     * True when every column of $columns has a value its page showed (an unverified value never makes a row complete): the
     * grid row's `complete`, without building the row (the counts and the feed ask it of every row on each read).
     *
     * @param list<string> $columns all schema columns
     */
    public static function complete(DatasetRow $r, array $columns): bool
    {
        foreach ($columns as $c) {
            if (self::cell($r->fields[$c] ?? null) === '' || !RowPages::isVerified($r, $c)) { return false; }
        }
        return true;
    }

    /**
     * One grid row as plain strings: the stream's `rows` payload and the `_grid_row` input.
     *
     * Hidden columns are left out of `cells` but still count toward `complete`.
     *
     * `sources` is the Sources column's count (the listings the row was seen on; a row saved
     * before sources were recorded counts its first sighting), or null when that column is
     * hidden. `cell_sources` runs parallel to the shown cells, plus one entry for the Sources
     * cell when shown: the distinct [host, url] pairs behind that cell's current value (for a
     * Sources cell, the row's listings). The cell bar reads it; [] means "use the row source".
     * `note`, only on a row the person wrote a steering note about (its ✎: RowNotes), is their words.
     * `level` ('partly'), `unconfirmed` and `unconfirmed_said`, only on a partly confirmed row (RowConfirmation).
     *
     * @param list<string> $columns all schema columns
     * @param list<string> $hidden  columns the grid doesn't show
     * @return array{id:string, cells:list<string>, complete:bool, source_url:string, source_host:string, state:string, reason:string, sources:?int, cell_sources:list<list<array{0:string,1:string}>>, cell_flags?: list<list<string>>, note?: string}
     */
    public static function gridRow(DatasetRow $r, array $columns, array $hidden = [], bool $showSources = true): array
    {
        $cells = [];
        $cellSources = [];
        $cellFlags = [];
        $complete = self::complete($r, $columns);
        foreach ($columns as $c) {
            $v = self::cell($r->fields[$c] ?? null);
            if (!in_array($c, $hidden, true)) {
                $cells[] = $v;
                $behind = $v === '' ? [] : array_filter((array) ($r->fieldSources[$c] ?? []),
                    static fn($e): bool => is_array($e) && self::cell($e['value'] ?? null) === $v);
                $cellSources[] = self::pairs($behind);
                // A value its data API's terms let expire, cleared (data_api_terms): the cell says why it is empty.
                $cellFlags[] = $v === '' && \App\Lib\Engine\DataApi\ValueExpiry::on() && \App\Lib\Engine\DataApi\ValueExpiry::noteOn($r, $c) !== null
                    ? [\App\Lib\Engine\DataApi\ValueExpiry::NOTE] : self::flagsOf($behind);
            }
        }
        $url  = self::cell($r->source['url'] ?? '');
        $host = self::cell($r->source['host'] ?? '');
        if (!preg_match('#^https?://#i', $url)) { $url = ''; }   // only real web links become hrefs
        if ($host === '' && $url !== '') { $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')); }
        $sources = null;
        if ($showSources) {
            $listings = self::pairs($r->sources);
            // Sources are hosts: two pages of one listing are one source.
            $sources = $listings !== [] ? count(array_unique(array_column($listings, 0))) : ($host !== '' || $url !== '' ? 1 : 0);
            $cellSources[] = $listings;
        }
        $code = \App\Lib\Harvester\Feedback\MarkReason::of($r);
        $out = ['id' => $r->id, 'cells' => $cells, 'complete' => $complete,
            'source_url' => $url, 'source_host' => $host, 'state' => $r->reviewState,
            'reason' => self::reason($code, self::cell($r->reviewReason)), 'code' => $code ?? '', 'sources' => $sources, 'cell_sources' => $cellSources];
        if (array_filter($cellFlags) !== []) {
            $out['cell_flags'] = $cellFlags;   // only on a row with a flagged value (the cell bar's hint)
        }
        // A partly confirmed row (RowConfirmation): `level` says so, `unconfirmed` per shown cell its reason or null (a reason of a
        // hidden column on the first cell), `unconfirmed_said` all of them in one line. A confirmed row carries none of them.
        if ($r->reviewState !== 'cut') {
            $shown = array_values(array_filter($columns, static fn(string $c): bool => !in_array($c, $hidden, true)));
            $marks = RowConfirmation::marks($r, $shown);
            if ($marks['said'] !== '') {
                $out['level'] = RowConfirmation::PARTLY;
                $out['unconfirmed'] = $marks['cells'];
                $out['unconfirmed_said'] = $marks['said'];
            }
        }
        // The page's words naming the row a user of the request's subject (buyer_sources), for the cell bar: only on a row that has them.
        if (($evidence = \App\Lib\Harvester\Discovery\BuyerSources::evidence($r)) !== null) { $out['evidence'] = $evidence; }
        // The person's steering note about the row (its ✎, RowNotes): their words, only on a row that has one.
        if (($note = RowNotes::of($r)) !== null) { $out['note'] = $note['text']; }
        // Only on a row with a marked cell: per shown cell, null or {c: reason code, v: the value marked
        // (shown struck through: it is out of the row), to: the column it moved to}. A mark a newer
        // value has superseded is not shown.
        $marks = [];
        foreach ($columns as $c) {
            if (in_array($c, $hidden, true)) { continue; }
            $m = $r->cellMarks[$c] ?? null;
            $marks[] = is_array($m) && isset($m['code']) && \App\Lib\Harvester\Feedback\CellMarks::standing($m)
                ? ['c' => (string) $m['code'], 'v' => (string) ($m['value'] ?? '')] + (isset($m['moved_to']) ? ['to' => (string) $m['moved_to']] : [])
                : null;
        }
        if (array_filter($marks) !== []) {
            $out['cell_marks'] = $marks;
        }
        // Only on a row a refresh changed (the parked refresh_core: Refresh\RefreshSessions): per shown cell, how many versions
        // of its value are kept (0: none), for the cell bar's History.
        $versions = (array) ($r->notes['versions'] ?? []);
        if ($versions !== []) {
            $hist = [];
            foreach ($columns as $c) {
                if (!in_array($c, $hidden, true)) { $hist[] = (int) ($versions[$c] ?? 0); }
            }
            if (array_filter($hist) !== []) { $out['cell_hist'] = $hist; }
        }
        return $out;
    }

    /**
     * A row as an export gives it (the table behind the xlsx file and Copy all, and the csv file): its cells, the page
     * that holds its values as its source (exportSource()), and with $valueSources each cell's own page.
     *
     * `attribution`: the names its values' data APIs ask to be credited by in exports (the parked data_api_terms; '' for none),
     * an export's attribution column when any of its rows has one (exportHeader, exportCells); a share-alike licence with it, and
     * the licence that covers a column mixing a share-alike API's values with other sources' ($marks: ShareAlike::marks).
     *
     * @param list<string> $columns all schema columns
     * @param array<mixed> $schema the dataset's schema (its identity and contact columns break a tie)
     * @param array{mixed?: array<string, string>, from?: array<string, string>} $marks the export's mixed share-alike columns
     * @return array{cells: list<string>, source_host: string, source_url: string, value_sources: list<string>, attribution: string}
     */
    public static function exportRow(DatasetRow $r, array $columns, array $schema, bool $valueSources = false, array $marks = []): array
    {
        $g = self::gridRow($r, $columns);
        [$url, $host] = self::exportSource($r, $columns, $g['cells'], $schema, $g['source_url'], $g['source_host']);
        $own = [];
        if ($valueSources) {
            // Each value's own page: the row's when it holds the value, else the value's first source; none for an empty cell.
            foreach ($columns as $i => $c) {
                $urls = ($g['cells'][$i] ?? '') === '' ? [] : self::valueUrls($r, $c, $g['cells'][$i]);
                $own[] = $urls === [] ? '' : (in_array($url, $urls, true) ? $url : $urls[0]);
            }
        }
        return ['cells' => $g['cells'], 'source_host' => $host, 'source_url' => $url, 'value_sources' => $own,
            'attribution' => self::exportAttribution($r, $columns, $g['cells'], $marks)];
    }

    /**
     * The export's header: the columns, with $confirmed the Confirmed column (an export of all rows: RowConfirmation),
     * source_host and source_url, with $attribution an attribution column (a data API's terms ask it: exportRow), then with
     * $valueSources a <column>_source per column.
     *
     * @param list<string> $columns
     * @return list<string>
     */
    public static function exportHeader(array $columns, bool $valueSources = false, bool $attribution = false, bool $confirmed = false): array
    {
        return array_merge($columns, $confirmed ? [RowConfirmation::EXPORT_COLUMN] : [], ['source_host', 'source_url'], $attribution ? [self::ATTRIBUTION] : [],
            $valueSources ? array_map(static fn(string $c): string => $c . '_source', $columns) : []);
    }

    /** The export's attribution column (exportHeader). */
    public const ATTRIBUTION = 'attribution';

    /**
     * An exported row's cells in the header's order (exportHeader): its values, with $confirmed its Confirmed cell
     * (RowConfirmation::exportCell), its source, with $attribution its attribution, then each value's own page.
     *
     * @param array{cells: list<string>, source_host: string, source_url: string, value_sources: list<string>, attribution?: string} $g exportRow's
     * @return list<string>
     */
    public static function exportCells(array $g, bool $attribution = false, ?string $confirmed = null): array
    {
        return array_merge($g['cells'], $confirmed !== null ? [$confirmed] : [], [$g['source_host'], $g['source_url']], $attribution ? [(string) ($g['attribution'] ?? '')] : [], $g['value_sources']);
    }

    /**
     * The page an export names as a row's source: the one behind most of its exported values (its field sources whose
     * value is the cell's); on a tie, the one holding its identity, then the most contact columns, then the row's own
     * source, then the first seen. A listing that holds none of its values is never named while another page holds
     * one. A row with no recorded per-value sources keeps its own source.
     *
     * @param list<string> $columns
     * @param list<string> $cells
     * @param array<mixed> $schema
     * @return array{0: string, 1: string} url, host
     */
    private static function exportSource(DatasetRow $r, array $columns, array $cells, array $schema, string $rowUrl, string $rowHost): array
    {
        $identity = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schema);
        $contact = [];
        foreach ($schema as $f) {
            [$name, , $role] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            if ($role === 'contact') { $contact[] = $name; }
        }
        $score = [];
        $seen = 0;
        foreach ($columns as $i => $c) {
            $v = $cells[$i] ?? '';
            if ($v === '') { continue; }
            foreach (self::valueUrls($r, $c, $v) as $u) {
                $score[$u] ??= ['values' => 0, 'identity' => 0, 'contact' => 0, 'own' => $u === $rowUrl ? 1 : 0, 'first' => -($seen++)];
                $score[$u]['values']++;
                if ($c === $identity) { $score[$u]['identity'] = 1; }
                if (in_array($c, $contact, true)) { $score[$u]['contact']++; }
            }
        }
        if ($score === []) {
            return [$rowUrl, $rowHost];
        }
        uasort($score, static fn(array $a, array $b): int => array_values($b) <=> array_values($a));
        $url = (string) array_key_first($score);
        $host = '';
        foreach ($r->fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                if (is_array($e) && self::cell($e['url'] ?? '') === $url && self::cell($e['host'] ?? '') !== '') { $host = self::cell($e['host']); break 2; }
            }
        }
        return [$url, $host !== '' ? $host : strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''))];
    }

    /** @return list<string> the distinct web links of the field sources behind column $c's value $v, first seen first */
    private static function valueUrls(DatasetRow $r, string $c, string $v): array
    {
        $out = [];
        foreach ((array) ($r->fieldSources[$c] ?? []) as $e) {
            if (!is_array($e) || self::cell($e['value'] ?? null) !== $v) { continue; }
            $u = self::cell($e['url'] ?? '');
            if (preg_match('#^https?://#i', $u) && !in_array($u, $out, true)) { $out[] = $u; }
        }
        return $out;
    }

    /** A mark's reason as the grid shows it: the code's words, then the user's own when they add to them. */
    private static function reason(?string $code, string $text): string
    {
        if ($code === null || $code === 'other') {
            return $text;
        }
        $label = \App\Lib\Harvester\Feedback\MarkReason::label($code);
        return $text === '' || mb_strtolower($text) === mb_strtolower($label) ? $label : $label . ': ' . $text;
    }

    /**
     * The flags a cell's value carries: those of its sources when every source of it was read
     * with flags (a value also seen without them is not flagged). E.g. possible_premium_relay.
     * `shared` (one host gives the value to several entries) and `practice` (a practice's
     * contact on each of its practitioners) show whenever a source has them.
     *
     * @param array<mixed> $entries the value's field-source entries
     * @return list<string>
     */
    private static function flagsOf(array $entries): array
    {
        $flags = [];
        $named = [];
        $all = true;
        $always = [\App\Lib\Harvester\Attribution\Attribution::SHARED, \App\Lib\Harvester\Attribution\Attribution::PRACTICE, \App\Lib\Harvester\Entity\MergePolicy::DISAGREE];
        foreach ($entries as $e) {
            $f = is_array($e['flags'] ?? null) ? array_map('strval', $e['flags']) : [];
            $named = array_merge($named, array_intersect($always, $f));
            // Sources that disagree on the column (MergePolicy::DISAGREE) doubt no one value: a source flagged only so is plain.
            if (array_diff($f, [\App\Lib\Harvester\Entity\MergePolicy::DISAGREE]) === []) { $all = false; }
            $flags = array_merge($flags, $f);
        }
        // A value one host gives several entries (shared), a practice's contact on each of its
        // practitioners (practice), or a column its sources disagree on, is named so whatever else backs it.
        return array_values(array_unique(array_merge($all ? $flags : [], $named)));
    }

    /**
     * Distinct [host, url] pairs of provenance entries, in first-seen order. The url is kept
     * only when it is a web link; the host falls back to the url's host.
     *
     * @param iterable<mixed> $entries {host, url, ...} records
     * @return list<array{0:string,1:string}>
     */
    private static function pairs(iterable $entries): array
    {
        $out = [];
        $terms = \App\Lib\Engine\DataApi\ApiTerms::on();
        foreach ($entries as $e) {
            if (!is_array($e)) { continue; }
            $url  = self::cell($e['url'] ?? '');
            $host = self::cell($e['host'] ?? '');
            if (!preg_match('#^https?://#i', $url)) { $url = ''; }
            if ($host === '' && $url !== '') { $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')); }
            if ($host === '' && $url === '') { continue; }
            // A data API whose terms ask its name on its values' source (data_api_terms): the pair's third part says it.
            $by = $terms ? self::attributionOf($e, 'cell') : '';
            $out[$host . "\n" . $url] = $by !== '' ? [$host, $url, $by] : ($out[$host . "\n" . $url] ?? [$host, $url]);
        }
        return array_values($out);
    }

    /** The attribution a value's source asks for there (`cell`, `export`: Engine\DataApi\ApiTerms), '' when none. */
    private static function attributionOf(array $e, string $where): string
    {
        // Its attribution, with its share-alike licence when it has one (ApiTerms::credit).
        return \App\Lib\Engine\DataApi\ValueExpiry::apiOf($e)?->terms()->credit($where) ?? '';
    }

    /**
     * The attribution a row's exported values ask for (the parked data_api_terms: a data API whose terms ask its name in the
     * exports, YouTube's), their texts joined; '' when none does (or the switch is off).
     *
     * @param list<string> $columns
     * @param list<string> $cells
     * @param array{mixed?: array<string, string>, from?: array<string, string>} $marks
     */
    private static function exportAttribution(DatasetRow $r, array $columns, array $cells, array $marks = []): string
    {
        if (!\App\Lib\Engine\DataApi\ApiTerms::on()) { return ''; }
        $out = [];
        foreach ($columns as $i => $c) {
            $v = $cells[$i] ?? '';
            if ($v === '') { continue; }
            foreach ((array) ($r->fieldSources[$c] ?? []) as $e) {
                if (is_array($e) && self::cell($e['value'] ?? null) === $v && ($by = self::attributionOf($e, 'export')) !== '') { $out[$by] = true; }
            }
        }
        // A column that mixes a share-alike API's values with other sources' is never silent: its licence covers the column.
        $note = \App\Lib\Engine\DataApi\ShareAlike::note($r, (array) ($marks['mixed'] ?? []), (array) ($marks['from'] ?? []));
        if ($note !== '') { $out[$note] = true; }
        return implode(', ', array_keys($out));
    }

    /** A cell value as display text ('' = missing). Never throws on odd shapes or bad UTF-8. */
    private static function cell(mixed $v): string
    {
        if ($v === null) { return ''; }
        if (is_bool($v)) { return $v ? 'yes' : 'no'; }
        if (is_array($v)) {
            $parts = [];
            foreach ($v as $x) {
                $parts[] = is_scalar($x) || $x === null ? (string) $x
                    : (string) json_encode($x, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
            }
            $v = implode(', ', array_filter($parts, static fn(string $p): bool => trim($p) !== ''));
        }
        return trim(mb_scrub(is_scalar($v) ? (string) $v : '', 'UTF-8'));
    }

    /**
     * Everything one render (or one stream poll) needs, read once.
     *
     * `rev` is the dataset's row rev (RunService::rowRev), read before the rows: every row
     * written with a rev up to it is in `rows` (the repository writes the row before the
     * counter).
     *
     * `tombstones` are the rows a merge removed (RunService::tombstones), read after the rows; a
     * row both read and since removed counts as a row in this snapshot.
     *
     * `events` are the current pass's, each message as a person may see it (LogRedactor).
     *
     * @return array{dataset:Dataset, columns:list<string>, hidden:list<string>, showSources:bool, rev:int, rows:list<DatasetRow>, tombstones:array<string, array{merged_into:string, rev:int, cycle:int}>, pass:?Run, events:list<array>, state:array}
     */
    public function snapshot(string $datasetId): array
    {
        $ds   = $this->svc->getDataset($datasetId);
        $rev  = $this->svc->rowRev($datasetId);
        $rows = $this->rows($datasetId);
        $tombstones = array_diff_key($this->svc->tombstones($datasetId), array_flip(array_map(static fn(DatasetRow $r): string => $r->id, $rows)));
        $runs = $this->svc->runs($datasetId);   // newest first
        $pass = $this->currentPass($ds, $runs);
        $events = $pass !== null ? array_map(static fn($e) => $e->toArray(), $this->svc->runEvents($pass->id, 0)) : [];
        // The lines as a page shows them (the status line's latest step, the stream's activity): the
        // same LogRedactor as Details, Log, made once a snapshot's dataset (a stream polls again).
        if ($events !== []) {
            $redactor = $this->redactors[$ds->id] ??= LogRedactor::forViewer($ds);
            $events = array_map(static fn(array $e): array => ['message' => $redactor->line((string) ($e['message'] ?? ''))] + $e, $events);
        }
        return [
            'dataset' => $ds,
            'columns' => self::columns($ds),
            'hidden'  => self::hidden($ds),
            'showSources' => !self::sourcesHidden($ds),
            'rev'     => $rev,
            'rows'    => $rows,
            'tombstones' => $tombstones,
            'pass'    => $pass,
            'events'  => $events,
            'state'   => $this->state($ds, $rows, $pass, $events === [] ? null : end($events), $events, $runs),
        ];
    }

    /**
     * Every row of the dataset, cut ones included, in arrival order. Cycles only grow and row
     * ids sort by arrival within a pass, so a new row always lands at the end.
     *
     * @return list<DatasetRow>
     */
    public function rows(string $datasetId): array
    {
        return self::arrivalOrder($this->svc->rows($datasetId, ['includeCut' => true]));
    }

    /**
     * The workbook stream's row cursor for a snapshot: its rows and the rows merges removed, all
     * of which arrived once (a removed row keeps its place in the arrival order).
     */
    public static function cursorCount(array $snap): int
    {
        return count($snap['rows']) + count($snap['tombstones'] ?? []);
    }

    /**
     * @param list<DatasetRow> $rows
     * @return list<DatasetRow> sorted by (cycle, id), the order rows arrived in
     */
    public static function arrivalOrder(array $rows): array
    {
        usort($rows, static fn(DatasetRow $a, DatasetRow $b): int => self::arrivalCompare($a->cycle, $a->id, $b->cycle, $b->id));
        return $rows;
    }

    /**
     * Arrival order: by cycle, then by id compared as text. Never `<=>` on the ids: a hex id of
     * digits around one "e" ("6605187966e21654") is a numeric string, and `<=>` compares two
     * numeric strings as numbers, so it would sort after every later row and move the stream's
     * count cursor.
     */
    public static function arrivalCompare(int $cycleA, string $idA, int $cycleB, string $idB): int
    {
        return ($cycleA <=> $cycleB) ?: strcmp($idA, $idB);
    }

    /** Start over's confirm text for the dataset, or null when it is not offered (see startOver). */
    public function startOverConfirm(string $datasetId): ?string
    {
        $ds = $this->svc->getDataset($datasetId);
        if ($ds->search === []) { return null; }
        $found = count(array_filter($this->svc->rows($datasetId, ['includeCut' => true]), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        return $this->startOver($ds, SearchState::fromArray($ds->search), $this->currentPass($ds), $found);
    }

    /**
     * What "Stop and start over with it" deletes and costs (Apply this change), while a pass runs:
     * the rows found so far (cut ones aside) and the first pass's estimate, as Start over says them.
     * [the option's warning, the confirm asked once Apply is pressed (Start over's own)].
     *
     * @return array{0: string, 1: string}
     */
    public function restartWords(string $datasetId): array
    {
        $found = count(array_filter($this->svc->rows($datasetId, ['includeCut' => true]), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $credits = $this->firstPassCredits($datasetId);
        return [SearchCopy::startOverWarning($found, $credits), SearchCopy::startOverConfirm($found, $credits)];
    }

    /** A new search's first pass, in credits (hosted: scraping plus AI as one number); null when not estimated. */
    private function firstPassCredits(string $datasetId): ?int
    {
        try { $est = $this->svc->passEstimate($datasetId, true); } catch (\Throwable) { $est = null; }
        if ($est === null) { return null; }
        return \App\Lib\Account\CostDisplay::hosted()
            ? (\App\Lib\Account\CostDisplay::totalCredits((float) $est['credits'], (float) ($est['llm_usd'] ?? 0)) ?? (int) round((float) $est['credits']))
            : (int) round((float) $est['credits']);
    }

    /**
     * Start over's confirm text, or null when it is not offered: a legacy dataset, a pass running or
     * being planned, or no approved plan to run again. The credits are the first pass's estimate
     * (Estimates::passEstimate for a new search); hosted, scraping plus AI as one number.
     */
    private function startOver(Dataset $ds, ?SearchState $s, ?Run $pass, int $rows): ?string
    {
        // A legacy dataset (no search, its runs from before searches) is never offered it; one with no search and no run is
        // (a Start over that died between its wipe and its begin).
        if (($s === null && $pass !== null) || !RunCoordinator::canStartOver($s) || ($pass !== null && in_array($pass->status->value, ['running', 'queued'], true))
            || $this->svc->approvedPlan($ds->id) === null) {
            return null;
        }
        return SearchCopy::startOverConfirm($rows, $this->firstPassCredits($ds->id));
    }

    /** The newest pass of this dataset's current search (legacy datasets: the newest run). */
    /** @param list<Run>|null $runs the dataset's runs, newest first (null: read them) */
    private function currentPass(Dataset $ds, ?array $runs = null): ?Run
    {
        return self::passOf($ds, $runs ?? $this->svc->runs($ds->id));
    }

    /**
     * The pass going on now that the page follows live (state()'s live pass, for snapshot()'s pass): the current search's
     * newest pass while the search runs and the pass runs or waits in the queue; before searches, the newest run while it
     * does. Null otherwise. Details, Runs reads it so its figures are the command center's (RunGroups).
     *
     * @param list<Run> $runs the dataset's runs, newest first
     */
    public static function livePass(Dataset $ds, array $runs): ?Run
    {
        $pass = self::passOf($ds, $runs);
        if ($pass === null || !in_array($pass->status->value, ['running', 'queued'], true)) { return null; }
        return $ds->search === [] || ($ds->search['status'] ?? null) === 'running' ? $pass : null;
    }

    /** The current search's newest pass (a dataset from before searches: its newest run). @param list<Run> $runs newest first */
    private static function passOf(Dataset $ds, array $runs): ?Run
    {
        if ($ds->search === []) { return $runs[0] ?? null; }
        $searchId = (string) ($ds->search['id'] ?? '');
        foreach ($runs as $r) {
            if (($r->summary['search_id'] ?? null) === $searchId) { return $r; }
        }
        return null;
    }

    /**
     * The plan-ready card (a pass waits on Proceed: SearchLoop's `review` pending): what the search
     * looks for, how it searches, what the pass is expected to take, and whether the workspace starts
     * right away. Null otherwise. Its price is the one spend truth's, in the edition's units ($spend:
     * SpendSummary::view's nextPrice, and nextAbout with its "about"), as the header says the next run;
     * the plan card's estimate (the price, the rows expected, a row's cost, what finishing takes) is one
     * calculation of it (PlanEstimate).
     *
     * @param array<string,mixed> $spend SpendSummary::view()
     * @return array<string,mixed>|null
     */
    private function ready(Dataset $ds, ?SearchState $s, array $spend, SpendSummary $summary, array $runs = [], int $found = 0): ?array
    {
        if ($s === null || $s->status !== 'waiting' || empty($s->pending['review'])) { return null; }
        return $this->readyFor($ds, $s, $s->pending, $spend, $summary, $runs, $found);
    }

    /**
     * The plan-ready card of the pending entry $p (ready(): the one the search waits on; while its first look runs, the card's
     * entry for the run after it, FirstLook). @param array<string, mixed> $p @param array<string, mixed> $spend
     * @return array<string, mixed>
     */
    private function readyFor(Dataset $ds, SearchState $s, array $p, array $spend, SpendSummary $summary, array $runs, int $found): array
    {
        try { $plan = $this->svc->approvedPlan($ds->id); } catch (\Throwable) { $plan = null; }
        $queries = array_values(array_filter(array_map('strval', (array) ($plan?->body['queries'] ?? []))));
        $hosts = [];
        foreach ((array) ($plan?->body['seeds'] ?? []) as $seed) {
            $host = (string) (parse_url((string) $seed, PHP_URL_HOST) ?: '');
            $host = (string) preg_replace('/^www\./', '', strtolower($host));
            if ($host !== '' && !in_array($host, $hosts, true)) { $hosts[] = $host; }
        }
        $price = (string) ($spend['nextPrice'] ?? '');
        // The rows it divides by: what this search's runs measured, else the plan's guess, never more than are still wanted,
        // and of the share of the work the run reads before its time limit (Estimates: to_finish.in_time, 1 for all of it).
        $maxRows = (int) (SearchState::rowLimit($s->limits) ?? 0);   // 0: lifted (SearchState::NO_ROW_LIMIT)
        $wanted = $maxRows > 0 ? max(0, $maxRows - $found) : null;
        $share = max(0.0, min(1.0, (float) ($p['to_finish']['in_time'] ?? 1.0)));
        $supply = Spend\ExpectedRows::of((array) ($plan?->feasibility['supplyRange'] ?? []), Spend\ExpectedRows::measured($runs, $summary),
            $summary->finish ?? $summary->next, $summary->finish !== null ? max(1, (int) ($p['to_finish']['passes'] ?? 1)) : 1,
            $wanted, $share);
        $estimate = $this->estimator->card($summary, $p, $supply + ['share' => $share]);
        return [
            'step'     => (string) ($p['step'] ?? 'Pass 1'),
            'request'  => $ds->objective !== '' ? $ds->objective : $ds->name,
            'columns'  => array_map([self::class, 'label'], array_values(array_diff(self::columns($ds), self::hidden($ds)))),
            'searches' => count($queries),
            'sources'  => $hosts,
            // What the run it starts is expected to take, as the header's estimate says it: "300 credits and $0.21 of AI",
            // "3,217 credits (about $0.77)", with its "about" where it reads ("about 3,217 credits ..."); '' when not estimated.
            'price'    => $price,
            'about'    => (string) ($estimate['about'] ?? $spend['nextAbout'] ?? ''),
            'seconds'  => $price !== '' ? (float) ($estimate['seconds'] ?? $p['est_seconds'] ?? 0) : null,
            // The plan card's estimate, one calculation (the estimator's): the price, the rows expected and a row's cost,
            // what finishing takes. The plan-ready line and the strip's run line say its price too (state()).
            'estimate' => $estimate,
            // What planning used, charged when it was done whether the person proceeds or not (SpendCopy::planningUsed).
            'planning' => Spend\SpendCopy::planningUsed($summary),
            'crosses'  => $p['crosses'] ?? null,
            // The run likely stops at its time limit before its row target (the plan card says it under the limit), '' when not.
            'timeStop' => self::timeStop($share, $supply, $wanted, $maxRows),
            // Finishing takes more than the search's credit limit allows (in the credits the limit counts): the card says it stops
            // there to ask, and offers the limit finishing takes, at one click (PlanCard's 'credits'). Null when it fits.
            'creditStop' => $this->creditStop($ds, $s, $p, $summary),
            'limit'    => (int) ($s->limits['ask_credits'] ?? 0),
            'rightAway' => SearchLoop::startsRightAway(new \App\Lib\Settings\SettingsStore(), $ds->workspaceId),
        ];
    }

    /**
     * The credit limit the search stops at to ask, before it finishes (Estimates: to_finish.within_limits false, and what it spent
     * with what finishing takes, as the limit counts them, past its cap): [cap, the limit finishing takes, rounded up to 500
     * credits under 10,000 and to 1,000 above]. Null when finishing fits, when time is what stops it, or with no finish figure.
     * @param array<string, mixed> $p @return array{cap: int, to: int}|null
     */
    private function creditStop(Dataset $ds, SearchState $s, array $p, SpendSummary $summary): ?array
    {
        $cap = (int) (SearchLoop::budgeted($s->limits)['max_credits'] ?? 0);
        if (($p['to_finish']['within_limits'] ?? true) || $summary->finish === null || $summary->finish->unpriced || $cap <= 0) { return null; }
        try { $spent = (float) ($this->svc->searchLoop()?->limitCredits($ds)->spent($ds, $s) ?? $s->credits); } catch (\Throwable) { $spent = $s->credits; }
        $need = $spent + $summary->finish->credits;
        if ($need <= $cap) { return null; }
        $step = $need < 10000 ? 500 : 1000;
        return ['cap' => $cap, 'to' => (int) (ceil($need / $step) * $step)];
    }

    /**
     * The three limits the person sets (rows, credits, time) against what this start of the search used, for the command
     * center's gauges: the time bar on its top line and the meters in its spend popover. Credits count as the search's
     * credit limit counts them (LimitCredits: hosted the AI too), against the budget it asks at. Null before it ran.
     *
     * @return array{rows: array{int, int}, credits: array{float, int}, time: array{int, int}}|null
     */
    private function gauges(Dataset $ds, ?SearchState $s, int $elapsed): ?array
    {
        if ($s === null || ($s->passes === 0 && $elapsed === 0)) { return null; }
        $l = SearchLoop::budgeted($s->limits);
        try { $spent = (float) ($this->svc->searchLoop()?->limitCredits($ds)->spent($ds, $s) ?? $s->credits); } catch (\Throwable) { $spent = $s->credits; }
        return [
            // A limit the person lifted has no gauge (0: the command center leaves it out); time always has one.
            'rows'    => [(int) ($s->kept ?? $s->rows), (int) (SearchState::rowLimit($l) ?? 0)],
            'credits' => [$spent, SearchState::creditsLimited($l) ? (int) ($l['ask_credits'] ?? $l['max_credits'] ?? 0) : 0],
            'time'    => [$elapsed, (int) ($l['max_seconds'] ?? 0)],
        ];
    }

    /**
     * The plan card's line under the time limit when the run likely stops there before its row target: the share of its work
     * it reads in its time is below 1, and the rows of that share ($supply, ExpectedRows) fall short of the rows still wanted
     * (or none are expected to be said). '' otherwise.
     * @param array{min?: int, max?: int} $supply
     */
    private static function timeStop(float $share, array $supply, ?int $wanted, int $maxRows): string
    {
        if ($share >= 1.0) { return ''; }
        if ($wanted !== null && isset($supply['max']) && (int) $supply['max'] >= $wanted) { return ''; }   // it likely reaches them first
        return 'Likely to stop at the limit, before ' . ($maxRows > 0 ? number_format($maxRows) . ($maxRows === 1 ? ' row.' : ' rows.') : 'it finishes.');
    }

    /**
     * A plan's estimated cost a row as Setup says it beside its credits a run: those credits over the rows it expects,
     * "about 0.5 to 1.2 credits a row" (the plan card's one calculation, PlanEstimate). Null when either is unknown.
     *
     * @param array<string,mixed> $creditEstimate PlanVersion::$creditEstimate
     * @param array<string,mixed> $supply         the feasibility's supplyRange (min, max)
     */
    public static function plannedPerRow(array $creditEstimate, array $supply): ?string
    {
        return PlanEstimate::perRowWords((float) ($creditEstimate['perCycle'] ?? 0), (int) ($supply['min'] ?? 0), (int) ($supply['max'] ?? 0));
    }

    /** The AI a waiting search's "ask before more AI" limit counts, as SearchLoop::aiSpent does: its passes' and its actions'. */
    private function aiSpent(Dataset $ds, SearchState $s): float
    {
        if ($s->status !== 'waiting') { return 0.0; }
        try { return $s->aiUsd() + $this->svc->actionAiUsd($ds->id, $s->id); } catch (\Throwable) { return $s->aiUsd(); }
    }

    /**
     * What the search's next run is expected to take (Retry's): the one estimate the decision and the plan-ready card say too
     * (Estimates::nextRun), null when it can't be worked out. @return array<string,mixed>|null
     */
    private function nextPassEstimate(Dataset $ds): ?array
    {
        try { return $this->svc->nextRunEstimate($ds->id); } catch (\Throwable) { return null; }
    }

    /** The next state() reads the spend's cost lines again (a test that writes cost lines between two snapshots). */
    public function forgetSpent(): void
    {
        $this->ledger->forget();
    }

    /** The run the self-check followed, by its number on screen (its search's first, a first look aside), null when that run is not there. @param list<Run> $runs */
    private static function selfCheckRun(Dataset $ds, array $runs): ?int
    {
        return AdjustedRules::place((string) ($ds->stats['self_check']['search_id'] ?? ''), $runs)['after'];
    }

    /** @return ?array{note: string, key: string, dismissed: bool} what the marks' reading left out, null when nothing */
    private static function steeringSaid(Dataset $ds): ?array
    {
        $s = (array) ($ds->stats['steering_said'] ?? []);
        $note = trim((string) ($s['note'] ?? ''));
        if ($note === '') { return null; }
        $key = 'steering:' . substr(md5($note . (string) ($s['at'] ?? '')), 0, 12);
        return ['note' => $note, 'key' => $key, 'dismissed' => self::dismissed($ds, $key)];
    }

    /** @return ?array{note: string, key: string} the steering read again from the person's own marks, null when not or dismissed */
    private static function relearned(Dataset $ds): ?array
    {
        $at = (string) ($ds->stats['steering_relearned']['at'] ?? '');
        if ($at === '') { return null; }
        $key = 'relearned:' . preg_replace('/[^0-9]/', '', $at);
        if (self::dismissed($ds, $key)) { return null; }
        return ['key' => $key, 'note' => 'Your steering was read again from your own marks and notes: rows the engine cut by itself no longer count as yours. '
            . 'If the search still goes the wrong way, Start over clears its steering and its marks.'];
    }

    /** The decision notices the person dismissed with OK (Dataset::$output['dismissed'], per search). */
    public static function dismissed(Dataset $ds, string $key): bool
    {
        return in_array($key, array_map('strval', (array) ($ds->output['dismissed'] ?? [])), true);
    }

    /**
     * The `_state` view model.
     *
     * @param list<DatasetRow> $rows  all rows, cut included
     */
    /**
     * @param list<array<string,mixed>> $events the current pass's events (the live spend)
     * @param list<Run>|null $runs the dataset's runs, newest first (null: read them): the run numbers on screen
     */
    public function state(Dataset $ds, array $rows, ?Run $pass, ?array $lastEvent, array $events = [], ?array $runs = null): array
    {
        $runs ??= $this->svc->runs($ds->id);
        $legacy = $ds->search === [];
        if ($legacy) {
            $live    = $pass !== null && in_array($pass->status->value, ['running', 'queued'], true);
            $status  = $live ? 'running' : 'done';
            $s       = null;
            $credits = (float) ($ds->stats['credits'] ?? 0);
            $passes  = 0;
        } else {
            $s       = SearchState::fromArray($ds->search);
            $status  = $s->status;
            $credits = $s->credits;
            $passes  = $s->passes;
        }

        $count = 0;
        $complete = 0;
        $cut = 0;
        // The rows in the table that are confirmed (RowConfirmation): the toolbar says "33 rows · 8 confirmed".
        $confirmed = 0;
        $completeConfirmed = 0;
        $columns = self::columns($ds);
        // The names of the rows in the table: a partly confirmed row is followed to its own page as a lead too, never named a
        // lead that is no row (the leads notice).
        $identity = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($ds->schema) ?? '';
        $named = [];
        foreach ($rows as $r) {
            if ($r->reviewState === 'cut') { $cut++; continue; }
            $count++;
            if (is_scalar($r->fields[$identity] ?? null) && ($k = \App\Lib\Harvester\Campaign\LeadBook::key((string) $r->fields[$identity])) !== '') { $named[$k] = true; }
            $isConfirmed = RowConfirmation::confirmed($r);
            $isComplete = self::complete($r, $columns);
            if ($isConfirmed) { $confirmed++; }
            if ($isComplete) { $complete++; }
            if ($isComplete && $isConfirmed) { $completeConfirmed++; }
        }
        $active = in_array($status, ['planning', 'running'], true);
        $zero   = $status === 'done' && $rows === [];

        $passLive = $status === 'running' && $pass !== null && in_array($pass->status->value, ['running', 'queued'], true);
        $elapsed  = $s?->activeSeconds ?? 0;
        $passStart = null;   // the live pass's start (epoch): the page ticks the elapsed time from it
        if ($passLive && $pass->startedAt && ($t = strtotime($pass->startedAt, Clock::now())) !== false) {
            $elapsed += max(0, Clock::now() - $t);
            $passStart = $t;
        }
        // The one spend truth (SpendSummary): the header's line, each run block's figure, the next run's estimate (the plan
        // card's and the decision's too) and the cost a row, from the ledger and the live pass's own events, priced once.
        $pricing = ($this->pricing)();
        $summary = SpendSummary::forDataset($this->ledger, $ds, $runs, $pricing, $events, $passLive ? $pass->id : null);
        // Each run's new rows as the table has them (ResultRows): never the leads held past the row limit, nor the rows cut.
        $spend = $summary->view($count, ResultRows::perRun($runs, $rows));
        $ready = $this->ready($ds, $s, $spend, $summary, $runs, $count);
        // While a plan waits with the card's estimate, the strip's estimate line says the card's price (one estimator).
        if (is_array($ready['estimate'] ?? null)) { $spend['next'] = SpendCopy::nextLabel($summary->nextRun) . $ready['estimate']['about']; }
        // The search's first look (FirstLook) as the plan card shows it: offered, running (the card's estimate for the run after
        // it), or its rows once it ended; null when there is nothing to show.
        $spendOf = static function (array $ids) use ($summary): string {
            $f = null;
            foreach ($ids as $id) { if (isset($summary->runs[$id])) { $f = $f === null ? $summary->runs[$id] : $f->plus($summary->runs[$id]); } }
            return $f !== null ? SpendCopy::figure($f, $f->live) : '';
        };
        $look = FirstLook::view($s, $rows, $columns, self::hidden($ds), $spendOf,
            fn(array $p): array => $this->readyFor($ds, $s, $p, $spend, $summary, $runs, $count));
        // Offered or running, the card states the look's bound in its cost words (FirstLook::limitsSaid, at this render's price).
        if ($look !== null && in_array($look['state'], [FirstLook::OFFERED, FirstLook::RUNNING], true)) {
            $look['limits'] = FirstLook::limitsSaid($pricing);
            $look['offer'] = FirstLook::offerSaid($pricing);
        }

        $step = $status === 'planning' ? SearchCopy::planStep($s?->planner['stage'] ?? null) : null;
        $updatedTs = (string) ($lastEvent['ts'] ?? '');
        $activity = match ($status) {
            'planning' => $step['label'],
            'running'  => !$passLive && $s?->queued !== null ? SearchCopy::queued((string) ($s->queued['by'] ?? 'server'),
                    (string) ($s->queued['by'] ?? '') === 'account' ? (int) ($this->svc->searchLoop()?->slots()?->perAccount ?? 0) : 0, $passes > 0)
                : ($lastEvent !== null && trim((string) $lastEvent['message']) !== ''
                ? (($lastEvent['type'] ?? '') === 'notice' ? SearchCopy::notice((string) $lastEvent['message']) : SearchCopy::runWords(trim((string) $lastEvent['message'])))
                : ($passes === 0 ? 'starting the first run' : 'starting the next run')),
            'paused'   => 'paused',
            'waiting'  => $ready !== null ? 'review the plan, then Proceed' : 'waiting for you',
            'done'     => 'finished',
            default    => 'stopped',
        };

        // The run on screen: the engine's pass by its number (its cycle, counted across the dataset), with the run
        // that comes next while the search plans, starts, queues or waits for the person's OK.
        $latest = $runs !== [] ? max(array_map(static fn(Run $r): int => $r->cycle, $runs)) : 0;
        $runNo = match (true) {
            $legacy => $latest > 0 ? $latest : null,
            // Before the run, its first looks aside (FirstLook): a look is no run of its own, and the run has no number yet.
            FirstLook::running($s) || (FirstLook::looked($s) && in_array($status, ['planning', 'waiting'], true) && FirstLook::onlyLooks($runs)) => null,
            $passLive => $pass->cycle,
            in_array($status, ['planning', 'running', 'waiting'], true) => $latest + 1,
            default => $latest > 0 ? $latest : null,
        };
        $notes = array_map(static fn(array $n): array => $n + ['status' => SteeringNotes::status($n)], $this->svc->steeringNotes($ds->id));
        $proposals = StrategyProposals::betweenRuns() ? $this->svc->openProposals($ds->id) : [];
        $nextRun = $passLive ? $pass->cycle + 1 : $latest + 1;

        $vm = [
            'datasetId'  => $ds->id,
            'exportName' => SearchCopy::exportFileName($ds, $ds->id),
            'status'     => $status,
            'pill'       => $ready !== null ? 'Plan ready' : (!$passLive && $s?->queued !== null ? 'Queued' : SearchCopy::pill($status)),
            'pillClass'  => SearchCopy::pillClass($status, $s?->error !== null),
            'active'     => $active,
            'legacy'     => $legacy,
            'stopReason' => $s?->stopReason,
            // A search the person stopped before its first run: what planning spent, beside nothing read (the nothing-found card).
            'cancelled'  => $zero && $s?->stopReason === 'stopped_by_user' && $passes === 0 ? Spend\SpendCopy::cancelledBeforeRun($summary) : null,
            'error'      => $s?->error,
            'pending'    => $s?->pending,
            // Why it ended, in plain words: the stop reason, else the error code ('' = none).
            'cause'      => SearchCopy::stopReason($s?->stopReason) ?: SearchCopy::errorCause($s?->error, $s?->errorDetail),
            // The person's change could not be planned before the first run ({reason, change}: ReplanSnapshot::failed), null otherwise.
            'replanFailed' => ReplanSnapshot::failed($ds, $s, $runs, ChangeCards::on(), fn(): string => ReplanSnapshot::basis($ds, $this->svc->getPlan($ds->id), $this->svc->steeringProfile($ds->id))),
            'limits'     => $s?->limits ?? SearchState::defaultLimits(),
            'count'      => $count,
            // The search's leads that are no row in the table (stats.leads, Campaign\LeadBook): the leads notice names them.
            'leads'      => array_values(array_filter((array) ($ds->stats['leads']['items'] ?? []), static fn($l): bool => is_array($l) && empty($l['in_table'])
                && !isset($named[\App\Lib\Harvester\Campaign\LeadBook::key((string) ($l['name'] ?? ''))]))),
            'confirmed'  => $confirmed,
            'complete'   => $complete,
            'completeConfirmed' => $completeConfirmed,
            'cut'        => $cut,
            'credits'    => (int) round($credits),
            // What the search and each of its runs spent, in words (SpendSummary::view): #cc-spend and the run blocks.
            'spend'      => $spend,
            // The search's spend over the rows kept (cut rows are not rows), with the money a row hosted (SpendCopy::perRow).
            'perRow'     => in_array($status, ['running', 'done'], true) && !$legacy && $spend['search']['credits'] > 0 ? $spend['perRow'] : '',
            'ready'      => $ready,
            'look'       => $look,
            // Before the run: nothing run, or only its first looks (FirstLook::beforeTheRun): its plan changes and plans again as
            // before any run. `looked`: its first looks ran (the plan card is the run's, "Before the run").
            'beforeRun'  => ($s === null ? $passes === 0 : FirstLook::beforeTheRun($s)) && FirstLook::onlyLooks($runs),
            'looked'     => FirstLook::looked($s),
            // The limit decision's lines (a run past an "ask me past" limit waits for the OK), with their sums: LimitDecision.
            'decision'   => $ready === null && $s !== null ? LimitDecision::of($s, $spend, $latest + 1, $this->aiSpent($ds, $s), $pricing) : null,
            // Stopped after a run: what Retry's run is expected to take, and hosted the balance (RetryCost); null otherwise.
            'retry'      => $status === 'stopped' && $s !== null && $s->passes > 0 ? RetryCost::of($this->nextPassEstimate($ds), $pricing) : null,
            'passStart'  => $passStart,
            'passes'     => $passes,
            'activity'   => $activity,
            'step'       => $step,
            'queued'     => !$passLive && $s?->queued !== null,
            'updatedTs'  => $updatedTs,
            'updatedAt'  => self::clock($updatedTs),
            'updatedTs'  => $updatedTs,   // the same moment, said in the reader's clock (LocalTime)
            'elapsed'    => $elapsed,
            'elapsedLive' => $passLive,
            // The search's limits against what it used (its rows, credits and time): the command center's gauges.
            'gauges'     => $this->gauges($ds, $s, $elapsed),
            'zero'       => $zero,
            // The rules the self-check adjusted after this search's first run (AdjustedRules), until the run after it starts:
            // the plan card says them with Undo. Nothing asks for an OK.
            'adjusted'   => AdjustedRules::pending($ds, $runs),
            // While that run runs: the command center's line in its block, "Run 4 looks for more rows with rules adjusted
            // after run 3.", with what changed (gone when it ends).
            'runAdjusted' => AdjustedRules::live($ds, $runs),
            // What the reading of the person's marks left out (a rule on a column the search lacks), said once until OK.
            'steeringSaid' => self::steeringSaid($ds),
            // The steering read again from the person's own marks and words (ReviewWorkflow::interpretMarksIfChanged), said once,
            // with Start over beside it when it can run.
            'relearned'  => self::relearned($ds),
            // The changes waiting for the person (change_cards or strategy_approval), for the feed's "Suggested for run N" card:
            // each {id, kind, label, why, source, state, at} and its payload (query | host | host+fields | rule); [] when off.
            'proposals'  => $proposals,
            // Their card, "Suggested for run N", naming the run they followed when it can (ProposalCard::after).
            'proposalCard' => ProposalCard::betweenRuns($ds->id, $proposals, $nextRun, ProposalCard::after($proposals, self::selfCheckRun($ds, $runs))),
            // An engine v2 search's reconsideration suggestions, one card each, newest first (reconsider_cards; [] when off).
            'suggestionCards' => \App\Lib\Engine\Run\Suggestions::on()
                ? array_map(static fn(array $sg): array => ProposalCard::forSuggestion($ds->id, $sg, $passLive, $nextRun), \App\Lib\Engine\Run\Suggestions::shownOf($ds))
                : [],
            'weekly'     => !empty($ds->schedule['enabled']) && strtolower((string) ($ds->schedule['frequency'] ?? '')) === 'weekly',
            // The search's schedule when it repeats (Stop's confirm says it runs again then), null when it doesn't.
            'schedule'   => !empty($ds->schedule['enabled']) ? ['frequency' => (string) ($ds->schedule['frequency'] ?? 'weekly'), 'time' => (string) ($ds->schedule['time'] ?? '09:00')] : null,
            'tried'      => $zero ? $this->tried($ds->id) : ['queries' => [], 'seeds' => []],
            // Why the last pass read nothing, in its own words (its notices: "None of the 4 searches
            // returned a result to read"), for the zero-results card.
            'why'        => $zero && $pass !== null ? $this->whyNothing($pass->id) : [],
            // A finished search's summary (Details, Activity) and its two least filled fields (label, share filled).
            'summary'    => $status === 'done' && $s?->summary !== null,
            // Start over (Details > Setup and the header menu): offered when no pass runs or is planned, with its confirm.
            'startOver'  => $this->startOver($ds, $s, $pass, $count),
            // Find more offered (done, stopped) while the search slots are full: the line that says a
            // start now waits for a free slot (SlotNotice), beside the button. null otherwise.
            'slotsBusy'  => in_array($status, ['done', 'stopped'], true) && ($sn = SlotNotice::now($this->svc, (string) $ds->workspaceId, !\App\Lib\Account\Edition::isHosted(), SlotNotice::THIS_SEARCH)) !== null && $sn['busy'] ? $sn['text'] : null,
            'weakest'    => $status === 'done' ? array_map(static fn(array $f): array => ['label' => self::label($f['name']), 'pct' => $f['pct']],
                SearchCopy::weakestFields($s?->summary)) : [],
            // The run on screen ("Run 3" beside the state), null before the first; the next run's number (the one a decision
            // or a note waits for).
            'run'        => $runNo,
            'nextRun'    => $nextRun,
            // The person's steering notes, oldest first, each with its status ("Waiting for the next run", "Used in run 4").
            'notes'      => $notes,
            'notesWaiting' => count(array_filter($notes, static fn(array $n): bool => $n['run'] === null)),
            // The person's latest mark while it can be undone, or how its Undo went (Marks\MarkUndo): the line under the toolbar.
            'lastMark'   => $this->svc->markUndo()->latest($ds),
            // The rows the look after the last pass found may be duplicates, still there (DuplicateCheck): the line under it.
            'dupes'      => DuplicateCheck::count($ds, $rows),
        ];
        $vm['signature'] = md5(json_encode([$status, $vm['queued'], $step['n'] ?? 0, $vm['stopReason'], $vm['error'], $vm['pending'], $look['state'] ?? null, $passes, $vm['credits'], $zero, $vm['weekly'], $cut, $vm['weakest'],
            $vm['perRow'], $spend['signature'], $spend['next'], $ready['estimate'] ?? null, $vm['adjusted'], $vm['runAdjusted'], $passStart, $vm['slotsBusy'], $runNo, array_map(static fn(array $n): array => [$n['id'], $n['run']], $notes),
            $vm['dupes'],
            // The run's time limit the plan card says (changed in Setup, the card in the feed follows).
            TimeLimit::ofBudget($ds->budget),
            // The open proposals, once there are any (a frame then puts the card back when one comes or goes).
            ...($proposals !== [] ? [array_column($proposals, 'id')] : []),
            // The latest mark, once there is one (its line changes with it, its Undo, a run reading it, and the end of its window).
            ...($vm['lastMark'] !== null ? [[$vm['lastMark']['id'], isset($vm['lastMark']['undone']), $vm['lastMark']['used']]] : [])]));
        return $vm;
    }

    /**
     * The reviewer's latest suggestion as one sentence (the first insight, else its notes),
     * for the line above the steer box. '' when there is no review yet.
     *
     * @param array{insights?:list<string>, notes?:string}|null $review RunService::storedReview()
     */
    public static function reviewerLine(?array $review): string
    {
        $candidates = array_merge((array) ($review['insights'] ?? []), [$review['notes'] ?? '']);
        foreach ($candidates as $text) {
            $text = trim(preg_replace('/\s+/u', ' ', mb_scrub(is_scalar($text) ? (string) $text : '', 'UTF-8')) ?? '');
            if ($text === '') { continue; }
            // First sentence only: up to the first . ! or ? that ends a word.
            if (preg_match('/^.+?[.!?](?=\s|$)/u', $text, $m)) { return $m[0]; }
            return $text . '.';
        }
        return '';
    }

    /** The notice a pass that read no page leaves (CampaignOrchestrator::zeroPagesReason), and only that one. */
    private const WHY_NO_PAGE = '/^(The search|The \d+ searches|None of the \d+ searches) (returned|found) /';

    /**
     * Why the last pass read no page, in the words its notice used (without the trailing full
     * stop); [] when it left no such notice. Other notices (a page repeated, a proxy step up) say
     * nothing about why the grid is empty, so they stay in Activity.
     *
     * @return list<string>
     */
    private function whyNothing(string $runId): array
    {
        try { $events = $this->svc->runEvents($runId); } catch (\RuntimeException) { return []; }
        $out = [];
        foreach ($events as $e) {
            $line = rtrim(trim($e->message), '. ');
            if ($e->type === 'notice' && preg_match(self::WHY_NO_PAGE, $line) && !in_array($line, $out, true)) { $out[] = $line; }
        }
        return array_slice($out, -1);
    }

    /** What the plan searched, for the zero-results card. */
    private function tried(string $datasetId): array
    {
        try { $plan = $this->svc->getPlan($datasetId); } catch (\RuntimeException) { $plan = null; }
        $body = $plan?->body ?? [];
        $list = static fn($v): array => array_values(array_filter(array_map(
            static fn($x): string => is_scalar($x) ? trim((string) $x) : '', (array) $v), static fn(string $x): bool => $x !== ''));
        return ['queries' => $list($body['queries'] ?? []), 'seeds' => $list($body['seeds'] ?? [])];
    }

    /** "14:32" from an event timestamp; '' when absent or unparseable. */
    private static function clock(string $ts): string
    {
        if ($ts === '') { return ''; }
        try { return (new \DateTimeImmutable($ts))->format('H:i'); } catch (\Throwable) { return ''; }
    }
}
