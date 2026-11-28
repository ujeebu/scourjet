<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Every version of a value (#380): the value, where it was read (the page or record), when, and the refresh run that read it,
 * oldest first. A refresh that changes a value keeps its first version (the old value, from where and when it was first read)
 * and the new one; a person who restores an earlier version keeps that as a version too, so nothing a refresh changed is
 * lost and every change can be undone. A value no refresh ever changed has one version: as the row holds it, from its
 * sources (made up on reading, never stored).
 */
final class ValueHistory
{
    public function __construct(private readonly RefreshStore $store) {}

    /**
     * The versions of $field of row $r, oldest first; the one the row holds now is marked `current`.
     *
     * @return list<array{value: mixed, kind: string, url: string, host: string, at: string, search?: string, run?: string, by?: string, was?: mixed, current?: bool}>
     */
    public function cell(string $datasetId, DatasetRow $r, string $field, ?ValueCompare $compare = null): array
    {
        $kept = $this->store->versions($datasetId, $r->id, $field);
        $current = $r->fields[$field] ?? null;
        $same = static fn(mixed $a, mixed $b): bool => $compare !== null ? $compare->same($field, $a, $b)
            : trim((string) (is_scalar($a) ? $a : json_encode($a))) === trim((string) (is_scalar($b) ? $b : json_encode($b)));
        if ($kept === []) {
            if ($current === null || $current === '' || $current === []) { return []; }
            $from = self::firstSource($r, $field, $current, $same);
            return [['value' => $current, 'kind' => 'first'] + $from + ['current' => true]];
        }
        $out = array_map(static fn(array $v): array => array_intersect_key($v, array_flip(['value', 'kind', 'url', 'host', 'at', 'search', 'run', 'by', 'was', 'record']))
            + ['url' => '', 'host' => '', 'at' => ''], $kept);
        for ($i = count($out) - 1; $i >= 0; $i--) {
            if ($same($out[$i]['value'], $current)) { $out[$i]['current'] = true; break; }
        }
        return $out;
    }

    /**
     * Where the value a row holds was first read: its field source that gives it, the earliest.
     *
     * @param \Closure(mixed, mixed): bool $same
     * @return array{url: string, host: string, at: string, record?: string}
     */
    private static function firstSource(DatasetRow $r, string $field, mixed $value, \Closure $same): array
    {
        $best = null;
        foreach ((array) ($r->fieldSources[$field] ?? []) as $e) {
            if (!is_array($e) || !$same($e['value'] ?? null, $value)) { continue; }
            if ($best === null || strcmp((string) ($e['at'] ?? ''), (string) ($best['at'] ?? '')) < 0) { $best = $e; }
        }
        $best ??= ['url' => (string) ($r->source['url'] ?? ''), 'host' => (string) ($r->source['host'] ?? ''), 'at' => ''];
        return ['url' => (string) ($best['url'] ?? ''), 'host' => (string) ($best['host'] ?? ''), 'at' => (string) ($best['at'] ?? '')]
            + (is_scalar($best['record'] ?? null) && (string) $best['record'] !== '' ? ['record' => (string) $best['record']] : []);
    }
}
