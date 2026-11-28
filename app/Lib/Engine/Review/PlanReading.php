<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

use App\Lib\Engine\Plan\SourcePlan;

/**
 * A saved review plan read into what the reviewer judges: the setup's take (what one row is and its criteria, the columns,
 * the place and languages) and the plan (its ranked actions, the tools, the sites with their tool, the search terms, the
 * notes, and the message when v1's planner drafted it instead). A plan v1 drafted has no ranked actions: its searches, site
 * inputs and listing pages are read as actions in their order, so every part still shows.
 */
final class PlanReading
{
    /** How long one part's line may be in the planner's examples. */
    private const PROPOSED_MAX = 400;

    /** @param array<string, mixed> $record a PlanStore record */
    public function __construct(private readonly array $record) {}

    public function planned(): bool { return PlanStore::planned($this->record); }
    public function version(): int { return PlanStore::version($this->record); }
    public function error(): string { return (string) ($this->record['error'] ?? ''); }
    public function model(): string { return (string) ($this->record['model'] ?? ''); }
    public function usd(): float { return (float) ($this->record['usd'] ?? 0); }
    public function seconds(): float { return (float) ($this->record['seconds'] ?? 0); }
    public function at(): string { return (string) ($this->record['at'] ?? ''); }

    /** The request as the setup restated it. */
    public function objective(): string
    {
        return trim((string) ($this->structure()['objective'] ?? ''));
    }

    /** What one row is: the planner's words, else the setup's entity type. */
    public function oneRow(): string
    {
        $v2 = trim((string) ($this->plan()['v2']['one_row'] ?? ''));
        return $v2 !== '' ? $v2 : $this->entityType();
    }

    public function entityType(): string
    {
        $t = $this->sources()['entity_type'] ?? $this->plan()['entity_type'] ?? '';
        return is_string($t) ? trim($t) : '';
    }

