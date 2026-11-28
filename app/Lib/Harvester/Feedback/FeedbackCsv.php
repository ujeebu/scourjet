<?php
namespace App\Lib\Harvester\Feedback;

final class FeedbackCsv
{
    /**
     * Parse a reviewed CSV with an `action` (exclude|boost|correct) column and a `reason` column.
     * Other columns become the row snapshot. Rows without an action are skipped.
     * An optional `corrected_value` column is returned for every item (empty string when absent).
     *
     * @return list<array{row_id:?string,verdict:string,reason:string,corrected_value:string,row:array<string,string>}>
     */
    public static function parse(string $path): array
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            throw new \RuntimeException("Cannot read feedback CSV: $path");
        }
        // Skip leading comment lines (# guidance: ...) to reach the CSV header
        $header = false;
        while (($line = fgets($fh)) !== false) {
            if (str_starts_with(ltrim($line), '#')) {
                continue;
            }
            // Parse this line as the CSV header
            $parsed = str_getcsv(rtrim($line, "\r\n"), ',', '"', '');
            $header = $parsed !== false ? $parsed : false;
            break;
        }
        if ($header === false) {
            fclose($fh);
            return [];
        }
        $items = [];
        while (($cols = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $assoc = [];
            foreach ($header as $i => $name) {
                $assoc[(string) $name] = $cols[$i] ?? '';
            }
            $action = strtolower(trim($assoc['action'] ?? ''));
            if ($action !== 'exclude' && $action !== 'boost' && $action !== 'correct') {
                continue;
            }
            $reason = (string) ($assoc['reason'] ?? '');
            $correctedValue = (string) ($assoc['corrected_value'] ?? '');
            $rowId = isset($assoc['row_id']) && $assoc['row_id'] !== '' ? (string) $assoc['row_id'] : null;
            unset($assoc['action'], $assoc['reason'], $assoc['corrected_value']);
            $items[] = [
                'row_id' => $rowId,
                'verdict' => $action,
                'reason' => $reason,
                'corrected_value' => $correctedValue,
                'row' => $assoc,
            ];
        }
        fclose($fh);
        return $items;
    }

    /**
     * Read leading lines of the form `# guidance: <text>` from a review CSV and return them
     * joined by a space. Returns an empty string if no guidance lines are present.
     */
    public static function parseGuidance(string $path): string
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            return '';
        }
        $parts = [];
        while (($line = fgets($fh)) !== false) {
            $trimmed = ltrim($line);
            if (!str_starts_with($trimmed, '#')) {
                break;
            }
            // Match: # guidance: <text>
            if (preg_match('/^#\s*guidance:\s*(.+)/i', trim($line), $m)) {
                $parts[] = trim($m[1]);
            }
        }
        fclose($fh);
        return implode(' ', $parts);
    }
}
