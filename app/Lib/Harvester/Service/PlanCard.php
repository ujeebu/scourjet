<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, SearchState, TimeLimit};
use App\Lib\Harvester\Steering\{ChangeReading, SteeringProfile};
use App\Lib\Harvester\Understanding\Assignment;

/**
 * The plan card (spec 6.1, the plan card): what a search waiting for its OK will do, in plain words, line by line, each
 * line the person can change in place before the first run. Presentation only: it reads the search, its plan, its
 * steering and its review estimate; the edits go through the existing paths (PlanCardController).
 *
 *   question  the engine's open question (pending.question), its options; with questions, every question it waits on, asked on
 *             one card in the request's language (ask: QuestionCard), before anything is searched
 *   request   the search's request as the engine reads it (its objective), for what a change does to it (changes())
 *   what      row (what one row is), columns, where, rows (how many)
 *   how       sources (each search and page it reads, with the tool that runs it, its words and place, and why: PlanSources),
 *             skipped (the sites it skips), reading (how it reads, as this install is configured: PlanReading), keep (the
 *             rules rows are kept by)
 *   cost      the review's estimate, one calculation (PlanEstimate: its price in the edition's units and minutes, the rows
 *             expected with a row's cost, what finishing takes), refreshed after each edit (SearchLoop::repriceReview)
 *   time      the run's time limit (TimeLimit: "Stops after 20 min"), changed in place before the first run and between runs,
 *             never while a pass runs or the search plans; with the line that the run likely stops there before its row target
 *   look      the search's first look (FirstLook): offered ("Look first" beside Proceed, on a new search's first run), running
 *             (the card read only, Proceed off until it ends, Skip the look), or its rows once it ended (each with Cut and its note,
 *             as in the table)
 *
 * `sites` (the kinds of source, chips) and `searches` (its plain queries) stay for what reads them: a change's lines
 * (changes()) and the change reading's numbered searches (PlanChange::context).
 *
 * `lines` is a flat map line key => its text, for the highlight of what a change touched (snapshot compares two) and for
 * the assistant (AssistContext); changes() says what differs between two cards, line by line, in words (a change's before
 * and after).
 */
final class PlanCard
{
    /** The sources shown before "+N more". */
    public const SOURCES_SHOWN = 4;

    /** What a structured input or a tool reads, in plain words. */
    private const KINDS = [
        'maps' => 'map listings', 'places' => 'map listings', 'jobs' => 'job listings', 'news' => 'news', 'images' => 'images',
        'shopping' => 'shopping listings', 'videos' => 'videos', 'scholar' => 'papers',
    ];

