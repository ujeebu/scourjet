<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Domain\Dataset;

/**
 * A first answer asked of a model with web search (WebSearchModel) when a search is planned: the request, its columns and its
 * row target, and JSON back with each row's page and each value's own page, as the head-to-head asks its arms. Its answer is
 * read by rules (the first JSON array of objects in it); an answer with no row is none. Built for later: no live model is
 * wired yet (Scout::source gives the stored answers only).
 */
final class LiveScoutSource implements ScoutSource
{
    public const SOURCE_KEY = 'source_url';
    public const VALUE_SOURCES_KEY = 'value_sources';

    public function __construct(private readonly WebSearchModel $model, private readonly int $maxRows = 40) {}

    public function answer(Dataset $d): ?ScoutAnswer
    {
        $columns = self::columns($d);
        if ($columns === []) { return null; }
        $text = $this->model->answer(self::prompt($d, $columns, $this->maxRows));
        if ($text === null || trim($text) === '') { return null; }
        $answer = ScoutAnswer::fromObjects(self::objects($text), $columns, $this->model->name(), $this->model->searches());
        return $answer->rows !== [] ? $answer : null;
    }

    /**
     * The prompt: the request, the columns, the row target (the search's, at most $maxRows), one row per entity, nothing
     * guessed, and JSON back with each row's page (source_url) and the page of a value read elsewhere (value_sources).
     *
     * @param list<string> $columns
     */
    public static function prompt(Dataset $d, array $columns, int $maxRows): string
    {
        $rows = !empty($d->budget[\App\Lib\Harvester\Domain\SearchState::NO_ROW_LIMIT]) ? $maxRows   // no row limit: the scout's most
            : max(1, min($maxRows, (int) ($d->budget['max_rows'] ?? $maxRows) ?: $maxRows));
        $quoted = implode(', ', array_map(static fn(string $c): string => (string) json_encode($c, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $columns));
        $request = trim($d->request !== '' ? $d->request : $d->objective);
        return implode("\n", [
            'Request: ' . $request,
            '',
            "Build this dataset. Find as many rows as you can that match the request, up to $rows. One row per distinct entity: never the same one twice. "
                . 'Fill each column where the information exists; leave a value empty ("") rather than guess.',
            '',
            "Columns: $quoted",
            '',
            'For each row, give "' . self::SOURCE_KEY . '": the URL of the page that shows its values. Where a value comes from another page, give that page\'s URL in "'
                . self::VALUE_SOURCES_KEY . '", under the column\'s name.',
            '',
            "Answer with JSON only, no text before or after it: an array of objects, one per row, each with the keys $quoted, \"" . self::SOURCE_KEY . '" and "' . self::VALUE_SOURCES_KEY . '".',
        ]) . "\n";
    }

    /**
     * The objects of the first JSON array in an answer (in a fenced block or bare), or of the answer when it is one; [] when
     * it holds none.
     *
     * @return list<mixed>
     */
    public static function objects(string $text): array
    {
        $t = trim($text);
        if (preg_match('/```(?:json)?\s*(.*?)```/is', $t, $m) === 1) { $t = trim($m[1]); }
        $all = json_decode($t, true);
        if (is_array($all) && array_is_list($all)) { return $all; }
        $start = strpos($t, '[');
        $end = strrpos($t, ']');
        if ($start === false || $end === false || $end <= $start) { return []; }
        $part = json_decode(substr($t, $start, $end - $start + 1), true);
        return is_array($part) && array_is_list($part) ? $part : [];
    }

    /** @return list<string> the search's column names */
    private static function columns(Dataset $d): array
    {
        return array_values(array_filter(array_map(static fn($f): string => is_array($f) ? trim((string) ($f['name'] ?? '')) : (is_string($f) ? trim($f) : ''),
            (array) $d->schema), 'strlen'));
    }
}
