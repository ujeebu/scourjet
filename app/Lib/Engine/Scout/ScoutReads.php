<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Engine\Run\LoopParts;
use App\Lib\Harvester\Frontier\Cursor;

/**
 * A first answer's rows as the pass's starting candidates (the parked scout_answer): each page its rows cite (the plan's
 * v2.scout, ScoutAnswer::toBody) is read once, a page several rows cite once, as any page is read and extracted; the rows it
 * gives go through the usual checks (kind, place, ranges, duplicates) with that page as their source, so a row is kept only
 * from what its page shows. The reads are actions of their own (Run\Family scout:<host>, one page a step), ranked with the
 * other actions (Run\PlanPriors gives the pages the plan's ranks in turn with its actions) and paid from the pass's credits.
 *
 * What the pages gave is counted (trace(), the pass's v2 trace, and one line in the Log): the pages read, failed or not
 * reached, and each cited row on its page (an entry the page gave names it), not on its page (dropped: "scout rows not on
 * their page"; of those, the ones the page's text names though no entry was read for them), or on a page not read.
 */
final class ScoutReads
{
    /** A cursor's param that makes it a first answer's page read. */
    public const PARAM = 'scout';

    /** Examples of rows not on their page kept in the trace. */
    private const EXAMPLES = 5;

    /** @var array<string, array{url: string, rows: list<string>, status: string, before: int}> pageKey => the page, its rows' names, what became of it */
    private array $pages = [];
    /** @var array<string, array<string, string>> pageKey => row name => on_page | in_text | not_on_page */
    private array $rows = [];
    /** @var array<string, string> the frontier id of each cited page's read => its pageKey */
    private array $byId = [];

    /**
     * @param list<array{url: string, rows: list<string>}> $pages
     * @param array{from: string, searched: bool, rows: int} $about
     */
    public function __construct(array $pages, private readonly array $about)
    {
        foreach ($pages as $p) {
            $url = trim((string) $p['url']);
            if (preg_match('#^https?://[^/\s?\#]+#i', $url) !== 1) { continue; }
            $k = ScoutAnswer::pageKey($url);
            $names = array_values(array_filter(array_map(static fn($n): string => trim((string) $n), (array) $p['rows']), 'strlen'));
            if (isset($this->pages[$k])) { $this->pages[$k]['rows'] = array_values(array_unique([...$this->pages[$k]['rows'], ...$names])); continue; }
            $this->pages[$k] = ['url' => $url, 'rows' => $names, 'status' => 'unread', 'before' => 0];
        }
    }

    /** The pass's first-answer reads from its plan's v2.scout, with the switch on; null when off or the plan holds no page. */
    public static function forPass(array $planBody): ?self
    {
        $s = $planBody['v2']['scout'] ?? null;
        if (!is_array($s) || !Scout::on()) { return null; }
        $pages = array_values(array_filter((array) ($s['pages'] ?? []), static fn($p): bool => is_array($p) && is_string($p['url'] ?? null)));
        $reads = new self(array_map(static fn(array $p): array => ['url' => (string) $p['url'], 'rows' => (array) ($p['rows'] ?? [])], $pages),
            ['from' => (string) ($s['from'] ?? ''), 'searched' => !empty($s['searched']), 'rows' => (int) ($s['rows'] ?? 0)]);
        return $reads->pages !== [] ? $reads : null;
    }

    /** True for a first answer's page read. */
    public static function isScout(Cursor $c): bool
    {
        return !empty($c->params[self::PARAM]);
    }

    /** The read of one cited page: a root of its own, never the plan's (a new plan version does not prune it). */
    public static function cursor(string $url): Cursor
    {
        return new Cursor(Cursor::SEED_URL, $url, Cursor::hostOf($url), [self::PARAM => true], Cursor::FROM_POLICY);
    }

    /**
     * At the pass's start: each cited page joins the frontier as a read (a page already there, the plan's own listing or an
     * earlier pass's read, stays as it is), and every page the pass's steps hand on is looked at for the cited rows.
     */
    public function start(LoopParts $p): void
    {
        foreach ($this->pages as $k => $page) {
            $p->frontier->add(self::cursor($page['url']));
            $this->pages[$k]['before'] = $p->frontier->get(self::idOf($page['url']))?->pagesRead ?? 0;
            $this->byId[self::idOf($page['url'])] = $k;
        }
        $p->stepper->save();
        $p->stepper->onPage($this->sawPage(...));
    }

