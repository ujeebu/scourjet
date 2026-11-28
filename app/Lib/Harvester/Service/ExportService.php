<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Port\DeliveryTarget;
use App\Lib\Harvester\Port\Default\CsvDeliveryTarget;

/** What a dataset hands out: the rows of an export, the plain table, and delivery to a target. */
final class ExportService
{
    public function __construct(
        private readonly DatasetRecords $records,
        private readonly Rows $rows,
        private readonly ?\App\Lib\Settings\SettingsStore $settings = null,
    ) {}

    /** Whether the workspace's exports carry each value's own page as a column of its own (Settings: export.value_sources). */
    public function valueSources(string $workspaceId): bool
    {
        return (bool) ($this->settings?->get($workspaceId)['export']['value_sources'] ?? false);
    }

    /**
     * @param string $target 'csv' → CsvDeliveryTarget
     * @param array  $config Target-specific config (e.g. ['path' => '/tmp/out.csv'])
     * @return array{ok:bool,location:?string,count:int}
     */
    public function export(string $datasetId, string $target, array $config): array
    {
        $ds = $this->records->get($datasetId);
        $rows = $this->exportRows($datasetId, !empty($config['completeOnly']), !empty($config['needsCheck']));

        $deliveryTarget = $this->resolveDeliveryTarget($target);
        return $deliveryTarget->deliver($ds, $rows, $config + ['valueSources' => $this->valueSources($ds->workspaceId)]);
    }

    /**
     * The rows an export contains: cut rows never, rows a check left unconfirmed never (RowChecks: they wait for the
     * person's check), and with $completeOnly only rows that have a value in every schema column. With $needsCheck, the
     * export of the "Needs a check" view: only those unconfirmed rows.
     *
     * @return list<DatasetRow>
     */
    public function exportRows(string $datasetId, bool $completeOnly = false, bool $needsCheck = false): array
    {
        $rows = array_values(array_filter($this->rows->rows($datasetId), static fn(DatasetRow $r): bool => RowChecks::needsCheck($r) === $needsCheck)); // hides cut rows
        if (!$completeOnly) { return $rows; }
        $columns = Workbook::columns($this->records->get($datasetId));
        return array_values(array_filter($rows, static fn(DatasetRow $r): bool => Workbook::gridRow($r, $columns)['complete']));
    }

    /**
     * The export as a plain table (header + string cells, source_host/source_url after them: the page that holds the
     * row's values, Workbook::exportRow; then, with the workspace's export.value_sources setting, each value's own page
     * as a <column>_source column), the shape behind the xlsx file and the Copy all text.
     *
     * `options`: the xlsx sheet's (XlsxWriter::optionsFor: each column's type, the search's
     * languages, right to left for a request in a language written so).
     *
     * @return array{header:list<string>, rows:list<list<string>>, options: array<string, mixed>}
     */
    public function exportTable(string $datasetId, bool $completeOnly = false, bool $needsCheck = false): array
    {
        $ds = $this->records->get($datasetId);
        $columns = Workbook::columns($ds);
        $own = $this->valueSources($ds->workspaceId);
        $read = $this->exportRows($datasetId, $completeOnly, $needsCheck);
        // A column that mixes a share-alike API's values with other sources' is said on its rows (Engine\DataApi\ShareAlike).
        $marks = \App\Lib\Engine\DataApi\ShareAlike::marks(array_values($read), $columns);
        $rows = array_map(static fn(DatasetRow $r): array => Workbook::exportRow($r, $columns, (array) $ds->schema, $own, $marks), $read);
        // An attribution column when a value's data API asks it in exports (the parked data_api_terms: YouTube's).
        $attribution = array_filter(array_column($rows, 'attribution'), 'strlen') !== [];
        $out = array_map(static fn(array $g): array => Workbook::exportCells($g, $attribution), $rows);
        $header = Workbook::exportHeader($columns, $own, $attribution);
        return ['header' => $header, 'rows' => $out, 'options' => \App\Lib\Harvester\XlsxWriter::optionsFor($header, (array) $ds->schema, (array) $ds->sources)];
    }

    public function resolveDeliveryTarget(string $name): DeliveryTarget
    {
        return match ($name) {
            'csv'   => new CsvDeliveryTarget(),
            default => throw new \RuntimeException("Unknown delivery target: {$name}"),
        };
    }
}
