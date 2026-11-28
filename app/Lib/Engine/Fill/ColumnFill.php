<?php

declare(strict_types=1);

namespace App\Lib\Engine\Fill;

use App\Lib\Engine\Run\{ActionModel, RowValue};
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Campaign\{CampaignScheduler, PassEvents};
use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, PageLinks, RowPages, TargetedReader};
use App\Lib\Harvester\Entity\{FillStore, GapFiller, IdentityTokens, ItemQualifiers, Normalizer, SchemaFields};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Reveal\{RevealControls, RevealOptions, RevealSetup};

/**
 * Engine v2's column fill (the parked column_fill; goal A, completeness): the stored rows' empty required columns are filled
 * on purpose, from each entry's own pages (ColumnFillCandidates: its detail page already known, else its own site's home
 * page and the page the column's meaning names, ColumnPages), each page read once and asked for the missing columns alone,
 * through the gap fill's targeted-read path (its checks, the page cache and, on the row's save, the evidence gate when it is
 * on: a value its page does not show is not kept).
 *
 * The required columns: the search's columns the person sees, less the row's name, the request item's qualifiers (the
 * request's conditions, which the checks read) and links that are no website.
 *
 * - **Ranked with the other families** (after each batch of the action loop, round()): a column is read while it is being
 *   explored (its first column_fill.explore_reads pages) and then only while its useful values per credit (each value filled
 *   is worth 1/N of a row of N wanted columns, as RowValue counts it; its prior column_fill.prior_fill a read at
 *   column_fill.read_credits, worth action.prior_weight_credits of evidence) are no worse than the best action the pass may
 *   run otherwise (ActionModel::bestScore). A round reads at most as many pages as the batch's discovery did (at least
 *   CampaignScheduler::GAP_FILL_MIN_READS).
 * - **A share of the budget**: while discovery runs, at most column_fill.share of the pass's credit cap in all; once it is over
 *   (its row target met, nothing left to read, its time: closing()), what is left of column_fill.closing_share.
 * - **Stops a column once it stops paying**: column_fill.zero_streak pages in a row asked for it filled nothing.
 * - **Reveals** (with page reveals on): a page whose HTML shows a control of a still-empty column's kind is revealed once
 *   after the closing round (the reveal reader, auto-detected controls) and read for those columns.
 *
 * Its numbers per column (pages, credits, values, by source) are the pass's trace (trace()); what it filled is said in the Log.
 */
