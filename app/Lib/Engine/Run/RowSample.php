<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;

/** The search's stored rows as a reconsideration reads them: each row's values, its review state and its source's host. */
final class RowSample
{
    /** @return list<array{values: array<string, mixed>, state: string, source: string}> the latest last */
    public static function of(?FillStore $store): array
    {
        $out = [];
        foreach ($store?->allRows() ?? [] as $r) {
            if (!$r instanceof DatasetRow) { continue; }
            $out[] = ['values' => $r->fields, 'state' => $r->reviewState, 'source' => (string) parse_url((string) ($r->source['url'] ?? ''), PHP_URL_HOST)];
        }
        return $out;
    }
}
