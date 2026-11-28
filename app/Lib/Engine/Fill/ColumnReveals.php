<?php

declare(strict_types=1);

namespace App\Lib\Engine\Fill;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, Candidate, CandidateProvider, ReadContext, ReadTarget, RowPages};
use App\Lib\Harvester\Entity\FillStore;

/**
 * The column fill's reveals (the parked column_fill, with page reveals on): each queued page, whose HTML showed a control of
 * a still-empty column's kind, is read once more through the reveal reader (its controls clicked) for those columns alone.
 * Held across searches as a reveal of the page is (AttemptRecord::REVEAL). Each page read is noted, as ColumnFillCandidates
 * notes its own (log), under the source `reveal`.
 */
final class ColumnReveals implements CandidateProvider
{
    public const SOURCE = 'reveal';

    /** @var list<array{row: string, url: string, source: string, asked: list<string>, found: list<string>, fresh: bool, read: bool}> */
    public array $log = [];

    /** @param array<string, array{url: string, fields: list<string>, kinds: list<string>, source: string}> $queue row id => its page */
    public function __construct(private readonly array $queue) {}

    public function via(): string
    {
        return AttemptRecord::REVEAL;
    }

    public function rows(FillStore $store): array
    {
        return array_values(array_filter($store->rows(), fn(DatasetRow $r): bool => isset($this->queue[$r->id])));
    }

    public function wanted(DatasetRow $row, ReadContext $ctx): array
    {
        $tried = AttemptRecord::of($row);
        return array_values(array_filter($this->queue[$row->id]['fields'] ?? [], static fn(string $f): bool => RowPages::isEmpty($row->fields[$f] ?? null)
            && !isset($tried[$f][AttemptRecord::REVEAL][AttemptRecord::READ])));
    }

    public function next(ReadTarget $t): ?Candidate
    {
        if ($t->step++ > 0) { return null; }
        return new Candidate($this->queue[$t->row->id]['url'], $t->want, self::SOURCE, true, true);
    }

    public function onPage(ReadTarget $t, Candidate $c, array $page): void
    {
        $this->log[] = ['row' => $t->row->id, 'url' => $c->url, 'source' => self::SOURCE, 'asked' => $c->fields,
            'found' => array_values(array_intersect($c->fields, array_keys($page['values']))), 'fresh' => (bool) ($page['fresh'] ?? false), 'read' => (bool) $page['read']];
        if ($page['attempted'] && !$page['read']) { $t->failed = $c->fields; }
        if (!$page['read']) { return; }
        $t->tried = $c->fields;
        $t->reads[] = ['fields' => $page['values'], 'url' => $c->url];
    }

    public function outcome(ReadTarget $t): ?array
    {
        if ($t->tried === [] && $t->failed === []) { return null; }
        return ['read' => $t->tried, 'failed' => $t->failed, 'counted' => $t->tried !== [], 'for' => $t->tried];
    }
}
