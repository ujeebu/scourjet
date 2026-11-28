<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * A refresh session's change set (goal F), told from the rows as the session found them (Snapshot), what its passes read and
 * saw (the tape: RefreshTape) and the rows now. Each row the session began with is:
 *
 * - **changed**: seen again, and a source that gave one of its values now gives another (a price its listing now shows lower),
 *   or a value it lacked was read (filled). Only the source that gave the stored value can change it: a source that always
 *   said otherwise is a disagreement, kept as the merge keeps it, never a change. Values are compared normalised
 *   (ValueCompare: case, spaces, a phone's digits, an amount however it is written);
 * - **unchanged**: seen again, nothing changed;
 * - **missing**: not seen, and every listing it was on was read again, whole and healthy, and no longer lists it;
 * - **unconfirmed**: not seen, and that cannot be told: a source failed to load, was not read again (or not to its end), lost
 *   most of its rows at once (a page that changed its layout, a reading that failed: SUSPECT_SHARE), or it came from a
 *   search's results (Maps places, job postings), which change order and never prove an entry gone. A fetch failure is never
 *   reported as a removal;
 * - **merged**: merged into another row during the session (one entity once: goal E), not removed.
 *
 * And each row the session added is **new**. A row cut before the session began is no result and not reported.
 *
 * build() also says which values to write (a changed value the merge rules kept the old one of: the stored value follows the
 * source that gave it) and the versions to keep (ValueHistory).
 */
final class ChangeSetBuilder
{
    /** A listing that held at least this many rows... */
    public const SUSPECT_MIN_ROWS = 3;
    /** ...and gave fewer than this share of them again is suspect: its rows not seen are unconfirmed, not missing. */
    public const SUSPECT_SHARE = 0.5;
    /** Rows and sources listed in a change set at most (the counts are whole). */
    public const LIST_CAP = 2000;

    /** @param list<string> $nameFields the columns a row is named by (RefreshSessions::nameFields) */
    public function __construct(private readonly ValueCompare $compare, private readonly array $nameFields = []) {}

    /**
     * @param array{search?: string, at?: int, rows?: array<string, array<string, mixed>>} $snapshot
     * @param list<array<string, mixed>> $tape
     * @param array<string, DatasetRow> $now every row now, cut ones included, by id
     * @param array<string, string> $mergedInto a row merged away => the row it went into
     * @param array<string, mixed> $meta dataset, search, by, occurrence, at (ISO): copied into the set
     * @return array{set: array<string, mixed>, apply: list<array{row: string, field: string, value: mixed, url: string, drop: list<string>, was: mixed}>, changes: list<array<string, mixed>>}
     */
    public function build(array $snapshot, array $tape, array $now, array $mergedInto, array $meta): array
    {
        $before = array_filter((array) ($snapshot['rows'] ?? []), static fn($r): bool => is_array($r) && empty($r['cut']));
        $resolve = static function (string $id) use ($mergedInto): string {
            for ($i = 0; $i < 32 && isset($mergedInto[$id]); $i++) { $id = $mergedInto[$id]; }
            return $id;
        };

        // ── The tape: reads by page, walks, sightings by row ──
        $reads = [];
        $families = [];
        $familyOf = [];
        $sightings = [];
        foreach ($tape as $e) {
            $t = (string) ($e['t'] ?? '');
            if ($t === 'read') {
                $url = (string) ($e['url'] ?? '');
                if ($url === '') { continue; }
                $r = $reads[$url] ?? ['ok' => false, 'failed' => false, 'entries' => 0, 'why' => '', 'family' => ''];
                if (!empty($e['ok'])) { $r['ok'] = true; $r['entries'] = max($r['entries'], (int) ($e['entries'] ?? 0)); } else { $r['failed'] = true; $r['why'] = (string) ($e['why'] ?? ''); }
                $fam = (string) ($e['family'] ?? '');
                if ($fam !== '') { $r['family'] = $fam; $familyOf[$url] = $fam; }
                $reads[$url] = $r;
            } elseif ($t === 'family') {
                $fam = (string) ($e['family'] ?? '');
                if ($fam !== '') { $families[$fam] = ($families[$fam] ?? []) + ['start' => (string) ($e['start'] ?? ''), 'extent' => (int) ($e['extent'] ?? 0), 'done' => false, 'failed' => false]; }
            } elseif ($t === 'family_done') {
                $fam = (string) ($e['family'] ?? '');
                if ($fam !== '') {
                    $families[$fam] = ['done' => true, 'failed' => !empty($e['failed']) || !empty($families[$fam]['failed'] ?? false)] + ($families[$fam] ?? ['start' => '', 'extent' => 0]);
                }
            } elseif ($t === 'seen') {
                $row = $resolve((string) ($e['row'] ?? ''));
                if ($row !== '') { $sightings[$row][] = $e; }
            }
        }

        // ── Each page and walk: the rows it held, and how many of them it gave again ──
        $heldBy = [];   // url => row ids (listings)
        foreach ($before as $id => $r) {
            foreach ((array) ($r['sources'] ?? []) as $s) {
                if (in_array($s['kind'] ?? '', [Snapshot::LISTING, Snapshot::OWN], true)) { $heldBy[(string) $s['url']][(string) $id] = true; }
            }
        }
        $seenRows = array_fill_keys(array_keys($sightings), true);
        $familyHeld = [];
        foreach ($heldBy as $url => $ids) {
            $fam = $familyOf[$url] ?? null;
            if ($fam !== null) { $familyHeld[$fam] = ($familyHeld[$fam] ?? []) + $ids; }
        }
        $suspectFamily = [];
        foreach ($familyHeld as $fam => $ids) {
            $again = count(array_intersect_key($ids, $seenRows));
            if (count($ids) >= self::SUSPECT_MIN_ROWS && $again < self::SUSPECT_SHARE * count($ids)) { $suspectFamily[$fam] = [$again, count($ids)]; }
        }
        $pageState = function (string $url) use ($reads, $families, $suspectFamily, $heldBy, $seenRows): array {
            $r = $reads[$url] ?? null;
            if ($r === null) { return ['not_read', '']; }
            if (!$r['ok']) { return ['failed', $r['why']]; }
            $held = $heldBy[$url] ?? [];
            // A page that held rows and now gives none: its reading failed or the page changed, not every entry gone.
            if ($held !== [] && $r['entries'] === 0 && array_intersect_key($held, $seenRows) === []) { return ['suspect', '0 of ' . count($held)]; }
            $fam = $r['family'];
            if ($fam !== '' && isset($suspectFamily[$fam])) { return ['suspect', $suspectFamily[$fam][0] . ' of ' . $suspectFamily[$fam][1]]; }
            // A walk reopened to be read again (family) that did not get to its end, or lost a page on the way.
            if ($fam !== '' && isset($families[$fam]) && (!$families[$fam]['done'] || $families[$fam]['failed'])) {
                return [$families[$fam]['failed'] ? 'partial_failed' : 'partial', ''];
            }
            return ['ok', ''];
        };

        // ── Each row the session began with ──
        $rows = [];
        $apply = [];
        $changes = [];
        $counts = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'missing' => 0, 'unconfirmed' => 0, 'merged' => 0];
        foreach ($before as $id => $b) {
            $id = (string) $id;
            $current = $now[$id] ?? null;
            if ($current === null) {
                if (isset($mergedInto[$id])) {
                    $counts['merged']++;
                    $rows[] = ['row' => $id, 'status' => 'merged', 'name' => $this->name((array) $b['fields']), 'into' => $resolve($id)];
                }
                continue;   // gone otherwise: deleted by the person, nothing a refresh says
            }
            $seen = $sightings[$id] ?? [];
            if ($seen !== []) {
                $rowChanges = $this->valueChanges($id, $b, $seen, $current);
                foreach ($rowChanges as $c) {
                    $changes[] = $c;
                    if ($c['kind'] === 'changed' && !$this->compare->same($c['field'], $current->fields[$c['field']] ?? null, $c['now'])) {
                        $apply[] = ['row' => $id, 'field' => $c['field'], 'value' => $c['now'], 'url' => $c['url'], 'drop' => $c['drop'], 'was' => $c['was']];
                    } elseif ($c['kind'] === 'changed' && $c['drop'] !== []) {
                        // The merge rules already took the new value: the old one's entry at that source still goes.
                        $apply[] = ['row' => $id, 'field' => $c['field'], 'value' => null, 'url' => $c['url'], 'drop' => $c['drop'], 'was' => $c['was']];
                    }
                }
                if ($rowChanges !== []) {
                    $counts['changed']++;
                    // Named as it reads now: a changed name is the new one.
                    $named = $current->fields;
                    foreach ($rowChanges as $c) { $named[$c['field']] = $c['now']; }
                    $rows[] = ['row' => $id, 'status' => 'changed', 'name' => $this->name($named),
                        'changes' => array_map(static fn(array $c): array => ['field' => $c['field'], 'was' => $c['was'], 'now' => $c['now'], 'kind' => $c['kind'],
                            'url' => $c['url'], 'host' => $c['host']], $rowChanges)];
                } else {
                    $counts['unchanged']++;
                }
                continue;
            }
            [$status, $why, $url] = $this->notSeen((array) ($b['sources'] ?? []), $pageState);
            $counts[$status]++;
            $rows[] = ['row' => $id, 'status' => $status, 'name' => $this->name($current->fields), 'why' => $why] + ($url !== '' ? ['url' => $url, 'host' => self::host($url)] : []);
        }

        // ── The rows the session added ──
        foreach ($now as $id => $r) {
            if (isset($snapshot['rows'][$id]) || $r->reviewState === 'cut') { continue; }
            $counts['new']++;
            $src = is_string($r->source['url'] ?? null) ? $r->source['url'] : '';
            $rows[] = ['row' => (string) $id, 'status' => 'new', 'name' => $this->name($r->fields)] + ($src !== '' ? ['url' => $src, 'host' => self::host($src)] : []);
        }

        // ── What was read ──
        $sources = [];
        foreach ($reads as $url => $r) {
            [$state, $why] = $pageState($url);
            $held = $heldBy[$url] ?? [];
            $sources[] = ['url' => $url, 'host' => self::host($url), 'state' => $state === 'partial_failed' ? 'partial' : $state, 'rows_before' => count($held),
                'seen' => count(array_intersect_key($held, $seenRows)), 'entries' => $r['entries']] + ($why !== '' && $state === 'failed' ? ['why' => mb_substr($why, 0, 200)] : []);
        }
        $order = ['changed' => 0, 'missing' => 1, 'unconfirmed' => 2, 'new' => 3, 'merged' => 4];
        usort($rows, static fn(array $a, array $b): int => [$order[$a['status']] ?? 9, $a['name']] <=> [$order[$b['status']] ?? 9, $b['name']]);
        usort($sources, static fn(array $a, array $b): int => [$a['state'] === 'ok' ? 1 : 0, $a['host']] <=> [$b['state'] === 'ok' ? 1 : 0, $b['host']]);

        $set = $meta + [
            'counts' => $counts,
            'rows_before' => count($before),
            'pages_read' => count(array_filter($reads, static fn(array $r): bool => $r['ok'])),
            'pages_failed' => count(array_filter($reads, static fn(array $r): bool => !$r['ok'])),
            'rows' => array_slice($rows, 0, self::LIST_CAP),
            'sources' => array_slice($sources, 0, self::LIST_CAP),
        ] + (count($rows) > self::LIST_CAP ? ['rows_cut' => count($rows) - self::LIST_CAP] : []);
        return ['set' => $set, 'apply' => $apply, 'changes' => $changes];
    }

    /**
     * What changed in a row seen again: per field, a value filled (it had none) or changed (a source that gave the stored value
     * now gives another, and no source that gave it says it still).
     *
     * @param array<string, mixed> $b the row before (Snapshot::row)
     * @param list<array<string, mixed>> $seen its sightings, in order
     * @return list<array{row: string, field: string, kind: string, was: mixed, now: mixed, url: string, host: string, drop: list<string>, run: string, was_url: string, was_at: string, was_host: string}>
     */
    private function valueChanges(string $id, array $b, array $seen, DatasetRow $current): array
    {
        // What each source gives now, per field (the latest sighting wins).
        $obs = [];
        $runOf = [];
        foreach ($seen as $s) {
            $url = (string) ($s['url'] ?? '');
            $fieldUrls = (array) ($s['field_urls'] ?? []);
            foreach ((array) ($s['fields'] ?? []) as $f => $v) {
                $at = is_string($fieldUrls[$f] ?? null) && $fieldUrls[$f] !== '' ? $fieldUrls[$f] : $url;
                if ($at === '') { continue; }
                $obs[(string) $f][$at] = $v;
                $runOf[(string) $f][$at] = (string) ($s['run'] ?? '');
            }
        }
        $out = [];
        $fields = array_unique(array_merge(array_map('strval', array_keys((array) $b['fields'])), array_map('strval', array_keys($obs))));
        foreach ($fields as $f) {
            if (!isset($obs[$f])) { continue; }
            $stored = $b['fields'][$f] ?? null;
            $prev = (array) ($b['by_url'][$f] ?? []);
            if ($this->compare->key($f, $stored) === '') {
                // Filled: the value the row holds now (the merge rules chose it), from the source that gave it.
                $value = $current->fields[$f] ?? null;
                $from = null;
                foreach ($obs[$f] as $u => $v) { if ($this->compare->same($f, $v, $value)) { $from = $u; break; } }
                if ($this->compare->key($f, $value) === '' || $from === null) { continue; }
                $out[] = $this->change($id, $f, 'filled', null, $value, (string) $from, [], $runOf[$f][$from] ?? '', $b, null);
                continue;
            }
            $backing = [];
            foreach ($prev as $u => $v) { if ($this->compare->same($f, $v, $stored)) { $backing[] = (string) $u; } }
            $confirmed = false;
            $moved = [];
            foreach ($backing as $u) {
                if (!array_key_exists($u, $obs[$f])) { continue; }
                if ($this->compare->same($f, $obs[$f][$u], $stored)) { $confirmed = true; } else { $moved[] = $u; }
            }
            if ($confirmed || $moved === []) { continue; }
            // The new value: the one most of the moved sources give (the first of them on a tie).
            $tally = [];
            foreach ($moved as $u) { $k = $this->compare->key($f, $obs[$f][$u]); $tally[$k] = ($tally[$k] ?? 0) + 1; }
            arsort($tally);
            $win = (string) array_key_first($tally);
            $from = '';
            foreach ($moved as $u) { if ($this->compare->key($f, $obs[$f][$u]) === $win) { $from = $u; break; } }
            $out[] = $this->change($id, $f, 'changed', $stored, $obs[$f][$from], $from, $moved, $runOf[$f][$from] ?? '', $b, $backing[0] ?? null);
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $b
     * @param list<string> $drop
     * @return array{row: string, field: string, kind: string, was: mixed, now: mixed, url: string, host: string, drop: list<string>, run: string, was_url: string, was_at: string, was_host: string}
     */
    private function change(string $id, string $f, string $kind, mixed $was, mixed $now, string $url, array $drop, string $run, array $b, ?string $wasUrl): array
    {
        $first = $wasUrl !== null ? (array) ($b['first'][$f][$wasUrl] ?? []) : [];
        return ['row' => $id, 'field' => $f, 'kind' => $kind, 'was' => $was, 'now' => $now, 'url' => $url, 'host' => self::host($url), 'drop' => $drop, 'run' => $run,
            'was_url' => (string) $wasUrl, 'was_at' => (string) ($first['at'] ?? ''), 'was_host' => $wasUrl !== null ? self::host($wasUrl) : ''];
    }

    /**
     * Why a row was not seen: missing (every listing it was on read again, whole and healthy) or unconfirmed (and why), with
     * the source the reason is about.
     *
     * @param list<array<string, mixed>> $sources the row's sources (Snapshot::row)
     * @param \Closure(string): array{0: string, 1: string} $pageState
     * @return array{0: string, 1: string, 2: string}
     */
    private function notSeen(array $sources, \Closure $pageState): array
    {
        $byState = [];
        $listings = 0;
        foreach ($sources as $s) {
            $url = (string) ($s['url'] ?? '');
            $kind = (string) ($s['kind'] ?? Snapshot::LISTING);
            if ($kind === Snapshot::SEARCH) { $byState['search'] ??= [$url, '']; continue; }
            if ($kind === Snapshot::RECORD) { $byState['record'] ??= [$url, '']; continue; }
            [$state, $why] = $pageState($url);
            if ($kind === Snapshot::OWN && $state === 'ok') { $state = 'own'; }
            if ($kind === Snapshot::LISTING) { $listings++; }
            $byState[$state] ??= [$url, $why];
        }
        if (isset($byState['failed'])) {
            [$url, $why] = $byState['failed'];
            $said = self::failure($why);
            return ['unconfirmed', 'Its source could not be read this time' . ($said !== '' ? ' (' . $said . ')' : '') . ': not counted as removed.', $url];
        }
        if (isset($byState['suspect'])) {
            [$url, $why] = $byState['suspect'];
            return ['unconfirmed', 'Its source gave ' . ($why !== '' ? $why : 'few') . ' of its rows again: a changed page or a reading gap is likelier than so many removals.', $url];
        }
        if (isset($byState['partial_failed'])) {
            return ['unconfirmed', 'A page of its listing could not be read this time: not counted as removed.', $byState['partial_failed'][0]];
        }
        if (isset($byState['partial'])) {
            return ['unconfirmed', 'Its listing was not read again to its end this time.', $byState['partial'][0]];
        }
        if (isset($byState['not_read'])) {
            return ['unconfirmed', 'Its source was not read again this time.', $byState['not_read'][0]];
        }
        if (isset($byState['own'])) {
            return ['unconfirmed', 'Its own page was read again but did not give it: checked again next time.', $byState['own'][0]];
        }
        if ($listings > 0 && isset($byState['ok'])) {
            return ['missing', 'Its source was read again and no longer lists it.', $byState['ok'][0]];
        }
        if (isset($byState['record'])) {
            return ['unconfirmed', 'Its data API record was not read again this time.', $byState['record'][0]];
        }
        return ['unconfirmed', "Not in the search's results this time: search results change, so it is not counted as removed.", $byState['search'][0] ?? ''];
    }

    /** A read failure in a few words: what the site answered, else the reader's error, short. */
    private static function failure(string $why): string
    {
        if (preg_match('/the site answered (\d{3})/i', $why, $m) === 1) { return 'the site answered ' . $m[1]; }
        if (stripos($why, 'timed out') !== false) { return 'it timed out'; }
        if (preg_match('/HTTP (\d{3})/', $why, $m) === 1) { return 'HTTP ' . $m[1]; }
        return mb_substr(trim($why), 0, 80);
    }

    /** A row's name: its name columns' values, else its first value. @param array<string, mixed> $fields */
    private function name(array $fields): string
    {
        $parts = [];
        foreach ($this->nameFields as $f) {
            $v = $fields[$f] ?? null;
            if (is_scalar($v) && trim((string) $v) !== '' && !in_array(trim((string) $v), $parts, true)) { $parts[] = trim((string) $v); }
        }
        if ($parts === []) {
            foreach ($fields as $x) { if (is_scalar($x) && trim((string) $x) !== '') { $parts[] = trim((string) $x); break; } }
        }
        return mb_substr(implode(' ', $parts), 0, 200);
    }

    private static function host(string $url): string
    {
        $h = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));
        return str_starts_with($h, 'www.') ? substr($h, 4) : $h;
    }
}