    /**
     * @param ?PlanSources $sources what names the plan's sources (null: this install's)
     * @param ?PlanReading $reading what says how it reads (null: this install's)
     * @return array<string,mixed>
     */
    public static function build(Dataset $ds, ?PlanVersion $plan, array $wb, ?SteeringProfile $steering = null, ?PlanSources $sources = null, ?PlanReading $reading = null): array
    {
        $search = (array) $ds->search;
        $pending = (array) ($search['pending'] ?? []);
        $question = ($search['status'] ?? '') === 'waiting' && is_array($pending['question'] ?? null) ? $pending['question'] : null;
        $body = $plan?->body ?? [];

        $a = Assignment::fromArray($body['understanding'] ?? ($ds->sources['understanding'] ?? null));
        $kind = $a !== null && trim($a->kind) !== '' ? $a->kind : trim((string) ($body['entity_type'] ?? $ds->sources['entity_type'] ?? ''));
        $criteria = $a?->criteria ?? '';
        // The questions the search waits on, answered together on one card in the request's language (QuestionCard), each its
        // best guess first, then one Continue, or "Use your best guesses" (null: none).
        $questions = $question !== null ? Assignment::pendingQuestions($pending) : null;
        $ask = $questions !== null && $questions !== [] ? QuestionCard::words((string) ($pending['lang'] ?? $a?->language ?? ''), count($questions)) : null;

        $columns = [];
        $shown = [];
        $hidden = Workbook::hidden($ds);
        foreach ((array) $ds->schema as $f) {
            $name = (string) ($f['name'] ?? '');
            if ($name === '' || in_array($name, $hidden, true)) { continue; }
            $columns[] = ['name' => $name, 'label' => Workbook::label($name), 'required' => !empty($f['required'])];
            $shown[] = (array) $f;
        }
        $where = self::where($ds->sources);
        // 0: no row limit (lifted on the card, in Setup or on the home form: SearchState::NO_ROW_LIMIT).
        $rowsSaved = (int) ($ds->budget['max_rows'] ?? $search['limits']['max_rows'] ?? 0);
        $rows = !empty($ds->budget[SearchState::NO_ROW_LIMIT]) ? 0 : $rowsSaved;
        // The credit limit it asks you past (Setup's Credits: ask_credits), 0 when lifted (No limit); the figure stays under it.
        $creditsSaved = (int) ($ds->budget['ask_credits'] ?? $search['limits']['ask_credits'] ?? SearchState::defaultLimits()['ask_credits']);
        $credits = !empty($ds->budget[SearchState::NO_CREDIT_LIMIT]) ? 0 : $creditsSaved;

        $queries = array_values(array_filter(array_map(static fn($q) => is_scalar($q) ? trim((string) $q) : '', (array) ($body['queries'] ?? [])), 'strlen'));
        $seeds = array_values(array_filter(array_map(static fn($s) => is_scalar($s) ? trim((string) $s) : '', (array) ($body['seeds'] ?? [])), 'strlen'));
        $sites = self::sites($body, $queries, $seeds, (array) ($ds->sources['exclude_hosts'] ?? []));
        // A data API whose own terms the search's ask does not fit (data_api_terms): no line of its own, one short line why.
        $use = \App\Lib\Engine\DataApi\ApiTerms::on() ? \App\Lib\Engine\DataApi\DataUse::of($ds) : null;
        // Each data API's price at the search's account's rate (read only for a paid API; none read: a paid one is no line).
        $sourceLines = ($sources ?? PlanSources::installed())->of($body, $use, \App\Lib\Engine\DataApi\DataApiPrices::forSearch($ds));
        $termsOut = [];
        if ($use !== null && \App\Lib\Engine\DataApi\DataApis::on()) {
            foreach (\App\Lib\Engine\DataApi\DataApis::forEdition()->leftOutForTerms($ds) as $o) {
                $termsOut[] = $o['api']->name() . "'s API left out for its terms: " . $o['why'] . '. Its pages are read instead.';
            }
        }
        $skipped = array_values(array_map(static fn(array $s): array => ['label' => $s['label'], 'value' => $s['value']], array_filter($sites, static fn(array $s): bool => $s['kind'] === 'skipped')));
        $keep = self::keep($kind, $criteria, $where, $columns, $steering);

        // The plan-ready card's estimate, one calculation (PlanEstimate, the workbook's): the one spend truth's next run in
        // the edition's units, the rows expected with a row's cost beside them, what finishing takes. While the search's first
        // look runs (FirstLook), the card's estimate for the run after it.
        $look = is_array($wb['look'] ?? null) ? $wb['look'] : null;
        $ready = is_array($wb['ready'] ?? null) ? $wb['ready'] : (is_array($look['ready'] ?? null) ? $look['ready'] : null);
        $cost = $ready !== null && (string) ($ready['price'] ?? '') !== '' && is_array($ready['estimate'] ?? null) ? $ready['estimate'] : null;

        $card = [
            'planId'   => $plan?->id,
            'request'  => trim((string) $ds->objective),
            'question' => $question,
            'questions' => $questions !== null && $questions !== [] ? $questions : null,
            // The question card's own words, in the request's language (QuestionCard::words); null with no question.
            'ask'      => $ask,
            // The reading's choices where the request leaves them open: its best guesses (Assumed) and the person's (You chose),
            // each changed in place before the first run, which plans again (PlanWorkflow::changeAssumption).
            'assumed'  => self::choices($a?->assumed() ?? []),
            'chosen'   => self::choices($a?->chosen() ?? []),
            // Before the run (nothing run, or only the first looks: FirstLook::beforeTheRun): its choices plan again.
            'replannable' => ($search['status'] ?? '') === 'waiting' && !empty($pending['review'])
                && (array_key_exists('beforeRun', $wb) ? !empty($wb['beforeRun']) : (int) ($search['passes'] ?? 0) === 0 && (int) ($wb['nextRun'] ?? 1) <= 1),
            // Its first looks ran, and nothing else: the card is the run's, before it ("Before the run").
            'looked'   => !empty($wb['looked']),
            'review'   => ($search['status'] ?? '') === 'waiting' && !empty($pending['review']),
            // Planning (again, with the prompt line's change): the card waits for the new plan, with the step it is on.
            'planning' => ($search['status'] ?? '') === 'planning' ? (string) ($wb['activity'] ?? '') : null,
            'row'      => ['kind' => $kind, 'criteria' => $criteria, 'reading' => $a !== null],
            'columns'  => $columns,
            'where'    => $where,
            'rows'     => $rows,
            'rowsSaved' => $rowsSaved,   // the figure kept under No limit, offered when a limit is set again
            'sites'    => $sites,
            'searches' => $queries,
            'sources'  => $sourceLines,
            // The data APIs left out for their own terms, one short line each (data_api_terms; none off).
            'terms'    => $termsOut,
            'skipped'  => $skipped,
            'reading'  => $plan !== null ? ($reading ?? PlanReading::installed())->lines((array) $ds->providers, $sourceLines, $shown, (array) $ds->sources, (string) $ds->objective) : [],
            'keep'     => $keep,
            'cost'     => $cost,
            'time'     => self::time($ds, $ready),
            'credits'  => $credits,
            'creditsSaved' => $creditsSaved,
            // The credit limit that stops it before it finishes, and the limit finishing takes (Workbook::creditStop); null: it fits.
            'creditStop' => is_array($ready['creditStop'] ?? null) ? $ready['creditStop'] : null,
            // What planning used, said under the cost while the card waits on Proceed ('' for none).
            'planningUsed' => $ready !== null ? (string) ($ready['planning'] ?? '') : '',
            'adjusted' => self::adjusted($wb['adjusted'] ?? null),
            // The search's first look (FirstLook::view): offered, running, or its rows once it ended (`shown`); null
            // for a search that takes none.
            'look'     => $look !== null ? array_diff_key($look, ['ready' => true]) : null,
        ];
        $card['lines'] = self::lines($card);
        return $card;
    }

