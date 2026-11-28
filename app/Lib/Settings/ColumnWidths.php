<?php
namespace App\Lib\Settings;

/**
 * Pure, no IO: the column widths a person set on a search's grid, kept with their workspace's settings under ui.col_widths
 * (spec item 16; wb-col-widths.js sets them, POST /settings/ui saves them, the workbook applies them at first paint).
 *
 * ui.col_widths is a list of {ds, at, cols}: one entry a search, its widths (column name => px) and when they were set. A
 * list, never a map, so SettingsStore::save puts it back whole (it merges maps key by key, which would keep the searches
 * that left and a set that was cleared).
 */
final class ColumnWidths
{
    public const MIN = 60;
    public const MAX = 800;
    public const SEARCHES = 100;
    /** The most columns one search keeps widths for; a set past it keeps its first ones. */
    private const COLUMNS = 200;
    /** A column name past this length is no name the grid has. */
    private const NAME_MAX = 60;

    /** @return array<string, int> column name => px */
    public static function of(array $settings, string $datasetId): array
    {
        foreach (self::entries($settings['ui']['col_widths'] ?? []) as $e) {
            if ($e['ds'] === $datasetId) { return $e['cols']; }
        }
        return [];
    }

    /** $ui with $datasetId's widths set to $cols (names of at most 60 characters, px clamped to MIN..MAX; [] clears), stamped $now; past SEARCHES searches the oldest leave. */
    public static function with(array $ui, string $datasetId, array $cols, int $now): array
    {
        $kept = array_values(array_filter(self::entries($ui['col_widths'] ?? []), static fn(array $e): bool => $e['ds'] !== $datasetId));
        $clean = self::clean($cols);
        if ($clean !== []) { $kept[] = ['ds' => $datasetId, 'at' => $now, 'cols' => $clean]; }
        usort($kept, static fn(array $a, array $b): int => $a['at'] <=> $b['at']);
        $ui['col_widths'] = array_slice($kept, -self::SEARCHES);
        return $ui;
    }

    /** @return array<string, int> the widths that can be kept: a name the grid can have, a number of pixels within bounds */
    private static function clean(array $cols): array
    {
        $out = [];
        foreach ($cols as $name => $px) {
            $name = (string) $name;
            if ($name === '' || mb_strlen($name) > self::NAME_MAX || !is_numeric($px) || count($out) >= self::COLUMNS) { continue; }
            $out[$name] = max(self::MIN, min(self::MAX, (int) round((float) $px)));
        }
        return $out;
    }

    /** @return list<array{ds: string, at: int, cols: array<string, int>}> the stored entries of the expected shape */
    private static function entries(mixed $stored): array
    {
        $out = [];
        foreach (is_array($stored) ? $stored : [] as $e) {
            if (!is_array($e) || !is_string($e['ds'] ?? null) || !is_array($e['cols'] ?? null)) { continue; }
            $out[] = ['ds' => $e['ds'], 'at' => (int) ($e['at'] ?? 0), 'cols' => self::clean($e['cols'])];
        }
        return $out;
    }
}
