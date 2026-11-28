<?php

namespace App\Lib\Share;

use App\Lib\Harvester\Domain\{DatasetRow, RunStatus};
use App\Lib\Harvester\Service\{RowChecks, RunService, Workbook};

/**
 * The frozen copy behind a share link or an example (design section 3), made from the table's main view: the rows found and
 * not cut (nor waiting for a check), in table order, with the columns the table shows less those that never leave the
 * account (ColumnPrivacy), each value with the page it came from. It keeps the request and "Collected on" (the newest run's
 * end; while a run goes on, the moment the copy was made). Never a cut row, a mark, a note, the plan, a cost, the workspace
 * or its owner. At most $maxRows rows, the first in table order; `total` counts them all.
 *
 * The copy: {request, collected, made, columns: [{name, label}], rows: [[[value, source url], ...], ...], total,
 * sites: [host, ...] (most values first), removed: [{name, label, why}]}. Values are plain text, never HTML: the pages
 * escape them where they show them. A source is a web link (http or https) or the row's own page.
 */
final class FrozenCopy
{
    /** Why a search is not shared. */
    public const PERSON = 'person';
    public const EMPTY = 'empty';
    public const NO_COLUMNS = 'no_columns';

    /** @return array{copy: ?array<string, mixed>, refusal: string} */
    public static function of(RunService $svc, string $datasetId, int $maxRows, int $now, ?ColumnPrivacy $privacy = null): array
    {
        $privacy ??= ColumnPrivacy::default();
        $ds = $svc->getDataset($datasetId);
        $planKind = $svc->getPlan($datasetId)?->body['entity_type'] ?? '';
        if ($privacy->rowIsPerson($ds, is_scalar($planKind) ? (string) $planKind : '')) {
            return ['copy' => null, 'refusal' => self::PERSON];
        }
        $hidden = Workbook::hidden($ds);
        $shown = [];
        $removed = [];
        foreach ($ds->schema as $f) {
            $name = is_array($f) ? trim((string) ($f['name'] ?? '')) : '';
            if ($name === '' || in_array($name, $hidden, true)) { continue; }
            $why = $privacy->why($f);
            if ($why !== '') {
                $removed[] = ['name' => $name, 'label' => Workbook::label($name), 'why' => $why];
            } else {
                $shown[] = $name;
            }
        }
        $rows = array_values(array_filter($svc->rows($datasetId), static fn(DatasetRow $r): bool => $r->reviewState !== 'cut' && !RowChecks::needsCheck($r)));
        if ($rows === []) {
            return ['copy' => null, 'refusal' => self::EMPTY];
        }
        if ($shown === []) {
            return ['copy' => null, 'refusal' => self::NO_COLUMNS];
        }
        $rows = Workbook::arrivalOrder($rows);
        $columns = Workbook::columns($ds);
        $leftOut = array_values(array_diff($columns, $shown));
        $out = [];
        $sites = [];
        // A value only a data API whose terms forbid its redistribution (or set an age limit a frozen copy cannot keep) gave is
        // not frozen into the copy (the parked data_api_terms: YouTube's); its column is said left out.
        $terms = \App\Lib\Engine\DataApi\ApiTerms::on();
        $visible = array_values(array_diff($columns, $leftOut));
        $notShared = [];
        foreach (array_slice($rows, 0, max(1, $maxRows)) as $r) {
            $g = Workbook::gridRow($r, $columns, $leftOut, false);
            $cells = [];
            foreach ($g['cells'] as $i => $v) {
                if ($terms && $v !== '' && ($by = \App\Lib\Engine\DataApi\ValueExpiry::notShared($r, (string) ($visible[$i] ?? ''))) !== null) {
                    $notShared[(string) $visible[$i]] ??= $by;
                    $cells[] = ['', ''];
                    continue;
                }
                $url = '';
                foreach ($g['cell_sources'][$i] ?? [] as [$host, $u]) {
                    if ($u !== '') { $url = $u; break; }
                }
                $url = $v === '' ? '' : ($url !== '' ? $url : $g['source_url']);
                if ($url !== '' && ($host = strtolower((string) parse_url($url, PHP_URL_HOST))) !== '') {
                    $sites[$host] = ($sites[$host] ?? 0) + 1;
                }
                $cells[] = [$v, $url];
            }
            $out[] = $cells;
        }
        foreach ($notShared as $name => $by) {
            $removed[] = ['name' => $name, 'label' => Workbook::label($name), 'why' => 'its values from ' . $by . ': its terms keep them out of a shared copy'];
        }
        arsort($sites);
        $request = trim($ds->request) !== '' ? trim($ds->request) : trim($ds->objective);
        return ['copy' => [
            'request' => $request,
            'collected' => self::collectedOn($svc, $datasetId, $now),
            'made' => gmdate('Y-m-d\TH:i:s\Z', $now),
            'columns' => array_map(static fn(string $c): array => ['name' => $c, 'label' => Workbook::label($c)], $shown),
            'rows' => $out,
            'total' => count($rows),
            'sites' => array_map('strval', array_keys($sites)),
            'removed' => $removed,
        ], 'refusal' => ''];
    }

    /** What the owner reads when a search is not shared. */
    public static function refusalText(string $refusal): string
    {
        return match ($refusal) {
            self::PERSON => "This search can't be shared: each row is a person.",
            self::EMPTY => 'Nothing to share yet: this search has no rows.',
            self::NO_COLUMNS => 'Nothing to share: every column is about a person or is a phone or email.',
            default => '',
        };
    }

    /** The newest run's end, in UTC; the copy's own time while a run goes on or when no run has ended. */
    private static function collectedOn(RunService $svc, string $datasetId, int $now): string
    {
        $newest = null;
        foreach ($svc->runs($datasetId) as $run) {
            if (in_array($run->status, [RunStatus::Running, RunStatus::Queued], true)) { $newest = null; break; }
            $t = $run->finishedAt !== null ? strtotime($run->finishedAt, $now) : false;
            if ($t !== false && ($newest === null || $t > $newest)) { $newest = $t; }
        }
        return gmdate('Y-m-d\TH:i:s\Z', $newest ?? $now);
    }
}
