<?php
namespace App\Lib\Harvester\Campaign;

use App\Lib\Clock;
use App\Lib\Harvester\Enrich\{DetailPhase, PageLinks, RevealCandidates, RowPages, TargetedReader};
use App\Lib\Harvester\Entity\{FillStore, Normalizer, SchemaFields};
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Reveal\{PageLayout, RevealControls, RevealOptions, RevealRecipe, RevealResult, RevealSetup};

/**
 * Page reveals as part of the detail phase: the values a host's detail pages hide behind a user
 * action ("view phone", "read more"). Generic and schema-driven: a host is revealed for the
 * fields its detail pages don't give (DetailPhase::dropped: read on learn_after pages or more and
 * seldom filled, this search or an earlier one), when
 *
 *  - its saved detail pages show reveal-type controls of those fields' kinds (a cheap static
 *    check of the saved HTML, RevealControls: contact for phone, email and url fields, expand for
 *    the others), and
 *  - no reveal failed on the host within Frontier::DROP_TTL (HostKnowledge::revealFailed).
 *
 * The first time in a search, the host is probed on at most reveal.probe_pages of its rows, one
 * page per way, in this order: the host's published recipe (Ujeebu's site guide), its learned
 * recipe (HostKnowledge, by page layout), auto-detection, then the reading LLM's recipe (asked at
 * most once per host and layout within DROP_TTL). The first way whose page fills a wanted field
 * is kept (an auto-detected one as the controls it clicked, a learned recipe) and the host's
 * rows are read with it from then on; when none does, the failure is recorded. A kept recipe
 * read on learn_after pages or more that fills fewer than DetailPhase::MIN_FILL_RATE of them is
 * unlearned, as a detail field is dropped.
 *
 * Reveal reads count as detail reads: the caller gives them what is left of the step's and the
 * host's detail limits, and the same stop check (credit cap, deadline, approval threshold).
 *
 * Each reveal fetched is logged as training data when the setup has a control log: the controls
 * it considered, joined with what the page's read gave (the wanted field types it filled) and
 * the row's result per wanted field (Training\ControlRecords).
 */
final class RevealReads
{
    /** @var array<string, array{on: bool, recipe: ?RevealRecipe, fields: list<string>, layout: string, kinds: list<string>, way?: string}> bare host => this search's reveal there */
    private array $hosts = [];
    private readonly TargetedReader $targeted;
    /** @var array<string,string> */
    private readonly array $types;
    /** @var ?callable(string $url): list<string> */
    private $copies;
    /** @var ?callable(string $message): void */
    private $notice;
    /** @var ?callable(): bool */
    private $stop = null;
    /** @var list<RevealResult> the reveals of the last readWith() */
    private array $last = [];

    /**
     * @param ?callable(string $url): list<string> $copies a page's saved copies
     * @param ?callable(string $message): void $notice
     */
    public function __construct(
        private readonly RevealSetup $setup,
        private readonly DetailPhase $phase,
        private readonly FillStore $store,
        private readonly ?HostKnowledge $knowledge,
        private readonly int $learnAfter,
        ?callable $copies,
        ?callable $notice = null,
    ) {
        $this->targeted = new TargetedReader($setup->reader, $setup->guides);
        $this->types = SchemaFields::types($store->schema());
        $this->copies = $copies;
        $this->notice = $notice;
    }

    /** The pass's stop check (credit cap, deadline, approval threshold, halt). */
    public function stopWhen(?callable $stop): void
    {
        $this->targeted->stopWhen($stop);
        $this->stop = $stop;
    }

    private function stopped(): bool
    {
        return $this->stop !== null && ($this->stop)();
    }

    /**
     * The fields $host's pages are revealed for this search: once probed, those of the way that
     * worked (none when none did); before, the fields its detail pages don't give, unless a
     * reveal failed on the host lately.
     *
     * @return list<string>
     */
    public function fieldsFor(string $host): array
    {
        $h = PageLinks::bare($host);
        if (isset($this->hosts[$h])) {
            return $this->hosts[$h]['on'] ? $this->hosts[$h]['fields'] : [];
        }
        if ($h === '' || $this->knowledge?->revealFailed($h, Frontier::DROP_TTL)) {
            return [];
        }
        return array_values(array_intersect($this->phase->candidates(), $this->phase->dropped($host)));
    }