    /**
     * A page a step handed to the pipeline (its candidates as the page gave them): when it is a cited page (its address, the
     * first page of a cited page's read when the reader read the page's own version in another language, or a page a cited
     * page handed on: its items' own pages when they are another kind than one row), each of its rows is on the page when an
     * entry names it, else not (and whether the page's text names it). A row once on its page stays on it.
     *
     * @param list<array{data: array<string, mixed>, provenance: array<string, mixed>}> $candidates
     * @param array<string, mixed> $meta
     */
    public function sawPage(array $candidates, array $meta, ?Cursor $cursor): void
    {
        $k = ScoutAnswer::pageKey((string) ($meta['url'] ?? ''));
        if (!isset($this->pages[$k]) && $cursor !== null) {
            if (self::isScout($cursor) && (int) ($meta['page'] ?? 1) === 1) {
                $k = ScoutAnswer::pageKey($cursor->value);
            } elseif ($cursor->parent !== null && isset($this->byId[$cursor->parent])) {
                $k = $this->byId[$cursor->parent];
            }
        }
        // A page an earlier pass read was counted in that pass (its rows' leads followed now, say): never twice.
        if (!isset($this->pages[$k]) || $this->pages[$k]['before'] > 0) { return; }
        $this->pages[$k]['status'] = 'read';
        $text = is_string($meta['page_text'] ?? null) ? $meta['page_text'] : '';
        foreach ($this->pages[$k]['rows'] as $name) {
            if (($this->rows[$k][$name] ?? '') === 'on_page') { continue; }
            $on = false;
            foreach ($candidates as $c) {
                if (is_array($c['data'] ?? null) && ScoutNames::inEntry($name, $c['data'])) { $on = true; break; }
            }
            $this->rows[$k][$name] = $on ? 'on_page' : (($this->rows[$k][$name] ?? '') === 'in_text' || ScoutNames::inText($name, $text) ? 'in_text' : 'not_on_page');
        }
    }

    /**
     * At the pass's end: a cited page no step handed on was read with nothing in it (its rows not on it), could not be read
     * (blocked, not found, failed), was read in an earlier pass, or was not reached. The Log says what the pages gave.
     */
    public function finish(LoopParts $p): void
    {
        foreach ($this->pages as $k => $page) {
            if ($page['status'] !== 'unread') { continue; }
            $c = $p->frontier->get(self::idOf($page['url']));
            $this->pages[$k]['status'] = match (true) {
                $page['before'] > 0 => 'read_before',
                $c === null => 'not_reached',
                $c->pagesRead > 0 => 'read',
                $c->state === Cursor::BLOCKED || $c->lastError !== null || !$c->isOpen() => 'failed',
                default => 'not_reached',
            };
            if ($this->pages[$k]['status'] === 'read') {
                foreach ($page['rows'] as $name) { $this->rows[$k][$name] ??= 'not_on_page'; }
            }
        }
        if (($line = $this->notice()) !== null) { $p->events->notice($line); }
    }

    /**
     * What the first answer's pages gave in this pass: its pages read, failed, not reached or read before, and its rows on their
     * page, not on their page (with those its page's text names) and on a page not read, with a few rows not on their page.
     *
     * @return array<string, mixed>
     */
    public function trace(): array
    {
        $status = array_count_values(array_column($this->pages, 'status'));
        $rows = ['on_page' => 0, 'not_on_page' => 0, 'named_in_text' => 0, 'unread' => 0];
        $examples = [];
        foreach ($this->pages as $k => $page) {
            foreach ($page['rows'] as $name) {
                $s = $page['status'] === 'read' ? ($this->rows[$k][$name] ?? 'not_on_page') : 'unread';
                if ($page['status'] === 'read_before') { continue; }
                if ($s === 'on_page') { $rows['on_page']++; continue; }
                if ($s === 'unread') { $rows['unread']++; continue; }
                $rows['not_on_page']++;
                if ($s === 'in_text') { $rows['named_in_text']++; }
                if (count($examples) < self::EXAMPLES) { $examples[] = ['name' => $name, 'url' => $page['url']] + ($s === 'in_text' ? ['named_in_text' => true] : []); }
            }
        }
        return $this->about + ['pages' => count($this->pages), 'pages_read' => $status['read'] ?? 0, 'pages_failed' => $status['failed'] ?? 0,
            'pages_not_reached' => ($status['not_reached'] ?? 0) + ($status['unread'] ?? 0), 'pages_read_before' => $status['read_before'] ?? 0]
            + $rows + ['not_on_page_examples' => $examples];
    }

    /** The Log's line on what the first answer's pages gave this pass (null: none of its pages was tried). */
    public function notice(): ?string
    {
        $t = $this->trace();
        if ($t['pages_read'] + $t['pages_failed'] === 0) { return null; }
        $cited = $t['on_page'] + $t['not_on_page'];
        $unread = $t['pages_failed'] + $t['pages_not_reached'];
        return sprintf('The first answer\'s pages: %d of %d read. Of the %d %s they cite, %d %s on %s page and went through the usual checks, %d %s not and %s dropped%s.%s',
            $t['pages_read'], $t['pages'], $cited, $cited === 1 ? 'row' : 'rows', $t['on_page'], $t['on_page'] === 1 ? 'was' : 'were', $t['on_page'] === 1 ? 'its' : 'their',
            $t['not_on_page'], $t['not_on_page'] === 1 ? 'was' : 'were', $t['not_on_page'] === 1 ? 'was' : 'were',
            $t['named_in_text'] > 0 ? ' (' . $t['named_in_text'] . ' named in the page\'s text, read as no entry)' : '',
            $unread > 0 ? sprintf(' %d %s could not be read or %s not reached.', $unread, $unread === 1 ? 'page' : 'pages', $unread === 1 ? 'was' : 'were') : '');
    }

    /** The frontier id of a cited page's read (a page read by any cursor of its address: a seed, a listing). */
    private static function idOf(string $url): string
    {
        return Cursor::idFor(Cursor::SEED_URL, $url);
    }
}
