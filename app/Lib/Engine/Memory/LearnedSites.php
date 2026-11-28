<?php

declare(strict_types=1);

namespace App\Lib\Engine\Memory;

use App\Lib\Engine\Run\RowValue;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Entity\SchemaFields;
use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Knowledge\KnowledgeScope;
use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Knowledge\ToolCatalog;

/**
 * What v1's searches learned about sites and tools for a kind of row, read from v1's own learned store (the rules store
 * and its host facts, Harvester\Knowledge: the same storage and scope, never a copy), for the deciding model's prompt and
 * the action model's priors:
 * - per host, the rows kept there (the productive sources' counts per search and the tool outcomes' hosts count the same
 *   rows two ways: the larger stands), the past searches they came from (when theirs is the count that stands: the tool
 *   outcomes count every pass of the kind by tool, never by search) and the tools that found it, what reading it cost
 *   (its fetch facts: credits over pages, every search's), the credits a kept row cost when both are known, and the
 *   search's columns the host shows only on each entry's own page (its detail-held fields, named by the search's own
 *   columns where their kind or type matches, else as learned);
 * - per search tool, its kept rows for its credits over its calls.
 * Kinds are matched as v1 matches them: a productive source's kind by RulesStore::sameKind with each kind's entity terms
 * (as RulesStore::productiveFor), a tool outcome's by the search's kind key (ToolCatalog::kindOf, as the tool policy reads
 * it). Every figure is measured: a host with no cost noted shows none, never a zero. It writes nothing: v1's pass end
 * keeps the store, v2's passes included.
 */
final class LearnedSites implements SourceMemory
{
    /** Tools that are no source of rows (the gap fill), or whose rows another source stands for (a lead's own search). */
    private const NOT_SOURCES = ['fill', 'lead_search'];

    /**
     * @param \Closure(Dataset): HostKnowledge $knowledgeOf the search's learned store and host facts (KnowledgeScope::forDataset)
     * @param ?\Closure(Dataset): ?string $kindOf the search's kind key for the tool outcomes (ToolCatalog::kindOf when null)
     */
    public function __construct(
        private readonly \Closure $knowledgeOf,
        private readonly ?\Closure $kindOf = null,
    ) {}

    /** v1's learned store of a server's storage, in its scope (hosted: the search's workspace's, with the install's fetch facts). */
    public static function inStorage(string $storageDir, ?bool $hosted = null): self
    {
        $scope = null;
        return new self(static function (Dataset $d) use ($storageDir, $hosted, &$scope): HostKnowledge {
            $scope ??= KnowledgeScope::inStorage($storageDir, $hosted);
            return $scope->forDataset($d);
        });
    }

    /**
     * The learned figures for the search's kind of row, each list cheapest credits a kept row first (unknown last).
     *
     * @return array{hosts: list<array{host: string, rows: int, searches: int, found_by: list<string>, credits: ?float, pages: ?int, per_row: ?float, detail_only: list<string>}>,
     *   tools: list<array{tool: string, label: string, rows: int, credits: float, calls: int, per_row: ?float}>}
     */
    public function figures(Dataset $d): array
    {
        $knowledge = ($this->knowledgeOf)($d);
        $rules = $knowledge->rules();
        [$productive, $tools] = $this->sections($d, $rules);
        $hosts = [];
        foreach ($productive['productive'] as $byHost) {
            foreach ((array) $byHost as $h => $searches) {
                foreach ((array) $searches as $id => $c) {
                    $hosts[(string) $h]['productive'] = ($hosts[(string) $h]['productive'] ?? 0) + (int) ($c['rows'] ?? 0);
                    $hosts[(string) $h]['searches'][(string) $id] = true;
                }
            }
        }
        $toolRows = [];
        foreach ($tools as $tool => $byKind) {
            $c = (array) reset($byKind);
            foreach ((array) ($c['hosts'] ?? []) as $h => $hc) {
                $hosts[(string) $h]['tools'] = ($hosts[(string) $h]['tools'] ?? 0) + (int) ($hc['kept'] ?? 0);
                $hosts[(string) $h]['by'][$tool] = (int) ($c['pages'] ?? 0) > 0;
            }
            $label = self::label($tool);
            $calls = (int) ($c['calls'] ?? 0);
            if ($label === null || $calls <= 0) { continue; }
            $kept = (int) ($c['kept'] ?? 0);
            $credits = (float) ($c['credits'] ?? 0);
            $toolRows[] = ['tool' => $tool, 'label' => $label, 'rows' => $kept, 'credits' => $credits, 'calls' => $calls, 'per_row' => $kept > 0 ? $credits / $kept : null];
        }
        $facts = $knowledge->all();
        $out = [];
        foreach ($hosts as $h => $x) {
            $f = (array) ($facts[$h] ?? []);
            $pages = isset($f['pages']) ? (int) $f['pages'] : null;
            $by = (array) ($x['by'] ?? []);
            // A search's own result host (its rows are its results, no page of it was read): the tool's figures stand for it.
            if (($pages ?? 0) === 0 && $by !== [] && !in_array(true, $by, true)) { continue; }
            $rows = max((int) ($x['productive'] ?? 0), (int) ($x['tools'] ?? 0));
            if ($rows <= 0) { continue; }
            $credits = isset($f['credits']) && ($pages ?? 0) > 0 ? (float) $f['credits'] : null;
            $found = array_values(array_filter(array_map(static fn(string $t): ?string => self::label($t), array_keys(array_filter($by)))));
            // The searches its rows were noted in, when theirs is the count shown (the tool outcomes count every pass by tool, not by search).
            $searches = (int) ($x['productive'] ?? 0) >= (int) ($x['tools'] ?? 0) ? count((array) ($x['searches'] ?? [])) : 0;
            $out[] = ['host' => $h, 'rows' => $rows, 'searches' => $searches, 'found_by' => array_values(array_unique($found)),
                'credits' => $credits, 'pages' => $credits !== null ? $pages : null, 'per_row' => $credits !== null ? $credits / $rows : null,
                'detail_only' => self::detailOnly($knowledge->detailKeys($h), $d->schema)];
        }
        return ['hosts' => self::cheapestFirst($out), 'tools' => self::cheapestFirst($toolRows)];
    }