    /**
     * The run's time limit as the card says it: its seconds (the search's setting, the default when it sets none), "Stops after
     * 20 min", whether it changes here (no pass running, no planning: before the first run and between runs) and, while a plan
     * waits, the line that the run likely stops there before its row target (Workbook::ready, '' when not).
     *
     * @param ?array<string, mixed> $ready
     * @return array{seconds: int, said: string, editable: bool, stop: string}
     */
    private static function time(Dataset $ds, ?array $ready): array
    {
        $seconds = TimeLimit::ofBudget($ds->budget);
        return ['seconds' => $seconds, 'said' => 'Stops after ' . TimeLimit::said($seconds),
            'editable' => !in_array((string) ($ds->search['status'] ?? ''), ['running', 'planning'], true),
            'stop' => (string) ($ready['timeStop'] ?? '')];
    }

    /**
     * The reading's choices as the card shows them: each its label and choice in plain words, and the options to change it to
     * (its choice first, then its alternatives).
     *
     * @param list<array<string, mixed>> $assumptions
     * @return list<array{id: string, label: string, chose: string, options: list<string>}>
     */
    private static function choices(array $assumptions): array
    {
        return array_values(array_map(static fn(array $x): array => ['id' => (string) $x['id'], 'label' => (string) $x['label'],
            'chose' => (string) $x['chose'], 'options' => \App\Lib\Harvester\Understanding\Assumptions::options($x)], $assumptions));
    }

    /**
     * The rules the self-check adjusted after this search's first run, until the run after it starts (AdjustedRules::pending,
     * the state's `adjusted`): the run they followed, when as words ("After run 3"), each change on its own line in plain
     * words, and whether they were undone. Null when there are none.
     *
     * @return ?array{after: ?int, when: string, items: list<string>, undone: bool}
     */
    private static function adjusted(?array $adj): ?array
    {
        if ($adj === null || ($adj['changes'] ?? []) === []) { return null; }
        $after = isset($adj['after']) ? (int) $adj['after'] : null;
        return ['after' => $after, 'when' => $after !== null ? 'After run ' . $after : 'After the first run',
            'items' => array_values(array_map('strval', (array) $adj['changes'])), 'undone' => !empty($adj['undone'])];
    }