final class ColumnFill
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'column_fill';

    /** @var array<string, list<string>> column => the kinds of page it is likely on */
    private array $required = [];
    /** @var array<string, list<string>> column => what it is about, then the request's subject */
    private array $phrases = [];
    /** @var array<string, string> */
    private array $types = [];
    private int $wanted = 1;
    /** @var array<string, array{reads: int, credits: float, filled: int, dry: int, stopped: ?string, sources: array<string, array{reads: int, filled: int, unread: int}>}> */
    private array $stats = [];
    private float $spent = 0.0;
    private int $rounds = 0;
    private int $fresh = 0;
    private int $unread = 0;
    /** @var array<string, array{url: string, fields: list<string>, kinds: list<string>, source: string}> row id => a page to reveal */
    private array $reveals = [];
    /** @var array{pages: int, filled: int, credits: float} */
    private array $revealed = ['pages' => 0, 'filled' => 0, 'credits' => 0.0];
    private bool $closed = false;
    private readonly ColumnPages $rules;

    /**
     * @param array<string, mixed> $sources the search's sources (its item, terms, kind words, place)
     * @param float $creditCap the pass's credit cap (0: none, the shares cap nothing)
     * @param ?\Closure(string): list<string> $dropped the fields the detail phase dropped on a host
     */
    public function __construct(
        private readonly GapFiller $filler,
        private readonly FillStore $store,
        private readonly array $sources,
        private readonly float $creditCap,
        private readonly CostMeter $meter,
        private readonly CampaignScheduler $scheduler,
        private readonly PassEvents $events,
        private readonly ?RevealSetup $reveal = null,
        private readonly ?\Closure $dropped = null,
        ?ColumnPages $rules = null,
    ) {
        $this->rules = $rules ?? ColumnPages::load();
    }

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The pass's column fill: null with the switch off, or with no gap filler or row store. @param array<string, mixed> $sources */
    public static function forPass(?GapFiller $filler, ?FillStore $store, array $sources, float $creditCap, CostMeter $meter, CampaignScheduler $scheduler,
        PassEvents $events, ?RevealSetup $reveal = null, ?\Closure $dropped = null): ?self
    {
        if (!self::on() || $filler === null || $store === null) { return null; }
        return new self($filler, $store, $sources, $creditCap, $meter, $scheduler, $events, $reveal, $dropped, ColumnPages::load());
    }

    /** Before the loop: the required columns, of the columns the person sees (less those they hid). @param list<string> $hidden */
    public function begin(array $hidden = []): void
    {
        $schema = $this->store->schema();
        $value = RowValue::of($schema, $hidden);
        $this->wanted = max(1, count($value->wanted()));
        $identity = Normalizer::identityFieldName($schema);
        $item = ItemQualifiers::of($this->sources['item'] ?? null);
        $qualifiers = array_keys($item['qualifiers'] ?? []);
        $readable = SchemaFields::pageReadable($schema);
        $this->types = SchemaFields::types($schema);
        $descriptions = [];
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            $descriptions[$name] = is_array($f) && is_string($f['description'] ?? null) ? $f['description'] : '';
        }
        $subject = $this->subjectPhrases($item);
        $this->required = [];
        foreach ($value->wanted() as $c) {
            if ($c === $identity || in_array($c, $qualifiers, true) || !in_array($c, $readable, true)) { continue; }
            $this->required[$c] = $this->rules->kindsFor($c, $this->types[$c] ?? 'string', $descriptions[$c] ?? '');
            $own = $this->rules->subjectOf($c);
            $this->phrases[$c] = array_values(array_unique(array_filter([$own, ...$subject], 'strlen')));
            $this->stats[$c] ??= ['reads' => 0, 'credits' => 0.0, 'filled' => 0, 'dry' => 0, 'stopped' => null, 'sources' => []];
        }
    }

    /** @return list<string> the required columns */
    public function columns(): array
    {
        return array_keys($this->required);
    }

    /**
     * After a batch of discovery that read $pages pages: one round for the rows lacking required columns, each column read
     * while it pays against the best other action, within the share and at most that many pages.
     *
     * @param callable(\App\Lib\Harvester\Frontier\Cursor): bool $eligible
     */
    public function round(ActionModel $model, Frontier $frontier, callable $eligible, int $pages): void
    {
        if ($this->required === [] || $this->closed || $this->scheduler->isHalted() || $this->scheduler->fillStop()) { return; }
        $cap = $this->creditCap > 0 ? (float) Thresholds::get('column_fill.share') * $this->creditCap : 0.0;
        if ($cap > 0.0 && $this->spent >= $cap) { return; }
        $best = $model->bestScore($frontier, $eligible, static fn(string $key): bool => false);
        $this->run(fn(string $c): bool => $this->open($c, $best), max(CampaignScheduler::GAP_FILL_MIN_READS, $pages), $cap);
    }

    /** Discovery is over: the rows' required columns read while each pays, within what is left of the closing share; then reveals. */
    public function closing(): void
    {
        if ($this->required === [] || $this->closed || $this->scheduler->isHalted()) { return; }
        $this->closed = true;
        $cap = $this->creditCap > 0 ? (float) Thresholds::get('column_fill.closing_share') * $this->creditCap : 0.0;
        if ($cap <= 0.0 || $this->spent < $cap) {
            $this->run(fn(string $c): bool => $this->open($c, null), null, $cap);
            $this->revealPages($cap);
        }
        $this->say();
    }

    /** @return array<string, mixed> what the fill did: per column its pages, credits, values filled and sources, the reveals */
    public function trace(): array
    {
        $cols = [];
        foreach ($this->stats as $c => $s) {
            $cols[$c] = ['kinds' => $this->required[$c] ?? [], 'pages' => $s['reads'], 'credits' => round($s['credits'], 2), 'filled' => $s['filled'], 'stopped' => $s['stopped'],
                'sources' => $s['sources']];
        }
        return ['rounds' => $this->rounds, 'credits' => round($this->spent, 2), 'pages_fetched' => $this->fresh, 'unread' => $this->unread,
            'columns' => $cols, 'reveals' => ['pages' => $this->revealed['pages'], 'filled' => $this->revealed['filled'], 'credits' => round($this->revealed['credits'], 2)]];
    }

    /**
     * A column may be read now: not stopped, and still explored or paying: its useful values per credit (prior included) no
     * worse than the best other action's useful rows per credit ($best; null: nothing else may run).
     */
    private function open(string $c, ?float $best): bool
    {
        $s = $this->stats[$c] ?? null;
        if ($s === null || $s['stopped'] !== null) { return false; }
        $live = $this->live[$c] ?? ['reads' => 0, 'dry' => $s['dry']];
        if ($live['dry'] >= max(1, (int) Thresholds::get('column_fill.zero_streak'))) { return false; }   // left at the round's end
        if ($s['reads'] + $live['reads'] < (int) Thresholds::get('column_fill.explore_reads') || $best === null) { return true; }
        return $this->rate($c) >= $best;
    }

    /**
     * A column's useful values per credit: each value filled worth 1/N of a row (the round under way counts what its reads
     * gave so far, at the pass's credits a page), its prior worth action.prior_weight_credits.
     */
    public function rate(string $c): float
    {
        $s = $this->stats[$c] ?? ['credits' => 0.0, 'filled' => 0];
        $live = $this->live[$c] ?? ['found' => 0, 'credits' => 0.0];
        $weight = (float) Thresholds::get('action.prior_weight_credits');
        $prior = (float) Thresholds::get('column_fill.prior_fill') / $this->wanted / max(1e-9, (float) Thresholds::get('column_fill.read_credits'));
        return ($prior * $weight + ($s['filled'] + $live['found']) / $this->wanted) / ($weight + $s['credits'] + $live['credits']);
    }

    /** @var array<string, array{reads: int, dry: int, found: int, credits: float}> column => what the round under way read for it so far */
    private array $live = [];

    /**
     * A page the round under way read (ColumnFillCandidates' log entry), counted at once for the columns it was asked for, so the
     * explore count, the rate and the zero-yield rule hold within the round; the round's end counts it again from what was kept.
     *
     * @param array{asked: list<string>, found: list<string>, fresh: bool, read: bool} $e
     */
    private function noteRead(array $e): void
    {
        if (!$e['read']) { return; }
        $perPage = $this->fresh > 0 && $this->spent > 0.0 ? $this->spent / $this->fresh : (float) Thresholds::get('column_fill.read_credits');
        foreach ($e['asked'] as $c) {
            $l = $this->live[$c] ?? ['reads' => 0, 'dry' => (int) ($this->stats[$c]['dry'] ?? 0), 'found' => 0, 'credits' => 0.0];
            $l['reads']++;
            $l['credits'] += $e['fresh'] ? $perPage / max(1, count($e['asked'])) : 0.0;
            if (in_array($c, $e['found'], true)) { $l['found']++; $l['dry'] = 0; } else { $l['dry']++; }
            $this->live[$c] = $l;
        }
    }

    /** One round of reads for the open columns, at most $maxReads pages fetched (null: no limit), within $cap credits in all (0: none). */
    private function run(\Closure $open, ?int $maxReads, float $cap): void
    {
        $before = $this->filledNow();
        $start = $this->meter->total();
        $this->live = [];
        $provider = new ColumnFillCandidates($this->required, $this->rules, $this->phrases, $open, max(1, (int) Thresholds::get('column_fill.pages_per_row')),
            $this->types, $this->dropped, $this->reveal !== null ? new RevealControls($this->reveal->vocabulary) : null, $this->noteRead(...));
        $this->filler->stopWhen(fn(): bool => $this->scheduler->fillStop() || ($cap > 0.0 && $this->spent + ($this->meter->total() - $start) >= $cap));
        $this->filler->readWith($this->store, $provider, $maxReads);
        $credits = $this->meter->total() - $start;
        $this->spent += $credits;
        $this->rounds++;
        $this->live = [];
        $filled = $this->learn($provider->log, $before, $credits);
        $this->reveals += $provider->reveals;
        if ($filled > 0) {
            $this->events->emit('filling empty columns from the entries\' own pages: ' . $filled . ' ' . ($filled === 1 ? 'value' : 'values'));
        }
    }

    /**
     * What a round did, per column: its pages (each page asked for it), their credits (a fetched page's share, split over the
     * columns it was asked for), the values kept (a row's column empty before and filled after, from a column read), each
     * credited to the page that gave it; then the zero-yield rule. The values filled.
     *
     * @param list<array{row: string, url: string, source: string, asked: list<string>, found: list<string>, fresh: bool, read: bool}> $log
     * @param array<string, array<string, true>> $before row id => its required columns filled before the round
     */
    private function learn(array $log, array $before, float $credits): int
    {
        $after = $this->filledNow(true);
        $fresh = count(array_filter($log, static fn(array $e): bool => $e['fresh']));
        $this->fresh += $fresh;
        $perPage = $fresh > 0 ? $credits / $fresh : 0.0;
        // A row's column a column read filled (empty before, its value's source a column read now), credited to the page that
        // gave it: the one whose read gave it (its value may cite another page), else the page its source cites.
        $gave = [];
        foreach ($after as $id => $cols) {
            foreach ($cols as $c => $url) {
                if (!isset($before[$id][$c]) && is_string($url)) { $gave[$id . "\0" . $c] = $url; }
            }
        }
        $at = [];
        foreach ($log as $i => $e) {
            foreach ($e['found'] as $c) { if (isset($gave[$e['row'] . "\0" . $c])) { $at[$e['row'] . "\0" . $c] = $i; } }
            foreach ($e['asked'] as $c) {
                $key = $e['row'] . "\0" . $c;
                if (isset($gave[$key]) && !isset($at[$key]) && $gave[$key] === PageLinks::canonical($e['url'])) { $at[$key] = $i; }
            }
        }
        $filled = 0;
        foreach ($log as $i => $e) {
            if (!$e['read']) { $this->unread++; }
            foreach ($e['asked'] as $c) {
                if (!isset($this->stats[$c])) { continue; }
                $src = $this->stats[$c]['sources'][$e['source']] ?? ['reads' => 0, 'filled' => 0, 'unread' => 0];
                if (!$e['read']) {
                    $src['unread']++;
                } else {
                    $this->stats[$c]['reads']++;
                    $src['reads']++;
                    $this->stats[$c]['credits'] += $e['fresh'] ? $perPage / max(1, count($e['asked'])) : 0.0;
                    if (($at[$e['row'] . "\0" . $c] ?? null) === $i) {
                        $this->stats[$c]['filled']++;
                        $this->stats[$c]['dry'] = 0;
                        $src['filled']++;
                        $filled++;
                    } else {
                        $this->stats[$c]['dry']++;
                    }
                }
                $this->stats[$c]['sources'][$e['source']] = $src;
            }
        }
        $streak = max(1, (int) Thresholds::get('column_fill.zero_streak'));
        foreach ($this->stats as $c => $s) {
            if ($s['stopped'] === null && $s['dry'] >= $streak) {
                $this->stats[$c]['stopped'] = 'zero_streak';
                $this->events->notice('Stopped filling ' . $c . ' from the entries\' own pages: its last ' . $s['dry'] . ' pages read for it filled nothing');
            }
        }
        return $filled;
    }

    /**
     * The required columns each stored row holds, with the page a column read gave it ($sources: its column source's
     * canonical url, true when another way filled it).
     *
     * @return array<string, array<string, string|true>>
     */
    private function filledNow(bool $sources = false): array
    {
        $out = [];
        foreach ($this->store->rows() as $r) {
            foreach (array_keys($this->required) as $c) {
                if (RowPages::isEmpty($r->fields[$c] ?? null)) { continue; }
                $out[$r->id][$c] = $sources ? (self::columnSource($r, $c) ?? true) : true;
            }
        }
        return $out;
    }

    /** The page a column read or its reveal gave a row's value from (its field source of via column or reveal holding the value), canonical; null: none. */
    private static function columnSource(DatasetRow $r, string $c): ?string
    {
        $v = $r->fields[$c] ?? null;
        foreach (array_reverse((array) ($r->fieldSources[$c] ?? [])) as $e) {
            if (is_array($e) && in_array($e['via'] ?? '', [AttemptRecord::COLUMN, AttemptRecord::REVEAL], true) && is_scalar($v) && is_scalar($e['value'] ?? null)
                && trim((string) $e['value']) === trim((string) $v) && is_string($e['url'] ?? null)) {
                return PageLinks::canonical($e['url']);
            }
        }
        return null;
    }

    /**
     * The pages queued for a reveal (their HTML shows a control of a still-empty column's kind), each revealed once and read
     * for those columns, within what is left of $cap; with page reveals off, none.
     */
    private function revealPages(float $cap): void
    {
        if ($this->reveal === null || $this->reveals === [] || $this->scheduler->fillStop()) { return; }
        $queue = $this->reveals;
        $this->reveals = [];
        $kinds = array_values(array_unique(array_merge(...array_map(static fn(array $q): array => $q['kinds'], array_values($queue)))));
        $reader = $this->reveal->reader;
        $reader->use(null, new RevealOptions($kinds));
        $targeted = new TargetedReader($reader, $this->reveal->guides);
        $start = $this->meter->total();
        $targeted->stopWhen(fn(): bool => $this->scheduler->fillStop() || ($cap > 0.0 && $this->spent + ($this->meter->total() - $start) >= $cap));
        $before = $this->filledNow();
        $provider = new ColumnReveals(array_slice($queue, 0, max(0, (int) Thresholds::get('column_fill.max_reveals')), true));
        $targeted->run($this->store, $provider);
        $credits = $this->meter->total() - $start;
        $this->spent += $credits;
        $this->revealed['credits'] += $credits;
        $this->revealed['pages'] += count(array_filter($provider->log, static fn(array $e): bool => $e['read']));
        $this->revealed['filled'] += $this->learn($provider->log, $before, $credits);
    }

    /** What the fill did, said once in the Log: per column the values it filled, its pages and credits. */
    private function say(): void
    {
        $parts = [];
        foreach ($this->stats as $c => $s) {
            if ($s['reads'] === 0) { continue; }
            $parts[] = $c . ' on ' . $s['filled'] . ' ' . ($s['filled'] === 1 ? 'row' : 'rows') . ' (' . $s['reads'] . ' ' . ($s['reads'] === 1 ? 'page' : 'pages') . ')';
        }
        if ($parts !== []) {
            $this->events->notice('Filled empty columns from the entries\' own pages: ' . implode('; ', $parts) . ', ' . (int) round($this->spent) . ' credits');
        }
    }

    /**
     * What the request is about, for links named for it (ColumnPages::SUBJECT): its item's qualifiers and name, its terms'
     * subject words, each phrase once, never one made only of what one row is (its kind's words) or the place.
     *
     * @param ?array{name: string, qualifiers: array<string, string>} $item
     * @return list<string>
     */
    private function subjectPhrases(?array $item): array
    {
        $kind = [];
        $u = is_array($this->sources['understanding'] ?? null) ? $this->sources['understanding'] : [];
        $kindTexts = [...(array) ($this->sources['entity_terms'] ?? []), (string) ($this->sources['entity_type'] ?? ''), (string) ($u['kind'] ?? ''),
            (string) ($u['kind_plural'] ?? ''), ...(array) ($u['kind_synonyms'] ?? []), (string) ($this->sources['serp_location'] ?? '')];
        $phrases = [...array_values($item['qualifiers'] ?? []), (string) ($item['name'] ?? '')];
        foreach ((array) ($this->sources['terms'] ?? []) as $t) {
            if (!is_array($t)) { continue; }
            $kindTexts = [...$kindTexts, ...(array) ($t['entity'] ?? [])];
            $phrases = [...$phrases, ...(array) ($t['subject'] ?? [])];
        }
        foreach ($kindTexts as $k) { foreach (explode(' ', IdentityTokens::fold((string) $k)) as $w) { if ($w !== '') { $kind[$w] = true; } } }
        $out = [];
        foreach ($phrases as $p) {
            $words = array_values(array_filter(explode(' ', IdentityTokens::fold((string) $p)), 'strlen'));
            if ($words === [] || array_diff($words, array_keys($kind)) === []) { continue; }
            $out[implode(' ', $words)] = true;
        }
        return array_keys($out);
    }
}