    public function lines(Dataset $d, int $max = 12): array
    {
        $fig = $this->figures($d);
        $lines = [];
        foreach ($fig['hosts'] as $h) {
            $from = ($h['searches'] > 0 ? ' in ' . self::count($h['searches'], 'search', 'searches') : '')
                . ($h['found_by'] !== [] ? ($h['searches'] > 0 ? ',' : '') . ' found by ' . implode(', ', $h['found_by']) : '');
            $cost = $h['credits'] !== null
                ? sprintf('; %d credits over %s read there, %s credits a kept row', (int) round($h['credits']), self::count((int) $h['pages'], 'page', 'pages'),
                    self::num((float) $h['per_row']))
                : '';
            $detail = $h['detail_only'] !== [] ? '; ' . implode(', ', $h['detail_only']) . " only on each entry's own page there" : '';
            $lines[] = [$h['per_row'], sprintf("%s's pages (measured on earlier searches): %s%s%s%s", $h['host'], self::count($h['rows'], 'kept row', 'kept rows'),
                $from, $cost, $detail)];
        }
        foreach ($fig['tools'] as $t) {
            $lines[] = [$t['per_row'], sprintf('%s (measured on earlier searches): %s for %d credits over %s%s', $t['label'], self::count($t['rows'], 'kept row', 'kept rows'),
                (int) round($t['credits']), self::count($t['calls'], 'call', 'calls'), $t['per_row'] !== null ? ', ' . self::num($t['per_row']) . ' credits a kept row' : '')];
        }
        usort($lines, static fn(array $a, array $b): int => [$a[0] === null, $a[0] ?? 0.0] <=> [$b[0] === null, $b[0] ?? 0.0]);
        return array_slice(array_column($lines, 1), 0, max(0, $max));
    }

    /**
     * A prior for each learned host's pages: its kept rows for the credits read there, each row at the default fill (no
     * row's columns were measured), worth prior.learned_weight of a memory figure's evidence.
     */
    public function familyPriors(Dataset $d): array
    {
        $weight = (float) Thresholds::get('prior.learned_weight');
        $out = [];
        foreach ($this->figures($d)['hosts'] as $h) {
            if ($h['credits'] === null || $h['credits'] <= 0.0) { continue; }
            $out['page:' . $h['host']] = ['rows' => (float) $h['rows'], 'cost' => $h['credits'], 'value' => RowValue::unread((float) $h['rows']), 'weight' => $weight];
        }
        return $out;
    }

    /** Nothing: v1's pass end keeps the learned store, a v2 pass's included. */
    public function record(Dataset $d, array $trace): void {}

    /**
     * What a replay needs to read the learned store as this pass read it: the store's place under the storage and the parts
     * it reads (the productive sources of the matching kinds with their entity terms, the tool outcomes of the search's
     * kind); the host facts are the recording's own. Null: nothing learned for the kind.
     *
     * @return ?array{file: string, productive: array<string, mixed>, productive_terms: array<string, mixed>, tools: array<string, mixed>}
     */
    public function snapshot(Dataset $d): ?array
    {
        $rules = ($this->knowledgeOf)($d)->rules();
        [$productive, $tools] = $this->sections($d, $rules);
        $file = (string) $rules->file();
        $dir = rtrim((string) $rules->storageDir(), '/');
        if (($productive['productive'] === [] && $tools === []) || $file === '' || $dir === '' || !str_starts_with($file, $dir . '/')) { return null; }
        return ['file' => substr($file, strlen($dir) + 1)] + $productive + ['tools' => $tools];
    }

