<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan\Playbook;

/**
 * The playbook (the planner's phase 1, step 4; the parked playbook_parts): composable parts for common kinds of request, as
 * data in app/Config/engine/playbooks (parts.json, patterns.json), never in code or in a prompt's own text. A part is one
 * concern: what one row is and what identifies it (entity), what qualifies a row (qualification), how rows are found
 * (discovery: with its preference per search tool, a role and a prior factor), read in detail (detail) and checked
 * (verification), the place, language and period (locale), how sources are reached (access). A pattern composes parts for
 * a kind of request; a request may combine patterns, and one that fits none takes the generic one.
 *
 * Every part and pattern carries an owner, a version, a status, the cases that support it and what should trigger its
 * review. Parts give defaults and preferences; a prohibition (`prohibit`) must state its justification and evidence or the
 * playbook does not load. How it is used: the source plan's prompt carries the playbook's text and its model names the
 * patterns the request combines (SourcePlanPrompt); the plan check moves a tool a chosen part gives the verification role
 * after the discovery sources, never dropping it (PlanCheck); the action model weighs each family by the chosen parts' prior
 * factor for its tool and gives a verification family no cold-start turn (PlanPriors, ActionModel).
 */
final class Playbooks
{
    public const SWITCH = 'playbook_parts';
    public const DIR = 'engine/playbooks';
    public const TYPES = ['entity', 'qualification', 'discovery', 'detail', 'verification', 'locale', 'access'];
    public const ROLES = ['discovery', 'verification'];
    public const STATUSES = ['draft', 'reviewed', 'retired'];
    /** The plan's tools a part may weigh (SourcePlan's). */
    public const TOOLS = ['web_search', 'maps_search', 'jobs_search', 'news_search', 'videos_search', 'site_search', 'site_web_search', 'read_listing'];
    /** The most patterns a plan may combine. */
    public const MAX_PATTERNS = 3;

    /** @var ?self the installed playbook, read once */
    private static ?self $installed = null;

    /**
     * @param array<string, array<string, mixed>> $parts by id
     * @param array<string, array<string, mixed>> $patterns by id
     */
    private function __construct(private readonly array $parts, private readonly array $patterns, private readonly string $generic) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** The installed playbook (app/Config/engine/playbooks). @throws \InvalidArgumentException when its data is not valid */
    public static function installed(): self
    {
        if (self::$installed === null) {
            $dir = dirname(__DIR__, 4) . '/Config/' . self::DIR;
            $parts = json_decode((string) @file_get_contents("$dir/parts.json"), true);
            $patterns = json_decode((string) @file_get_contents("$dir/patterns.json"), true);
            self::$installed = self::fromArrays((array) ($parts['parts'] ?? []), (array) ($patterns['patterns'] ?? []), (string) ($patterns['generic'] ?? 'generic'));
        }
        return self::$installed;
    }

    /**
     * A playbook from its data, checked: every problem named.
     *
     * @param array<string, mixed> $parts
     * @param array<string, mixed> $patterns
     * @throws \InvalidArgumentException
     */
    public static function fromArrays(array $parts, array $patterns, string $generic = 'generic'): self
    {
        $problems = [];
        foreach ($parts as $id => $p) {
            $id = (string) $id;
            if (!is_array($p)) { $problems[] = "part $id is not an object"; continue; }
            $problems = [...$problems, ...self::common("part $id", $p)];
            if (!in_array($p['type'] ?? null, self::TYPES, true)) { $problems[] = "part $id: type is one of " . implode(', ', self::TYPES); }
            if (!is_string($p['guidance'] ?? null) || trim($p['guidance']) === '') { $problems[] = "part $id: guidance is required"; }
            foreach ((array) ($p['families'] ?? []) as $tool => $f) {
                if (!in_array($tool, self::TOOLS, true)) { $problems[] = "part $id: no tool $tool"; continue; }
                if (!in_array($f['role'] ?? null, self::ROLES, true)) { $problems[] = "part $id: $tool's role is one of " . implode(', ', self::ROLES); }
                $factor = $f['prior_factor'] ?? null;
                if (!is_int($factor) && !is_float($factor) || $factor <= 0 || $factor > 4) { $problems[] = "part $id: $tool's prior_factor is above 0 and at most 4"; }
            }
            foreach ((array) ($p['prohibit'] ?? []) as $i => $x) {
                // A hard rule is kept only with its reason and what showed it: the playbook prefers, it seldom forbids.
                if (!is_array($x) || !is_string($x['justification'] ?? null) || trim($x['justification']) === '' || !is_array($x['evidence'] ?? null) || $x['evidence'] === []) {
                    $problems[] = "part $id: prohibition $i needs a justification and its evidence";
                }
            }
        }
        foreach ($patterns as $id => $p) {
            $id = (string) $id;
            if (!is_array($p)) { $problems[] = "pattern $id is not an object"; continue; }
            $problems = [...$problems, ...self::common("pattern $id", $p)];
            if (!is_string($p['when'] ?? null) || trim($p['when']) === '') { $problems[] = "pattern $id: when is required"; }
            $list = array_values(array_map('strval', (array) ($p['parts'] ?? [])));
            if ($list === []) { $problems[] = "pattern $id has no part"; }
            foreach ($list as $part) {
                if (!isset($parts[$part])) { $problems[] = "pattern $id: no part $part"; }
            }
            $entities = array_filter($list, static fn(string $part): bool => ($parts[$part]['type'] ?? '') === 'entity');
            if (count($entities) > 1) { $problems[] = "pattern $id: at most one entity part"; }
        }
        if (!isset($patterns[$generic])) { $problems[] = "no generic pattern $generic"; }
        if ($problems !== []) { throw new \InvalidArgumentException('the playbook is not valid: ' . implode('; ', $problems)); }
        return new self(array_map(static fn(array $p): array => $p, $parts), array_map(static fn(array $p): array => $p, $patterns), $generic);
    }