    /**
     * Reveal reads of $host's rows ($urls: only those detail pages; null: any) for the fields its
     * detail pages don't give: the probe the first time, then reads with the way that worked.
     *
     * @param ?list<string> $urls
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int}>}
     */
    public function read(string $host, ?array $urls, int $limit): array
    {
        $out = self::none();
        $fields = $this->fieldsFor($host);
        if ($fields === [] || $limit <= 0) {
            return $out;
        }
        $h = PageLinks::bare($host);
        if (!isset($this->hosts[$h])) {
            $out = $this->probe($host, $fields, $urls, $limit);
            // A probe's one-page reads end as `stopped` when their page is used: only the pass's
            // own stop check stops the host's reads.
            $out['stopped'] = $this->stopped();
            $limit -= $out['pages'];
            if (!($this->hosts[$h]['on'] ?? false) || $limit <= 0 || $out['stopped']) {
                return $out;
            }
        }
        $s = $this->hosts[$h];
        $got = $this->readWith($host, $s['recipe'], $s['fields'], $s['kinds'], $urls, $limit, false, $s['way'] ?? null);
        if ($got['rows'] > 0 && $this->knowledge?->noteRevealYield($h, $s['layout'], $got['rows'], $got['filled_rows'], $this->learnAfter, DetailPhase::MIN_FILL_RATE)) {
            $this->hosts[$h]['on'] = false;
            $this->say($h . "'s pages no longer reveal " . implode(', ', $s['fields']) . ' on a click: no longer revealed');
        }
        return self::add($out, $got);
    }

    /**
     * Reveals of single-record pages on $host: rows the discovery read from one page of their own
     * (source single-page) whose read left a wanted field empty, when a saved copy of such a page
     * shows a reveal control of that field's kind and no reveal failed on the host lately. Per
     * page layout, one probe a search (the published recipe, the learned one, auto-detection, and
     * the reading LLM's only once two records of the host show the gap), then the host's other
     * records of that layout with the way that worked; within $limit pages and the stop check.
     *
     * @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int}>}
     */
    public function readSingles(string $host, int $limit): array
    {
        $out = self::none();
        $h = PageLinks::bare($host);
        if ($limit <= 0 || $h === '' || $this->knowledge?->revealFailed($h, Frontier::DROP_TTL)) {
            return $out;
        }
        $candidates = $this->phase->candidates();
        $groups = [];
        foreach ($this->store->allRows() as $row) {
            $url = (string) ($row->source['url'] ?? '');
            if ($row->reviewState === 'cut' || ($row->source['source'] ?? '') !== 'single-page' || $url === ''
                || PageLinks::bare((string) parse_url($url, PHP_URL_HOST)) !== $h) {
                continue;
            }
            $want = RevealCandidates::wantedOf($row, $candidates);
            if ($want !== []) {
                $layout = PageLayout::of($url);
                $groups[$layout]['urls'][] = $url;
                $groups[$layout]['fields'] = array_values(array_unique(array_merge($groups[$layout]['fields'] ?? [], $want)));
            }
        }
        foreach ($groups as $layout => $g) {
            if ($limit <= 0 || $this->stopped()) {
                break;
            }
            $key = self::singleKey($h, (string) $layout);
            if (!isset($this->hosts[$key])) {
                // Only the fields a saved copy shows a control for.
                $fields = array_values(array_filter($g['fields'], fn(string $f): bool => $this->savedPageWithControls($g['urls'], $this->kinds([$f])) !== null));
                if ($fields === []) {
                    $this->hosts[$key] = ['on' => false, 'recipe' => null, 'fields' => [], 'layout' => (string) $layout, 'kinds' => []];
                    continue;
                }
                $got = $this->probe($host, $fields, $g['urls'], $limit, true);
                $out = self::add($out, $got);
                $limit -= $got['pages'];
                if (!($this->hosts[$key]['on'] ?? false) || $limit <= 0 || $this->stopped()) {
                    continue;
                }
            }
            $s = $this->hosts[$key];
            if (!$s['on']) {
                continue;
            }
            $got = $this->readWith($host, $s['recipe'], $s['fields'], $s['kinds'], $g['urls'], $limit, true, $s['way'] ?? null);
            $limit -= $got['pages'];
            if ($got['rows'] > 0 && $this->knowledge?->noteRevealYield($h, $s['layout'], $got['rows'], $got['filled_rows'], $this->learnAfter, DetailPhase::MIN_FILL_RATE)) {
                $this->hosts[$key]['on'] = false;
            }
            $out = self::add($out, $got);
        }
        $out['stopped'] = $this->stopped();
        return $out;
    }