    /** A snapshot written back into the rules store under $storageDir (a replay's storage). @param array<string, mixed> $snapshot */
    public static function restore(string $storageDir, array $snapshot): void
    {
        $rel = (string) ($snapshot['file'] ?? '');
        if (str_contains($rel, '..') || !str_starts_with($rel, 'knowledge/') || !str_ends_with($rel, '/rules.json')) { return; }
        (new RulesStore(rtrim($storageDir, '/') . '/' . $rel))->transform(static function (array $all) use ($snapshot): array {
            foreach (['productive', 'productive_terms'] as $part) {
                foreach ((array) ($snapshot[$part] ?? []) as $kind => $v) { $all[$part][(string) $kind] = $v; }
            }
            foreach ((array) ($snapshot['tools'] ?? []) as $tool => $byKind) {
                foreach ((array) $byKind as $kind => $c) { $all['tools'][(string) $tool][(string) $kind] = $c; }
            }
            return $all;
        });
    }

    /**
     * The parts of the store for the search's kind of row: the productive sources of every kind that is its kind (with the
     * kinds' entity terms), and each tool's outcome for its kind key.
     *
     * @return array{0: array{productive: array<string, mixed>, productive_terms: array<string, mixed>}, 1: array<string, array<string, array<string, mixed>>>}
     */
    private function sections(Dataset $d, RulesStore $rules): array
    {
        $raw = $rules->raw();
        $entity = trim((string) (is_string($d->sources['entity_type'] ?? null) ? $d->sources['entity_type'] : ''));
        $terms = array_values(array_map('strval', array_filter((array) ($d->sources['entity_terms'] ?? []), 'is_string')));
        $productive = ['productive' => [], 'productive_terms' => []];
        if ($entity !== '') {
            foreach ((array) ($raw['productive'] ?? []) as $kind => $byHost) {
                $kindTerms = array_map('strval', (array) ($raw['productive_terms'][$kind] ?? []));
                if (!is_array($byHost) || !RulesStore::sameKind((string) $kind, $entity, $kindTerms, $terms)) { continue; }
                $productive['productive'][(string) $kind] = $byHost;
                if ($kindTerms !== []) { $productive['productive_terms'][(string) $kind] = $kindTerms; }
            }
        }
        $tools = [];
        $key = $this->kindKey($d);
        if ($key !== null) {
            foreach ((array) ($raw['tools'] ?? []) as $tool => $byKind) {
                if (is_array($byKind[$key] ?? null)) { $tools[(string) $tool] = [$key => $byKind[$key]]; }
            }
        }
        return [$productive, $tools];
    }

    private function kindKey(Dataset $d): ?string
    {
        if ($this->kindOf !== null) { return ($this->kindOf)($d); }
        return ToolCatalog::installed()->kindOf($d->sources, $d->schema);
    }

    /**
     * The search's columns a host shows only on each entry's own page: each learned field kind named by the search's column
     * of that kind (SchemaFields::kind), else by its one column of that type, else as learned (its name without the kind).
     *
     * @param list<string> $keys the host's detail-held field kinds (HostKnowledge::detailKeys)
     * @param array<int, mixed> $schema
     * @return list<string>
     */
    private static function detailOnly(array $keys, array $schema): array
    {
        $byKind = [];
        $byType = [];
        foreach ($schema as $f) {
            [$name, $type] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            if ($name === '') { continue; }
            $byKind[SchemaFields::kind($f, $schema)] = $name;
            $byType[$type][] = $name;
        }
        $out = [];
        foreach ($keys as $k) {
            [$type, $name] = array_pad(explode(':', $k, 2), 2, null);
            $one = $type !== 'text' && count($byType[$type] ?? []) === 1 ? $byType[$type][0] : null;
            $out[] = $byKind[$k] ?? $one ?? ($name ?? $k);
        }
        return array_values(array_unique($out));
    }

    /** What the deciding model is told a tool is: by the arsenal's names of its tools (null: no source of rows). */
    private static function label(string $tool): ?string
    {
        if (in_array($tool, self::NOT_SOURCES, true)) { return null; }
        return match (true) {
            $tool === 'serp:search' => 'web_search',
            str_starts_with($tool, 'serp:') => substr($tool, 5) . '_search',
            str_starts_with($tool, 'site_search:') => 'site_search on ' . substr($tool, 12),
            $tool === 'seed_url' => 'read_listing',
            default => $tool,
        };
    }

    /**
     * @template T of array{per_row: ?float, rows: int}
     * @param list<T> $items
     * @return list<T> the cheapest credits a kept row first, then those with no cost known by their kept rows
     */
    private static function cheapestFirst(array $items): array
    {
        usort($items, static fn(array $a, array $b): int => [$a['per_row'] === null, $a['per_row'] ?? 0.0, -$a['rows']] <=> [$b['per_row'] === null, $b['per_row'] ?? 0.0, -$b['rows']]);
        return $items;
    }

    private static function count(int $n, string $one, string $many): string
    {
        return $n . ' ' . ($n === 1 ? $one : $many);
    }

    private static function num(float $v): string
    {
        return $v >= 10 ? (string) (int) round($v) : number_format($v, 1, '.', '');
    }
}
