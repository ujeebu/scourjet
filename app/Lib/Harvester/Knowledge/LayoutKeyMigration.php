<?php
namespace App\Lib\Harvester\Knowledge;

use App\Lib\Harvester\Reveal\PageLayout;

/**
 * Moves the layout keys a storage keeps from the earlier scheme (every id or slug segment `*`) to
 * the current one (Reveal\PageLayout::of: `{id}`, `{slug}`, sub-page names kept), recomputed from
 * the pages each entry was kept for:
 * - the rules store (knowledge/rules.json): a layout's recipes and facts go to the keys of the
 *   pages that confirmed them or that a recipe read (`confirmed_on`, `unchecked`); pages of two
 *   new keys (two templates under one old key) give each a copy; the host's recipe reads
 *   (`recipe_reads`) take their own page's key;
 * - the label store (labels/*.jsonl): each label with a url takes that url's key, the old one kept
 *   beside it (`layout_v1`). This is the one rewrite of the append-only files, under their lock.
 * An entry with no page to recompute from (a reveal in the host facts, a rule never confirmed on
 * a page) stays under its old key: RulesStore and HostKnowledge read it for every new key that
 * generalises to it (PageLayout::legacy).
 *
 * Idempotent: markers (`layout_keys` in rules.json, `labels/.layout-keys`) say it ran; a run with
 * them finds nothing to do. A dry run (write false) lists what would change and writes nothing.
 */
final class LayoutKeyMigration
{
    public const VERSION = 2;

    public function __construct(private readonly string $storage) {}

    /**
     * @return array{written: bool, done_before: bool, changes: list<string>, kept: list<string>}
     */
    public function run(bool $write): array
    {
        $changes = [];
        $kept = [];
        $doneBefore = true;

        $rulesFile = $this->storage . '/knowledge/rules.json';
        $legacy = $this->storage . '/knowledge/hosts.json';
        // Read without importing anything (a dry run writes nothing): the store as it is, or the
        // earlier host knowledge file's facts when there is no store yet.
        $raw = is_file($rulesFile) ? (new RulesStore($rulesFile))->raw() : ['hosts' => array_map(
            static fn($facts): array => ['facts' => (array) $facts], (array) json_decode((string) @file_get_contents($legacy), true))];
        if ((int) ($raw['layout_keys'] ?? 0) < self::VERSION) {
            $doneBefore = false;
            [, $c, $k] = self::rules($raw);
            array_push($changes, ...$c);
            array_push($kept, ...$k);
            if ($write) {
                // Through the store, under its lock (the earlier host knowledge file imported first, as the app would).
                (new RulesStore($rulesFile, $legacy))->transform(static fn(array $all): array => self::rules($all)[0]);
            }
        }

        $marker = $this->storage . '/labels/.layout-keys';
        if ((int) @file_get_contents($marker) < self::VERSION) {
            $doneBefore = false;
            foreach (glob($this->storage . '/labels/*.jsonl') ?: [] as $file) {
                array_push($changes, ...$this->labels($file, $write));
            }
            if ($write && is_dir($this->storage . '/labels')) {
                file_put_contents($marker, (string) self::VERSION);
            }
        }
        return ['written' => $write && !$doneBefore, 'done_before' => $doneBefore, 'changes' => $changes, 'kept' => $kept];
    }

    /**
     * The rules store with its layout keys recomputed, what changed and what was kept.
     *
     * @return array{0: array<string,mixed>, 1: list<string>, 2: list<string>}
     */
    public static function rules(array $all): array
    {
        $changes = [];
        $kept = [];
        foreach ((array) ($all['hosts'] ?? []) as $host => $h) {
            $layouts = [];
            foreach ((array) ($h['layouts'] ?? []) as $old => $l) {
                foreach (['recipes', 'facts'] as $section) {
                    foreach ((array) ($l[$section] ?? []) as $key => $rule) {
                        $pages = array_merge((array) ($rule['meta']['confirmed_on'] ?? []), (array) ($rule['meta']['unchecked'] ?? []));
                        $new = array_values(array_unique(array_map(static fn($u): string => PageLayout::of((string) $u),
                            array_filter($pages, static fn($u): bool => is_string($u) && str_contains($u, '://')))));
                        sort($new);
                        if ($new === []) {
                            $layouts[$old][$section][$key] = $rule;
                            if (str_contains((string) $old, '*')) {
                                $kept[] = "kept (no page to recompute from): rules {$host} {$old} {$section}.{$key}";
                            }
                            continue;
                        }
                        foreach ($new as $n) {
                            $cur = $layouts[$n][$section][$key] ?? null;
                            if ($cur === null || (int) ($cur['meta']['last_verified'] ?? 0) < (int) ($rule['meta']['last_verified'] ?? 0)) {
                                $layouts[$n][$section][$key] = $rule;
                            }
                        }
                        if ($new !== [(string) $old]) {
                            $changes[] = "rules {$host} {$old} {$section}.{$key} -> " . implode(', ', $new);
                        }
                    }
                }
            }
            if (isset($h['layouts'])) {
                $all['hosts'][$host]['layouts'] = $layouts;
            }
            foreach ((array) ($h['recipe_reads'] ?? []) as $url => $read) {
                $n = PageLayout::of((string) $url);
                if (($read['layout'] ?? '') !== $n) {
                    $changes[] = "rules {$host} recipe_reads {$url}: " . ($read['layout'] ?? '') . " -> {$n}";
                    $all['hosts'][$host]['recipe_reads'][$url]['layout'] = $n;
                }
            }
            foreach (array_keys((array) ($h['facts']['reveal'] ?? [])) as $old) {
                if (str_contains((string) $old, '*')) {
                    $kept[] = "kept (no page to recompute from): reveal {$host} {$old}";
                }
            }
        }
        $all['layout_keys'] = self::VERSION;
        return [$all, $changes, $kept];
    }

    /** One workspace's labels with their layout recomputed from their url. @return list<string> what changed */
    private function labels(string $file, bool $write): array
    {
        $workspace = basename($file, '.jsonl');
        $h = @fopen($file, 'c+b');
        if ($h === false || !flock($h, $write ? LOCK_EX : LOCK_SH)) {
            return [];
        }
        $changes = [];
        try {
            $out = '';
            while (($line = fgets($h)) !== false) {
                $l = json_decode($line, true);
                $url = is_array($l) ? (string) ($l['url'] ?? '') : '';
                if ($url !== '' && str_contains($url, '://') && ($l['layout'] ?? '') !== PageLayout::of($url)) {
                    $new = PageLayout::of($url);
                    $changes[] = "labels {$workspace} " . ($l['row'] ?? '?') . ': ' . ($l['layout'] ?? '') . " -> {$new}";
                    $l['layout_v1'] = (string) ($l['layout'] ?? '');
                    $l['layout'] = $new;
                    $line = json_encode($l, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
                }
                $out .= $line;
            }
            if ($write && $changes !== []) {
                ftruncate($h, 0);
                rewind($h);
                fwrite($h, $out);
                fflush($h);
            }
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
        return $changes;
    }
}