    private static function singleKey(string $host, string $layout): string
    {
        return "single\n" . $host . "\n" . $layout;
    }

    /**
     * The host's first reveal this search: one probe page per way, until a page fills a wanted
     * field or reveal.probe_pages pages are read.
     *
     * @param list<string> $fields
     * @param ?list<string> $urls
     */
    private function probe(string $host, array $fields, ?array $urls, int $limit, bool $single = false): array
    {
        $h = PageLinks::bare($host);
        $out = self::none();
        $links = (new RevealCandidates($host, $fields, $urls, null, $single))->links($this->store->allRows(), $this->store->schema());
        if ($links === []) {
            return $out;   // no row to probe on yet: decided on a later step
        }
        $kinds = $this->kinds($fields);
        $layout = PageLayout::of($links[0]);
        $key = $single ? self::singleKey($h, $layout) : $h;
        // The reading LLM is asked about single-record pages only once two records of the host
        // show the same gap (one page is too little to learn a layout from).
        $discover = !$single || count($links) >= 2;
        $this->hosts[$key] = ['on' => false, 'recipe' => null, 'fields' => $fields, 'layout' => $layout, 'kinds' => $kinds];
        $html = $this->savedPageWithControls($links, $kinds);
        if ($html === null) {
            return $out;   // its saved pages show no reveal control of those fields' kinds
        }
        $pages = min($limit, max(1, $this->setup->probePages));
        $errors = 0;
        // A way is asked for only once a page is left for it (the LLM's is the last).
        foreach ($this->ways($h, $layout, $kinds, $fields, $html, $discover) as $way => $recipe) {
            // A reveal that throws used a probe page (it may have been billed) but said nothing of
            // the way: the same way is tried on the next page, while pages are left.
            do {
                $got = $this->readWith($host, $recipe, $fields, $kinds, $urls, 1, $single, (string) $way);
                $out = self::add($out, $got);
                $pages -= $got['pages'];
                $errors += $got['errors'];
            } while ($got['errors'] > 0 && $got['rows'] === 0 && $pages > 0 && !$this->stopped());
            if ($got['filled'] > 0) {
                $keep = $this->kept($recipe, $kinds);
                $filled = array_keys(array_filter($got['by_field'], static fn(array $b): bool => $b[1] > 0));
                $this->knowledge?->noteRevealWorked($h, $layout, $keep->toArray(), array_values(array_map(fn($f): string => HostKnowledge::fieldKey(
                    $this->fieldOf((string) $f), $this->store->schema()), $filled)), $got['rows'], $got['filled_rows']);
                $this->hosts[$key] = ['on' => true, 'recipe' => $keep, 'fields' => $fields, 'layout' => $layout, 'kinds' => $kinds,
                    'way' => $way === 'llm' ? 'llm' : $keep->source];
                $this->say($h . "'s " . ($single ? 'pages' : 'detail pages') . ' hide ' . implode(', ', $fields) . ' behind a click: revealing them (' . $keep->source . ' recipe, '
                    . $this->setup->reader->driver()->name() . ')');
                return $out;
            }
            if (($got['rows'] === 0 && $got['errors'] === 0) || $this->stopped()) {
                if ($out['rows'] === 0 && $errors === 0) {
                    unset($this->hosts[$key]);   // nothing was probed: decided on a later step
                }
                return $out;
            }
            if ($pages <= 0) {
                break;
            }
        }
        if ($out['rows'] > 0 || $errors > 0) {
            $this->knowledge?->noteRevealFailed($h, $layout);
            $this->say($h . ': revealing ' . implode(', ', $fields) . ' gave nothing on ' . $out['rows'] . ' ' . ($out['rows'] === 1 ? 'page' : 'pages')
                . '; not tried there again for 30 days');
        }
        return $out;
    }