    /** @return list<string> what an owner, a version and a status need */
    private static function common(string $what, array $p): array
    {
        $out = [];
        if (!is_int($p['version'] ?? null) || $p['version'] < 1) { $out[] = "$what: version is a whole number from 1"; }
        if (!is_string($p['owner'] ?? null) || trim($p['owner']) === '') { $out[] = "$what: owner is required"; }
        if (!in_array($p['status'] ?? null, self::STATUSES, true)) { $out[] = "$what: status is one of " . implode(', ', self::STATUSES); }
        return $out;
    }

    /** @return list<string> the patterns a plan may name (retired ones aside), the generic one last */
    public function patternIds(): array
    {
        $ids = array_keys(array_filter($this->patterns, static fn(array $p): bool => ($p['status'] ?? '') !== 'retired'));
        $ids = array_values(array_diff($ids, [$this->generic]));
        $ids[] = $this->generic;
        return $ids;
    }

    /**
     * The parts of the patterns a request combines, composed (each part once, in the patterns' order); unknown and
     * retired names left out, at most MAX_PATTERNS; none left: the generic pattern.
     *
     * @param list<string> $ids
     */
    public function compose(array $ids): Playbook
    {
        $chosen = [];
        foreach ($ids as $id) {
            $id = strtolower(trim((string) $id));
            if (isset($this->patterns[$id]) && ($this->patterns[$id]['status'] ?? '') !== 'retired' && !in_array($id, $chosen, true)) { $chosen[] = $id; }
            if (count($chosen) >= self::MAX_PATTERNS) { break; }
        }
        if ($chosen === []) { $chosen = [$this->generic]; }
        $parts = [];
        foreach ($chosen as $id) {
            foreach ((array) $this->patterns[$id]['parts'] as $part) {
                if (!isset($parts[$part]) && ($this->parts[$part]['status'] ?? '') !== 'retired') { $parts[$part] = $this->parts[$part]; }
            }
        }
        return new Playbook($chosen, $parts, $chosen === [$this->generic]);
    }

    /** The playbook as the source plan's model reads it: the patterns to name, then every part's guidance. */
    public function promptText(): string
    {
        $lines = ['PLAYBOOK (curated defaults for kinds of request; follow them unless the request says otherwise):',
            'Patterns: name in `patterns` the ones this request combines, at most ' . self::MAX_PATTERNS . '; leave it empty when none fits.'];
        foreach ($this->patternIds() as $id) {
            if ($id === $this->generic) { continue; }
            $p = $this->patterns[$id];
            $lines[] = '- ' . $id . ': when ' . trim((string) $p['when']) . '. Parts: ' . implode(', ', (array) $p['parts']);
        }
        $lines[] = '- none fits: ' . implode(', ', (array) $this->patterns[$this->generic]['parts']);
        $lines[] = 'Parts:';
        foreach ($this->parts as $id => $p) {
            if (($p['status'] ?? '') === 'retired') { continue; }
            $lines[] = '- ' . $id . ': ' . trim((string) $p['guidance']);
        }
        return implode("\n", $lines);
    }
}