    /** The search's place in words, '' for anywhere. */
    public static function where(array $sources): string
    {
        $loc = $sources['location'] ?? $sources['serp_location'] ?? '';
        if (is_array($loc)) { $loc = implode(', ', array_filter(array_map(static fn($v) => is_scalar($v) ? trim((string) $v) : '', $loc), 'strlen')); }
        return trim((string) $loc);
    }

    /**
     * The kinds of source the plan reads, each a chip: web search (its plain searches, never removed here: each search is),
     * the sites its site: searches name, its seed sites, the sites searched with their own search, its other tools by kind,
     * and the sites it skips.
     *
     * @return list<array{label:string, kind:string, value:string, removable:bool}>
     */
    private static function sites(array $body, array $queries, array $seeds, array $skipped): array
    {
        $out = [];
        $seen = [];
        $add = static function (string $label, string $kind, string $value, bool $removable) use (&$out, &$seen): void {
            $key = $kind . '|' . mb_strtolower($value);
            if ($label === '' || isset($seen[$key])) { return; }
            $seen[$key] = true;
            $out[] = ['label' => $label, 'kind' => $kind, 'value' => $value, 'removable' => $removable];
        };
        if (array_filter($queries, static fn(string $q): bool => !preg_match('/(?<!\S)site:\S/i', $q)) !== []) { $add('web search', 'web', '', false); }
        foreach ($queries as $q) {
            if (preg_match('/(?<!\S)site:(\S+)/i', $q, $m)) { $add(self::host($m[1]), 'site_query', self::host($m[1]), true); }
        }
        foreach ($seeds as $s) { $add(self::host($s), 'seed', $s, true); }
        foreach ((array) ($body['inputs'] ?? []) as $in) {
            if (!is_array($in)) { continue; }
            if (is_string($in['site'] ?? null)) { $add(self::host($in['site']) . ' search', 'site_search', strtolower($in['site']), true); continue; }
            $type = strtolower((string) ($in['params']['search_type'] ?? ''));
            if ($type !== '') { $add(self::KINDS[$type] ?? $type, 'input_type', $type, true); }
        }
        foreach ((array) ($body['steps'] ?? $body['sources'] ?? []) as $step) {
            if (!is_array($step) || ($step['tool'] ?? '') === 'scrape.css') { continue; }   // the seeds, above
            $tool = (string) ($step['tool'] ?? '');
            $url = (string) ($step['params']['url'] ?? $step['params']['site'] ?? '');
            if ($url !== '') { $add(self::host($url), 'step', $tool . '|' . $url, true); }
            elseif (preg_match('/^serp\.(\w+)$/', $tool, $m) && $m[1] !== 'search') { $add(self::KINDS[$m[1]] ?? $m[1], 'step', $tool . '|', true); }
        }
        foreach ($skipped as $h) {
            if (is_string($h) && trim($h) !== '') { $add(self::host($h), 'skipped', strtolower(trim($h)), true); }
        }
        return $out;
    }

    /**
     * The rules rows are kept by, in plain words, each with what changes or removes it.
     *
     * @param list<array{name:string,label:string,required:bool}> $columns
     * @return list<array{text:string, kind:string, value:string}>
     */
    private static function keep(string $kind, string $criteria, string $where, array $columns, ?SteeringProfile $steering): array
    {
        $out = [];
        if ($kind !== '') { $out[] = ['text' => 'Each row is one ' . $kind . ($criteria !== '' ? ': ' . self::lower($criteria) : ''), 'kind' => 'row', 'value' => '']; }
        if ($where !== '') { $out[] = ['text' => 'Only in ' . $where, 'kind' => 'where', 'value' => '']; }
        foreach ($columns as $c) {
            if ($c['required']) { $out[] = ['text' => 'Only rows that have ' . self::lower($c['label']), 'kind' => 'required', 'value' => $c['name']]; }
        }
        foreach (array_values($steering?->excludeRules ?? []) as $i => $r) {
            $field = Workbook::label((string) ($r['field'] ?? ''));
            if (isset($r['equals'])) { $out[] = ['text' => 'Not rows whose ' . mb_strtolower($field) . ' is "' . $r['equals'] . '"', 'kind' => 'exclude', 'value' => (string) $i]; }
            elseif (isset($r['contains'])) { $out[] = ['text' => 'Not rows whose ' . mb_strtolower($field) . ' has "' . $r['contains'] . '"', 'kind' => 'exclude', 'value' => (string) $i]; }
        }
        return $out;
    }

