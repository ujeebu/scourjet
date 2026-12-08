<?php
namespace App\Lib\Harvester\Port\Default;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\CsvExporter;
use App\Lib\Harvester\Service\Workbook;
use App\Lib\Harvester\Port\DeliveryTarget;

final class CsvDeliveryTarget implements DeliveryTarget
{
    /**
     * Deliver rows as a CSV file.
     *
     * @param Dataset      $d      The dataset (schema used to determine columns)
     * @param DatasetRow[] $rows   Rows to export
     * @param array        $config Must include 'path' => <output file path>
     * @return array{ok:bool,location:?string,count:int}
     */
    public function deliver(Dataset $d, array $rows, array $config): array
    {
        $path = $config['path'] ?? null;
        if ($path === null) {
            return ['ok' => false, 'location' => null, 'count' => 0];
        }

        // Cells go through the same Workbook::gridRow path as the grid, TSV and xlsx, so a list
        // field or odd UTF-8 reads the same in every format. Source host/url come last; they
        // are engine metadata, not schema fields.
        $columns = Workbook::columns($d);
        $own = !empty($config['valueSources']);
        // The page that holds the row's values as its source, and each value's own page when asked (Workbook::exportRow); an
        // attribution column when a value's data API asks it in exports (the parked data_api_terms: YouTube's). An export of
        // every row (partly confirmed ones too) says each row's level: the Confirmed column (RowConfirmation).
        $level = !empty($config['confirmedColumn']);
        $made = [];
        $byId = [];
        // A column that mixes a share-alike API's values with other sources' is said on its rows (Engine\DataApi\ShareAlike).
        $marks = \App\Lib\Engine\DataApi\ShareAlike::marks(array_values($rows), $columns);
        foreach ($rows as $r) { $made[$r->id] = Workbook::exportRow($r, $columns, (array) $d->schema, $own, $marks); $byId[$r->id] = $r; }
        $attribution = array_filter(array_column($made, 'attribution'), 'strlen') !== [];
        $header = Workbook::exportHeader($columns, $own, $attribution, $level);
        $exportRows = [];
        foreach ($made as $id => $g) {
            $exportRows[] = ['id' => (string) $id, 'data' => array_combine($header, Workbook::exportCells($g, $attribution,
                $level ? \App\Lib\Harvester\Service\RowConfirmation::exportCell($byId[$id]) : null))];
        }
        $columns = $header;

        try {
            $count = CsvExporter::write($path, $exportRows, $columns);
            return ['ok' => true, 'location' => $path, 'count' => $count];
        } catch (\Throwable $e) {
            return ['ok' => false, 'location' => null, 'count' => 0];
        }
    }
}
