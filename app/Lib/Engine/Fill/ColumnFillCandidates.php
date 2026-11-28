<?php

declare(strict_types=1);

namespace App\Lib\Engine\Fill;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, Candidate, CandidateProvider, PageLinks, ReadContext, ReadTarget, RowPages};
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Reveal\RevealControls;

/**
 * The column fill's pages for a stored row whose required columns are empty (the parked column_fill), the cheapest likely
 * source first, each page read once for the columns it may give and asked for those alone (Candidate::$only):
 *
 * 1. the entry's own page already known: its detail page on a listing it was seen on, for the columns neither a detail read
 *    nor the gap fill read there, nor the detail phase dropped on its host;
 * 2. its own website (a website column that is its own site): its home page, for every column still empty;
 * 3. the home page's links to the pages a column's meaning names (ColumnPages: pricing, contact, about, a menu, a jobs page,
 *    a page named for what the column is about...), each column's likeliest page first, columns that share a page read
 *    together, at most $maxPages pages for the row in all.
 *
 * A column is wanted only while the step says it may be read ($open: its fill pays, or it is still being explored). It is
 * tried once a search (AttemptRecord::COLUMN), once every page planned for it was read or one gave it; a page that could not
 * be read is retried once in the search. Rows that lack the fewest required columns go first: filling them makes usable
 * rows. Each page read is noted (log) for the step's numbers, and a page whose HTML shows a control of a still-empty
 * column's kind (RevealControls: contact for links, phones and emails, expand for the rest) is queued for a reveal when the
 * pass reveals pages (reveals).
 */
final class ColumnFillCandidates implements CandidateProvider
{
    public const DETAIL = 'detail';
    public const HOME = 'site';
    /** A page of the own site of a kind (`page:<kind>`). */
    public const PAGE = 'page:';

    /** @var list<array{row: string, url: string, source: string, asked: list<string>, found: list<string>, fresh: bool, read: bool}> each page asked for, in order */
    public array $log = [];
    /** @var array<string, array{url: string, fields: list<string>, kinds: list<string>, source: string}> row id => the page to reveal for it */
    public array $reveals = [];

    /** @var ?callable(string $host): list<string> */
    private $dropped;

    /**
     * @param array<string, list<string>> $required each column the fill is for => the kinds of page it is likely on (ColumnPages)
     * @param array<string, list<string>> $phrases each column => what it is about, then the request's subject (for `subject` links)
     * @param \Closure(string): bool $open whether a column may be read now
     * @param array<string, string> $types column => type (for the reveal controls' kind)
     * @param ?callable(string $host): list<string> $dropped the fields the detail phase dropped on a host
     */
    public function __construct(
        private readonly array $required,
        private readonly ColumnPages $pages,
        private readonly array $phrases,
        private readonly \Closure $open,
        private readonly int $maxPages,
        private readonly array $types = [],
        ?callable $dropped = null,
        private readonly ?RevealControls $controls = null,
        /** Told each page read, as it is logged (the step counts it at once). */
        private readonly ?\Closure $onRead = null,
    ) {
        $this->dropped = $dropped;
    }

    public function via(): string
    {
        return AttemptRecord::COLUMN;
    }