    /** What makes a row in scope, as the setup read it: its reading's criteria, the relation, the item, the conditions. @return list<string> */
    public function criteria(): array
    {
        $s = $this->sources();
        $out = [];
        $u = $s['understanding']['criteria'] ?? null;
        if (is_string($u) && trim($u) !== '') { $out[] = trim($u); }
        $rel = is_array($s['relation'] ?? null) ? $s['relation'] : [];
        if (trim((string) ($rel['word'] ?? '')) !== '') {
            $out[] = trim($rel['word'] . ' ' . ($rel['subject'] ?? '')) . (($rel['direction'] ?? '') !== '' ? ' (' . str_replace('_', ' ', (string) $rel['direction']) . ')' : '');
        }
        $item = is_array($s['item'] ?? null) ? $s['item'] : [];
        if (trim((string) ($item['name'] ?? '')) !== '') {
            // Qualifiers as "name: value" (a map or a list of pairs); none said, no brackets.
            $q = [];
            foreach ((array) ($item['qualifiers'] ?? []) as $k => $x) {
                $text = is_array($x) ? trim(($x['name'] ?? '') . ': ' . ($x['value'] ?? ''), ': ') : (is_scalar($x) ? trim((is_string($k) ? $k . ': ' : '') . $x, ': ') : '');
                if ($text !== '') { $q[] = $text; }
            }
            $out[] = trim((string) $item['name']) . ($q !== [] ? ' (' . implode(', ', $q) . ')' : '');
        }
        foreach ((array) ($s['constraints'] ?? []) as $c) {
            if (!is_array($c) || !isset($c['column'], $c['comparison'], $c['bound'])) { continue; }
            $out[] = $c['column'] . ' ' . str_replace('_', ' ', (string) $c['comparison']) . ' ' . $c['bound'];
        }
        foreach ((array) ($this->structure()['schema'] ?? []) as $f) {
            if (is_array($f) && is_string($f['condition'] ?? null) && trim($f['condition']) !== '') {
                $out[] = trim($f['condition']) . (($f['expected'] ?? 'yes') === 'no' ? ' (not)' : '');
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<array{name: string, type: string, required: bool}> */
    public function columns(): array
    {
        $out = [];
        foreach ((array) ($this->structure()['schema'] ?? []) as $f) {
            if (!is_array($f) || trim((string) ($f['name'] ?? '')) === '') { continue; }
            $out[] = ['name' => trim((string) $f['name']), 'type' => (string) ($f['type'] ?? 'string'), 'required' => !empty($f['required'])];
        }
        return $out;
    }

    public function place(): string
    {
        $s = $this->sources();
        $p = $s['serp_location'] ?? $s['location'] ?? '';
        $parts = array_filter(array_map(static fn($v): string => is_scalar($v) ? trim((string) $v) : '', is_array($p) ? $p : [$p]), 'strlen');
        return implode(', ', array_unique($parts));
    }

    /** @return list<string> the sources' languages, the request's first */
    public function languages(): array
    {
        $s = $this->sources();
        $l = (array) ($s['languages'] ?? []);
        if ($l === []) { $l = (array) ($s['serp_lang'] ?? []); }
        return array_values(array_unique(array_filter(array_map(static fn($v): string => is_scalar($v) ? strtolower(trim((string) $v)) : '', $l), 'strlen')));
    }

    /**
     * The plan's actions in rank order: each tool on its target (search words, a site, a page), with its language, place,
     * role, why, and whether the person's own words named it.
     *
     * @return list<array{tool: string, query: string, site: string, url: string, language: string, place: string, role: string, why: string, pinned: bool}>
     */
    public function actions(): array
    {
        $ranked = (array) ($this->plan()['v2']['actions'] ?? []);
        return $ranked !== [] ? array_values(array_filter(array_map([self::class, 'action'], $ranked))) : $this->v1Actions();
    }

    /** @return list<array{tool: string, count: int}> each tool the plan uses, in the order it first ranks it */
    public function tools(): array
    {
        $out = [];
        foreach ($this->actions() as $a) { $out[$a['tool']] = ($out[$a['tool']] ?? 0) + 1; }
        return array_map(static fn(string $t, int $n): array => ['tool' => $t, 'count' => $n], array_keys($out), array_values($out));
    }

    /** @return list<array{host: string, tool: string, role: string}> each site the plan reads, with the tool it reads it by */
    public function sites(): array
    {
        $out = [];
        foreach ($this->actions() as $a) {
            $host = $a['site'] !== '' ? $a['site'] : SourcePlan::host($a['url']);
            if ($host === '') { continue; }
            $out[$host . '|' . $a['tool']] ??= ['host' => $host, 'tool' => $a['tool'], 'role' => $a['role']];
        }
        return array_values($out);
    }

    /** @return list<array{query: string, tool: string, language: string, site: string}> the words each search types */
    public function terms(): array
    {
        $out = [];
        foreach ($this->actions() as $a) {
            if ($a['query'] === '') { continue; }
            $out[] = ['query' => $a['query'], 'tool' => $a['tool'], 'language' => $a['language'], 'site' => $a['site']];
        }
        return $out;
    }

    /** @return list<string> */
    public function notes(): array
    {
        return array_values(array_filter(array_map(static fn($n): string => is_scalar($n) ? trim((string) $n) : '', (array) ($this->plan()['v2']['notes'] ?? [])), 'strlen'));
    }

    /** Why v1's planner drafted the plan instead, '' when v2's did. */
    public function fallback(): string
    {
        return trim((string) ($this->plan()['v2']['fallback'] ?? ''));
    }

    /** @return list<array<string, mixed>> the earlier reviewed plans, oldest first, each {plan, review, score} */
    public function history(): array
    {
        return array_values(array_filter((array) ($this->record['history'] ?? []), 'is_array'));
    }

    /** The score of the plan this one replaced, null when it replaced none. */
    public function before(): ?int
    {
        $h = $this->history();
        $last = $h === [] ? null : $h[count($h) - 1]['score'] ?? null;
        return is_numeric($last) ? (int) $last : null;
    }

    /** What the plan proposed for $part (ReviewParts), in one short line. */
    public function proposed(string $part): string
    {
        $line = match ($part) {
            ReviewParts::ONE_ROW => $this->oneRow() . (($c = $this->criteria()) !== [] ? ' (' . implode('; ', $c) . ')' : ''),
            ReviewParts::COLUMNS => implode(', ', array_column($this->columns(), 'name')),
            ReviewParts::PLACE => ($this->place() !== '' ? $this->place() : 'no place') . '; languages: ' . (implode(', ', $this->languages()) ?: 'none'),
            ReviewParts::TOOLS => implode(', ', array_map(static fn(array $t): string => self::toolName($t['tool']) . ' (' . $t['count'] . ')', $this->tools())),
            ReviewParts::SITES => implode(', ', array_map(static fn(array $s): string => $s['host'] . ' (' . self::toolName($s['tool']) . ')', $this->sites())),
            ReviewParts::TERMS => implode('; ', array_map(static fn(array $t): string => '"' . $t['query'] . '"' . ($t['language'] !== '' ? ' [' . $t['language'] . ']' : ''), $this->terms())),
            default => '',
        };
        $line = trim($line);
        if ($line === '') { return 'none'; }
        return mb_strlen($line) > self::PROPOSED_MAX ? rtrim(mb_substr($line, 0, self::PROPOSED_MAX - 1)) . '…' : $line;
    }

    /** A tool's name in words: "site_search" reads "site search". */
    public static function toolName(string $tool): string
    {
        return str_replace('_', ' ', $tool);
    }

    /** @return array<string, mixed> */
    private function structure(): array
    {
        return is_array($this->record['structure'] ?? null) ? $this->record['structure'] : [];
    }

    /** @return array<string, mixed> */
    private function sources(): array
    {
        return is_array($this->structure()['sources'] ?? null) ? $this->structure()['sources'] : [];
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return is_array($this->record['plan'] ?? null) ? $this->record['plan'] : [];
    }

    /** One ranked action of the v2 block, normalised (a site's own search names its host in the tool). @return ?array<string, mixed> */
    private static function action(mixed $a): ?array
    {
        if (!is_array($a) || !is_string($a['tool'] ?? null) || $a['tool'] === '') { return null; }
        $tool = $a['tool'];
        $site = SourcePlan::host((string) ($a['site'] ?? ''));
        if (str_starts_with($tool, SourcePlan::SITE_SEARCH . ':')) {
            $site = $site !== '' ? $site : SourcePlan::host(substr($tool, strlen(SourcePlan::SITE_SEARCH) + 1));
            $tool = SourcePlan::SITE_SEARCH;
        }
        $query = trim((string) ($a['query'] ?? ''));
        if ($tool === SourcePlan::SITE_WEB_SEARCH && $site !== '') {
            $query = trim((string) preg_replace('/^site:' . preg_quote($site, '/') . '\s*/i', '', $query));
        }
        return ['tool' => $tool, 'query' => $query, 'site' => $site, 'url' => trim((string) ($a['url'] ?? '')),
            'language' => (string) ($a['language'] ?? ''), 'place' => (string) ($a['place'] ?? ''), 'role' => (string) ($a['role'] ?? ''),
            'why' => (string) ($a['why'] ?? ''), 'pinned' => !empty($a['pinned'])];
    }

    /** v1's plan read as actions: its searches, its sites' own searches, its listing pages. @return list<array<string, mixed>> */
    private function v1Actions(): array
    {
        $p = $this->plan();
        $out = [];
        $search = static fn(string $type): string => ($type === '' || $type === 'search' ? 'web' : $type) . '_search';
        foreach ((array) ($p['queries'] ?? []) as $q) {
            if (!is_string($q) || trim($q) === '') { continue; }
            $out[] = preg_match('/^site:(\S+)\s*(.*)$/i', trim($q), $m) === 1
                ? self::action(['tool' => SourcePlan::SITE_WEB_SEARCH, 'site' => $m[1], 'query' => trim($q)])
                : self::action(['tool' => $search(''), 'query' => $q]);
        }
        foreach ((array) ($p['inputs'] ?? []) as $in) {
            if (!is_array($in)) { continue; }
            if (is_string($in['site'] ?? null)) {
                $words = array_values(array_filter((array) ($in['search'] ?? []), 'is_scalar'));
                $out[] = self::action(['tool' => SourcePlan::SITE_SEARCH, 'site' => $in['site'], 'query' => (string) ($words[0] ?? '')]);
            } elseif (is_string($in['query'] ?? null)) {
                $params = (array) ($in['params'] ?? []);
                $out[] = self::action(['tool' => $search((string) ($params['search_type'] ?? '')), 'query' => $in['query'],
                    'language' => (string) ($params['lang'] ?? ''), 'place' => (string) ($params['location'] ?? '')]);
            }
        }
        foreach ((array) ($p['seeds'] ?? []) as $url) {
            if (is_string($url) && $url !== '') { $out[] = self::action(['tool' => SourcePlan::READ_LISTING, 'url' => $url]); }
        }
        return array_values(array_filter($out));
    }
}