    /**
     * The ways to reveal the host's pages, in order, each tried at most once: its published
     * recipe, its learned one, auto-detection, the reading LLM's.
     *
     * @return iterable<string, RevealRecipe> keyed by the way: published, learned, auto, llm
     */
    private function ways(string $host, string $layout, array $kinds, array $fields, string $html, bool $discover = true): iterable
    {
        $seen = [];
        $v = $this->setup->vocabulary;
        $published = $this->setup->guides?->site($host)?->reveal;
        $learned = $this->knowledge?->reveal($host, $layout, Frontier::DROP_TTL)['recipe'] ?? null;
        foreach (['published' => $published === null ? null : ['source' => 'published'] + $published, 'learned' => $learned] as $way => $a) {
            $r = $a === null ? null : RevealRecipe::tryFrom($a, $v);
            if ($r !== null && !isset($seen[json_encode($r->scriptConfig())])) {
                $seen[json_encode($r->scriptConfig())] = true;
                yield $way => $r;
            }
        }
        $auto = RevealRecipe::auto($kinds);
        if (!isset($seen[json_encode($auto->scriptConfig())])) {
            yield 'auto' => $auto;
        }
        if ($discover && $this->setup->discovery !== null && !$this->knowledge?->revealDiscovered($host, $layout, Frontier::DROP_TTL)) {
            $this->knowledge?->noteRevealDiscovery($host, $layout);
            $missing = array_map(fn(string $f): string => $f . ' (' . ($this->types[$f] ?? 'string') . ')', $fields);
            $r = $this->setup->discovery->discover($html, $missing, $kinds);
            if ($r !== null && !isset($seen[json_encode($r->scriptConfig())])) {
                yield 'llm' => $r;
            }
        }
    }

    /**
     * The recipe kept for a way that worked: an auto-detected reveal as the controls it clicked
     * that changed the page (a learned recipe, tried first next time), else the way itself.
     */
    private function kept(RevealRecipe $recipe, array $kinds): RevealRecipe
    {
        $at = gmdate('Y-m-d\TH:i:s\Z', Clock::now());
        if ($recipe->isAuto()) {
            $controls = [];
            foreach ($this->last as $r) {
                $controls = array_merge($controls, $r->clickedControls());
            }
            $learned = $controls === [] ? null : RevealRecipe::tryFrom(['kinds' => $kinds, 'click' => array_slice(array_values(array_unique($controls, SORT_REGULAR)), 0, RevealRecipe::MAX_CLICKS),
                'max_clicks' => min(RevealRecipe::MAX_CLICKS, max(1, count($controls))), 'source' => 'learned'], $this->setup->vocabulary);
            if ($learned !== null) {
                return $learned->verified('learned', $at, null);
            }
        }
        return $recipe->verified($recipe->source === 'published' ? 'published' : ($recipe->isAuto() ? 'auto' : 'learned'), $at, null);
    }

    /**
     * Reveal reads of the host's rows with $recipe (at most $maxReads pages fetched).
     *
     * @param list<string> $fields
     * @param list<string> $kinds
     * @param ?list<string> $urls
     */
    private function readWith(string $host, ?RevealRecipe $recipe, array $fields, array $kinds, ?array $urls, int $maxReads, bool $single = false, ?string $way = null): array
    {
        $reader = $this->setup->reader;
        $reader->drain();
        $reader->drainFetched();
        $reader->use($recipe, new RevealOptions($kinds));
        $candidates = new RevealCandidates($host, $fields, $urls, $this->setup->relay, $single);
        $got = $this->targeted->run($this->store, $candidates, $maxReads);
        $this->last = $reader->drain();
        $this->logControls($way ?? ($recipe === null ? 'auto' : $recipe->source), $kinds, $candidates, $reader->drainFetched());
        // A reveal that threw is a page all the same: it may have been billed, and it counts
        // against the detail limits.
        $got['errors'] = count($reader->drainErrors());
        $got['pages'] += $got['errors'];
        $credits = array_sum(array_map(static fn(RevealResult $r): int => $r->credits, $this->last));
        $this->knowledge?->noteRevealSpend(PageLinks::bare($host), (float) $credits, count($this->last));
        foreach ($this->last as $r) {
            if ($r->barrier !== null) {
                $this->say(PageLinks::bare($host) . ': a reveal stopped at a ' . str_replace('_', ' ', $r->barrier) . ' barrier');
                break;
            }
        }
        return $got;
    }

