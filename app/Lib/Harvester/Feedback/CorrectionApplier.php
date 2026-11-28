<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\SingleRecordExtractor;

/**
 * Re-extracts a row's page (harder/name-focused) and merges the recovered fields over
 * the existing row, so that a bad host-like name (or other thin extraction) is replaced
 * with the real value found on a fresh extraction pass.
 *
 * Intended for rows flagged with action=correct in the feedback loop.
 */
final class CorrectionApplier
{
    public function __construct(private readonly SingleRecordExtractor $extractor) {}

    /**
     * Re-extract a row's page (harder/name-focused) and merge the recovered fields over the
     * existing row. Returns the corrected row, or null if re-extraction yields nothing usable.
     *
     * @param array<string,mixed> $row  must contain a 'url'
     * @return array<string,mixed>|null
     */
    public function apply(array $row): ?array
    {
        if (!isset($row['url']) || (string) $row['url'] === '') {
            // Nothing to re-fetch — return unchanged (no url to work from).
            return $row;
        }

        $rec = $this->extractor->extract((string) $row['url']);

        if ($rec === null) {
            // Re-extraction yielded nothing usable — drop the row.
            return null;
        }

        // Merge: start from the existing row, then overlay every non-empty field from the
        // freshly-extracted record (new values win, e.g. a real name replacing the host-name).
        $merged = $row;
        foreach ($rec as $field => $value) {
            if ($value !== null && $value !== '') {
                $merged[$field] = $value;
            }
        }

        return $merged;
    }
}
