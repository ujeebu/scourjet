<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * Past marks as few-shot lines for the reading and judging prompts: at most MAX of this
 * workspace's labels like the page at hand, chosen in tiers:
 *   1. the same host and layout;
 *   2. the same entity type and, for a cell's mark, the same field kind.
 * A mark of another entity type, or of another field kind elsewhere, is never shown. Within a
 * tier the latest marks come first; a line already chosen is not repeated. A line from another
 * host names no value (only what was wrong with it). Small and deterministic: the same labels
 * and page give the same lines, in the same order, and no labels give no lines (the prompt stays
 * as it was).
 *
 * Reading takes the cell marks and the rows cut as no entry; judging takes the rows cut as no
 * entry, the rows kept as verified and, from this dataset only, the cuts about what its search
 * wants (not what was asked for, outside the area, other with a reason): another search may want
 * them.
 */
final class LabelExamples
{
    public const MAX = 5;
    private const VALUE_MAX = 80;
    /** Cut reasons that speak for one search only. */
    private const OWN_SEARCH = ['wrong_entity', 'outside_area', 'other'];

    /** @param list<array<string,mixed>> $labels the workspace's current labels (LabelStore::current) */
    public function __construct(private readonly array $labels, private readonly string $entityType, private readonly array $fieldTypes, private readonly string $datasetId = '') {}

    public static function of(LabelStore $store, Dataset $ds): self
    {
        return new self($store->current($ds->workspaceId), MarkLabels::entityType($ds), MarkLabels::fieldTypes($ds->schema), $ds->id);
    }

    /**
     * The labels a line can come from, without the row values they carry (`fields`): recorded with
     * a pass's start state, so a replay's prompts are the run's. @return list<array<string,mixed>>
     */
    public function labels(): array
    {
        $out = [];
        foreach ($this->labels as $l) {
            if (($this->forReading($l) || $this->forJudging($l)) && self::line($l, true) !== null) {
                unset($l['fields']);
                $out[] = $l;
            }
        }
        return $out;
    }

    /** Lines for judging a batch of rows: those for the page the first of them was read on. @param list<\App\Lib\Harvester\Row> $rows @return list<string> */
    public function forRows(array $rows): array
    {
        foreach ($rows as $r) {
            $url = (string) ($r->provenance['url'] ?? '');
            if ($url !== '') { return $this->forJudge($url); }
        }
        return $this->forJudge('');
    }

    public function isEmpty(): bool
    {
        return $this->labels === [];
    }

    /** Lines for reading the page at $url. @return list<string> */
    public function forRead(string $url): array
    {
        return $this->pick($url, $this->forReading(...));
    }

    /** Lines for judging rows read on the page at $url. @return list<string> */
    public function forJudge(string $url): array
    {
        return $this->pick($url, $this->forJudging(...));
    }

    private function forReading(array $l): bool
    {
        return ($l['mark'] ?? '') === 'cell' || (($l['mark'] ?? '') === 'cut' && ($l['code'] ?? '') === 'not_entity');
    }

    private function forJudging(array $l): bool
    {
        $mark = (string) ($l['mark'] ?? '');
        $code = (string) ($l['code'] ?? '');
        return ($mark === 'cut' && $code === 'not_entity') || ($mark === 'keep' && $code === 'verified')
            || ($mark === 'cut' && in_array($code, self::OWN_SEARCH, true) && ($l['dataset'] ?? '') === $this->datasetId && $this->datasetId !== '');
    }

    /** @param callable(array):bool $wanted @return list<string> */
    private function pick(string $url, callable $wanted): array
    {
        $host = $url !== '' ? PageLayout::host($url) : '';
        $layout = $url !== '' ? PageLayout::of($url) : '';
        $kinds = array_values($this->fieldTypes);
        $tiers = [[], []];
        foreach ($this->labels as $l) {
            if (!$wanted($l)) { continue; }
            $kind = (string) ($l['field_type'] ?? '');
            if ($host !== '' && ($l['host'] ?? '') === $host && ($l['layout'] ?? '') === $layout) {
                $tiers[0][] = $l;
            } elseif (($l['entity_type'] ?? '') === $this->entityType && ($kind === '' || in_array($kind, $kinds, true))) {
                $tiers[1][] = $l;
            }
        }
        $out = [];
        foreach ($tiers as $t => $tier) {
            // Newest first, compared as text: <=> reads numeric-looking strings ("1e5", hex digits) as numbers.
            usort($tier, static fn(array $a, array $b): int => strcmp((string) ($b['at'] ?? ''), (string) ($a['at'] ?? '')) ?: strcmp((string) ($b['id'] ?? ''), (string) ($a['id'] ?? '')));
            foreach ($tier as $l) {
                $line = self::line($l, $t === 0 || ($l['host'] ?? '') === $host);
                if ($line !== null && !in_array($line, $out, true)) { $out[] = $line; }
                if (count($out) >= self::MAX) { return $out; }
            }
        }
        return $out;
    }

    /** One label as a short line ($withValue: naming the value), or null when it says nothing a prompt can use. */
    private static function line(array $l, bool $withValue): ?string
    {
        $v = trim((string) preg_replace('/\s+/u', ' ', (string) ($l['value'] ?? '')));
        if ($v === '') { return null; }
        $v = '"' . str_replace('"', "'", mb_strlen($v) > self::VALUE_MAX ? mb_substr($v, 0, self::VALUE_MAX - 1) . '…' : $v) . '"';
        $col = (string) ($l['column'] ?? '');
        $text = trim((string) preg_replace('/\s+/u', ' ', (string) ($l['text'] ?? '')));
        $text = mb_substr(str_replace('"', "'", $text), 0, 120);
        $cell = $withValue ? "the $col $v" : "a $col value";
        $entry = $withValue ? $v : 'an entry';
        $what = match ([(string) ($l['mark'] ?? ''), (string) ($l['code'] ?? '')]) {
            ['cell', 'wrong_value'] => "$cell was wrong",
            ['cell', 'wrong_column'] => ($withValue ? $v : "a $col value") . " does not belong in the $col column",
            ['cell', 'other_entity'] => "$cell belonged to another entry or to the site itself, not to the entry it was given to",
            ['cut', 'not_entity'] => $withValue ? "$v was not an entry (a category, a directory or a list page)" : 'an entry was a category, a directory or a list page, not an entry',
            ['cut', 'wrong_entity'] => "$entry was not what the search is for",
            ['cut', 'outside_area'] => "$entry was outside the search's area",
            ['cut', 'other'] => $text !== '' ? "$entry was cut: $text" : null,
            ['keep', 'verified'] => $withValue ? "$v was checked and is right" : null,
            default => null,
        };
        if ($what === null) { return null; }
        $where = (string) ($l['host'] ?? '') . (string) ($l['layout'] ?? '');
        return '- ' . ($where !== '' ? "On $where: " : '') . $what . '.';
    }
}