    /**
     * Logs the controls each fetched reveal considered (the setup's control log), joined with
     * its page's read: the wanted field types the read gave, and the row's result per wanted
     * field type once the read was merged. A reveal whose page was not read is logged unread.
     *
     * @param list<string> $kinds
     * @param list<array{url: string, result: RevealResult}> $fetched
     */
    private function logControls(string $way, array $kinds, RevealCandidates $candidates, array $fetched): void
    {
        $log = $this->setup->controlLog;
        if ($log === null || $fetched === []) {
            return;
        }
        $pages = [];
        foreach ($candidates->results() as $res) {
            $pages[$res['url']] ??= $res;
        }
        $rows = [];
        foreach ($this->store->allRows() as $row) {
            $rows[$row->id] = $row;
        }
        foreach ($fetched as $f) {
            $res = $pages[$f['url']] ?? null;
            $page = ['read' => false, 'fields' => [], 'final' => []];
            if ($res !== null && $res['read']) {
                $page['read'] = true;
                $row = $rows[$res['row']] ?? null;
                foreach ($res['want'] as $field) {
                    $type = $this->types[$field] ?? 'string';
                    if (!RowPages::isEmpty($res['values'][$field] ?? null)) {
                        $page['fields'][] = $type;
                    }
                    $filled = $row !== null && !RowPages::isEmpty($row->fields[$field] ?? null);
                    $page['final'][$type] = ($page['final'][$type] ?? '') === 'filled' || $filled ? 'filled' : 'not';
                }
            }
            $log->reveal($f['result'], $f['url'], $way, $kinds, $page);
        }
    }

    /** A saved copy of one of $links (the first few) that shows a reveal control of $kinds, or null. @param list<string> $links */
    private function savedPageWithControls(array $links, array $kinds): ?string
    {
        if ($this->copies === null) {
            return null;
        }
        $controls = new RevealControls($this->setup->vocabulary);
        foreach (array_slice($links, 0, 5) as $url) {
            foreach (($this->copies)($url) as $body) {
                if (is_string($body) && stripos($body, '<') !== false && $controls->has($body, $kinds)) {
                    return $body;
                }
            }
        }
        return null;
    }

    /** The kinds of control that reveal $fields: contact for phone, email and url fields, expand for the others. @return list<string> */
    private function kinds(array $fields): array
    {
        $kinds = [];
        foreach ($fields as $f) {
            $kinds[] = in_array($this->types[$f] ?? 'string', ['phone', 'email', 'url'], true) ? 'contact' : 'expand';
        }
        return array_values(array_unique($kinds));
    }

    private function fieldOf(string $name): mixed
    {
        foreach ($this->store->schema() as $f) {
            if (Normalizer::describe($f)[0] === $name) {
                return $f;
            }
        }
        return $name;
    }

    private function say(string $message): void
    {
        if ($this->notice !== null) {
            ($this->notice)($message);
        }
    }

    /** @return array{rows:int, filled:int, filled_rows:int, pages:int, stopped:bool, by_field: array<string, array{0:int, 1:int}>} */
    private static function none(): array
    {
        return ['rows' => 0, 'filled' => 0, 'filled_rows' => 0, 'pages' => 0, 'stopped' => false, 'by_field' => []];
    }

    private static function add(array $a, array $b): array
    {
        foreach (['rows', 'filled', 'filled_rows', 'pages'] as $k) {
            $a[$k] += $b[$k];
        }
        $a['stopped'] = $a['stopped'] || $b['stopped'];
        $a['errors'] = ($a['errors'] ?? 0) + ($b['errors'] ?? 0);
        foreach ($b['by_field'] as $f => [$r, $fl]) {
            $a['by_field'][$f] = [($a['by_field'][$f][0] ?? 0) + $r, ($a['by_field'][$f][1] ?? 0) + $fl];
        }
        return $a;
    }
}