    /**
     * line key => its text: what a highlight compares, and what the assistant reads of the plan (AssistContext). `sources` is
     * one source a line, each with its tool, its words and place (PlanSources::text). @return array<string,string>
     */
    public static function lines(array $card): array
    {
        // The reading's choices, one a line, only on a card that has some (a card without them has the lines it always had).
        $choices = implode("\n", array_map(static fn(array $c): string => $c['label'] . ': ' . $c['chose'], [...(array) ($card['assumed'] ?? []), ...(array) ($card['chosen'] ?? [])]));
        return ($choices !== '' ? ['assumed' => $choices] : []) + [
            'row' => trim($card['row']['kind'] . ' ' . $card['row']['criteria']),
            'columns' => implode(', ', array_column($card['columns'], 'name')),
            'where' => $card['where'],
            'rows' => (string) $card['rows'],
            'sources' => implode("\n", array_map([PlanSources::class, 'text'], (array) ($card['sources'] ?? []))),
            'skipped' => implode(', ', array_column((array) ($card['skipped'] ?? []), 'label')),
            'keep' => implode("\n", array_column($card['keep'], 'text')),
            'time' => (string) ($card['time']['said'] ?? ''),
        ];
    }

    /**
     * Each line that differs between two cards (build()), in words, in the card's order: Request, One row, Columns, Where,
     * How many, Time limit, Sites, Searches, Keep. The request's lines are the conditions a change read touched ($r->conditions: its name,
     * as it was and as it becomes), else one line with the old and new request. A list line (Columns, Sites, Searches) says what
     * was added and removed in `to` (its `from` empty), the searches each in `detail`; a value line says its old and new value.
     * Sites leaves out what the searches say already (web search, a site: search's site), and Keep the rules that only restate a
     * changed One row, Where or column.
     *
     * @return list<array{key: string, what: string, from: string, to: string, detail: list<string>}>
     */
    public static function changes(array $beforeCard, array $afterCard, ?ChangeReading $r = null): array
    {
        $out = [];
        $line = static function (string $key, string $what, string $from, string $to, array $detail = []) use (&$out): void {
            $out[] = ['key' => $key, 'what' => $what, 'from' => $from, 'to' => $to, 'detail' => $detail];
        };
        [$b, $a] = [$beforeCard, $afterCard];
        if ($r !== null && $r->conditions !== []) {
            foreach ($r->conditions as $c) { $line('request', $c['what'], $c['before'], $c['after']); }
        } elseif (trim((string) ($b['request'] ?? '')) !== trim((string) ($a['request'] ?? ''))) {
            $line('request', 'Request', (string) ($b['request'] ?? ''), (string) ($a['request'] ?? ''));
        }
        $row = static fn(array $c): string => trim((string) ($c['row']['kind'] ?? '')) === '' ? 'Not said'
            : trim($c['row']['kind'] . (($c['row']['criteria'] ?? '') !== '' ? ': ' . self::lower($c['row']['criteria']) : ''));
        $rowChanged = $row($b) !== $row($a);
        if ($rowChanged) { $line('row', 'One row', $row($b), $row($a)); }

        $cols = static fn(array $c): array => array_column((array) ($c['columns'] ?? []), 'label', 'name');
        [$bc, $ac] = [$cols($b), $cols($a)];
        $added = array_diff_key($ac, $bc);
        $removed = array_diff_key($bc, $ac);
        $said = [...array_map(static fn(string $l): string => $l . ' added', array_values($added)), ...array_map(static fn(string $l): string => $l . ' removed', array_values($removed))];
        if ($said === [] && array_keys($bc) !== array_keys($ac)) { $said = ['Order changed']; }
        if ($said !== []) { $line('columns', 'Columns', '', implode(', ', $said)); }

        $where = static fn(array $c): string => trim((string) ($c['where'] ?? '')) !== '' ? trim((string) $c['where']) : 'Anywhere';
        $whereChanged = $where($b) !== $where($a);
        if ($whereChanged) { $line('where', 'Where', $where($b), $where($a)); }

        $rows = static fn(array $c): string => (int) ($c['rows'] ?? 0) > 0 ? 'Up to ' . number_format((int) $c['rows']) . ((int) $c['rows'] === 1 ? ' row' : ' rows') : 'No limit';
        if ($rows($b) !== $rows($a)) { $line('rows', 'How many', $rows($b), $rows($a)); }
        $time = static fn(array $c): string => (string) ($c['time']['said'] ?? '');
        if ($time($b) !== '' && $time($a) !== '' && $time($b) !== $time($a)) { $line('time', 'Time limit', $time($b), $time($a)); }

        // The sites the searches do not say already: a site: search's site and web search change with the searches.
        $sites = static function (array $c): array {
            $out = [];
            foreach ((array) ($c['sites'] ?? []) as $s) {
                if (!in_array($s['kind'] ?? '', ['web', 'site_query'], true)) { $out[($s['kind'] ?? '') . '|' . ($s['value'] ?? '')] = (string) ($s['label'] ?? ''); }
            }
            return $out;
        };
        [$bs, $as] = [$sites($b), $sites($a)];
        [$siteAdded, $siteRemoved] = [array_diff_key($as, $bs), array_diff_key($bs, $as)];
        $said = array_filter([$siteAdded !== [] ? implode(', ', $siteAdded) . ' added' : '', $siteRemoved !== [] ? implode(', ', $siteRemoved) . ' removed' : '']);
        if ($said !== []) { $line('sites', 'Sites', '', implode('; ', $said)); }

        [$bq, $aq] = [array_values((array) ($b['searches'] ?? [])), array_values((array) ($a['searches'] ?? []))];
        $gone = array_values(array_diff($bq, $aq));
        $new = array_values(array_diff($aq, $bq));
        if ($gone !== [] || $new !== []) {
            $n = static fn(int $k): string => $k . ($k === 1 ? ' search' : ' searches');
            $to = match (true) {
                $gone !== [] && $new !== [] => $n(count($gone)) . ' replaced by ' . count($new),
                $gone !== [] => count($gone) . ' removed',
                default => count($new) . ' added',
            };
            $line('searches', 'Searches', '', $to, [...array_map(static fn(string $q): string => 'Removed: ' . $q, $gone), ...array_map(static fn(string $q): string => 'Added: ' . $q, $new)]);
        }

        // A rule that only restates a changed line (One row, Where, a column added or removed) is said by that line.
        $restated = array_map('strval', array_keys($added + $removed));
        $keep = static fn(array $c): array => array_values(array_map(static fn(array $k): string => (string) $k['text'], array_filter((array) ($c['keep'] ?? []),
            static fn(array $k): bool => !($rowChanged && $k['kind'] === 'row') && !($whereChanged && $k['kind'] === 'where') && !($k['kind'] === 'required' && in_array($k['value'], $restated, true)))));
        [$bk, $ak] = [$keep($b), $keep($a)];
        if ($bk !== $ak) { $line('keep', 'Keep', $bk !== [] ? implode('; ', $bk) : 'Every row it finds', $ak !== [] ? implode('; ', $ak) : 'Every row it finds'); }
        return $out;
    }

    /** The keys whose text differs between two snapshots of lines(). @return list<string> */
    public static function changed(array $before, array $after): array
    {
        return array_values(array_filter(array_keys($after), static fn($k) => array_key_exists($k, $before) && $before[$k] !== $after[$k]));
    }

    private static function host(string $s): string
    {
        $s = trim($s);
        $h = parse_url(str_contains($s, '://') ? $s : 'https://' . $s, PHP_URL_HOST) ?: $s;
        return (string) preg_replace('/^www\./', '', strtolower((string) $h));
    }

    /** The first letter in lower case: a label or the reading's words inside a sentence. */
    private static function lower(string $s): string
    {
        $s = trim($s);
        return mb_strtolower(mb_substr($s, 0, 1)) . mb_substr($s, 1);
    }
}