    /** The rows that lack the fewest required columns first, then in the store's order; never a cut row. */
    public function rows(FillStore $store): array
    {
        $rows = array_values(array_filter($store->rows(), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut'));
        $missing = [];
        foreach ($rows as $i => $r) {
            $n = 0;
            foreach (array_keys($this->required) as $c) { $n += RowPages::isEmpty($r->fields[$c] ?? null) ? 1 : 0; }
            $missing[$i] = $n;
        }
        $keys = array_keys($rows);
        usort($keys, static fn(int $a, int $b): int => [$missing[$a], $a] <=> [$missing[$b], $b]);
        return array_map(static fn(int $i): DatasetRow => $rows[$i], $keys);
    }

    public function wanted(DatasetRow $row, ReadContext $ctx): array
    {
        $tried = AttemptRecord::of($row);
        $out = [];
        foreach (array_keys($this->required) as $c) {
            if (!RowPages::isEmpty($row->fields[$c] ?? null) || ($tried[$c][AttemptRecord::COLUMN][AttemptRecord::READ] ?? null) === $ctx->key) { continue; }
            if (($this->open)($c)) { $out[] = $c; }
        }
        return $out;
    }

    public function next(ReadTarget $t): ?Candidate
    {
        $ctx = $t->ctx;
        if ($t->step === 0) {
            $t->step = 1;
            $t->state['plan'] = [];
            $t->state['n'] = 0;
            $detail = RowPages::detailLinks($t->row, $ctx->schema)[0] ?? null;
            if ($detail !== null) {
                $done = AttemptRecord::of($t->row);
                $gone = $this->dropped !== null ? ($this->dropped)(PageLinks::bare((string) parse_url($detail, PHP_URL_HOST))) : [];
                $cols = array_values(array_filter($this->left($t), static fn(string $f): bool => !in_array($f, $gone, true)
                    && !isset($done[$f][AttemptRecord::DETAIL][AttemptRecord::READ]) && ($done[$f][AttemptRecord::FILL][AttemptRecord::READ] ?? null) !== $ctx->key));
                if ($cols !== []) { return $this->ask($t, $detail, $cols, self::DETAIL); }
            }
        }
        if ($t->step === 1) {
            $t->step = 2;
            $site = RowPages::ownSite($t->row->fields + $t->found, $ctx->schema, $ctx->normalizer, $ctx->websiteDirectories, $ctx->websiteHomes);
            $cols = array_values(array_diff($this->left($t), $ctx->websiteFields));
            if ($site !== null && $cols !== [] && $t->state['n'] < $this->maxPages) { return $this->ask($t, $site, $cols, self::HOME); }
        }
        while (($p = array_shift($t->state['plan'])) !== null) {
            if ($t->state['n'] >= $this->maxPages) { $t->state['plan'] = []; break; }
            $cols = array_values(array_intersect($p['fields'], $this->left($t)));
            if ($cols !== []) { return $this->ask($t, $p['url'], $cols, self::PAGE . $p['kind']); }
        }
        return null;
    }

    public function onPage(ReadTarget $t, Candidate $c, array $page): void
    {
        $found = array_values(array_intersect($c->fields, array_keys($page['values'])));
        $t->state['pending'] = [];
        $this->log[] = ['row' => $t->row->id, 'url' => $c->url, 'source' => $c->kind, 'asked' => $c->fields, 'found' => $found,
            'fresh' => (bool) ($page['fresh'] ?? false), 'read' => (bool) $page['read']];
        if ($this->onRead !== null) { ($this->onRead)($this->log[count($this->log) - 1]); }
        if ($page['attempted'] && !$page['read']) {
            $t->failed = array_merge($t->failed, $c->fields);
        }
        if (!$page['read']) { return; }
        $t->reads[] = ['fields' => $page['values'], 'url' => $c->url];
        $t->found += $page['values'];
        $t->state['asked'] = array_values(array_unique(array_merge($t->state['asked'] ?? [], $c->fields)));
        if ($c->kind === self::DETAIL) { $t->state['detail'] = $c->fields; }
        $left = array_values(array_diff($c->fields, $found));
        if ($c->kind === self::HOME && $left !== []) { $this->plan($t, $c->url, $left, (array) ($page['links'] ?? [])); }
        if ($left !== [] && $this->controls !== null && !isset($this->reveals[$t->row->id]) && is_string($page['html'] ?? null) && $page['html'] !== '') {
            $kinds = array_values(array_unique(array_map(fn(string $f): string => in_array($this->types[$f] ?? 'string', ['phone', 'email', 'url'], true) ? 'contact' : 'expand', $left)));
            if ($this->controls->has((string) $page['html'], $kinds)) {
                $this->reveals[$t->row->id] = ['url' => $c->url, 'fields' => $left, 'kinds' => $kinds, 'source' => $c->kind];
            }
        }
    }

    public function outcome(ReadTarget $t): ?array
    {
        $asked = (array) ($t->state['asked'] ?? []);
        // A column is tried once a page gave it, or once its own site was weighed and no page planned for it is left: a stop
        // between two reads (the round's read limit, the caps) leaves it for a later round, its pages read again for free.
        $planned = [];
        foreach ((array) ($t->state['plan'] ?? []) as $p) { foreach ($p['fields'] as $f) { $planned[$f] = true; } }
        // The page asked for last and never read (the round stopped before it) is still to read.
        foreach ((array) ($t->state['pending'] ?? []) as $f) { $planned[$f] = true; }
        $tried = array_values(array_filter($asked, static fn(string $f): bool => array_key_exists($f, $t->found) || ($t->step >= 2 && !isset($planned[$f]))));
        $failed = array_values(array_diff(array_unique($t->failed), $asked));
        if ($tried === [] && $failed === []) { return null; }
        $t->tried = $tried;
        return ['read' => $tried, 'failed' => $failed, 'counted' => $tried !== [], 'for' => $asked,
            'also' => isset($t->state['detail']) ? [AttemptRecord::DETAIL => $t->state['detail']] : []];
    }

    /** The row's columns still empty and open, none a page gave yet. @return list<string> */
    private function left(ReadTarget $t): array
    {
        return array_values(array_filter($t->want, fn(string $f): bool => !array_key_exists($f, $t->found) && ($this->open)($f)));
    }

    private function ask(ReadTarget $t, string $url, array $cols, string $kind): Candidate
    {
        $t->state['n']++;
        $t->state['pending'] = $cols;
        $t->state['urls'][] = $url;
        // The home page is read with its own links: they lead to the pages its columns are on.
        return new Candidate($url, $cols, $kind, true, true, $kind === self::HOME);
    }

    /**
     * The own site's pages for the columns its home page left: each column's kinds in order, the first link of each kind (a
     * page already planned for another column is shared), the columns' first pages before their second ones.
     *
     * @param list<string> $left @param list<array{0: string, 1: string}> $links
     */
    private function plan(ReadTarget $t, string $home, array $left, array $links): void
    {
        $byColumn = [];
        foreach ($left as $f) {
            $urls = [];
            foreach ($this->required[$f] ?? [] as $kind) {
                $u = $this->pages->link($kind, $links, $home, $this->phrases[$f] ?? [], [...(array) ($t->state['urls'] ?? []), ...array_column($urls, 'url')]);
                if ($u !== null) { $urls[] = ['url' => $u, 'kind' => $kind]; }
            }
            $byColumn[$f] = $urls;
        }
        $plan = [];
        for ($i = 0; $byColumn !== [] && $i < $this->maxPages; $i++) {
            foreach ($byColumn as $f => $urls) {
                if (!isset($urls[$i])) { continue; }
                $key = PageLinks::canonical($urls[$i]['url']);
                if (isset($plan[$key])) { $plan[$key]['fields'][] = $f; continue; }
                $plan[$key] = ['url' => $urls[$i]['url'], 'kind' => $urls[$i]['kind'], 'fields' => [$f]];
            }
        }
        $t->state['plan'] = array_values($plan);
    }
}
