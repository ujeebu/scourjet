<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Language\LanguageGuess;
use App\Lib\Harvester\Language\TextUnits;

/**
 * The planning prompt's section on a quick first answer (the parked scout_answer): what it is (unchecked, its sites and words
 * to plan with, never its rows), the sites its rows cite with the rows on each and a few example pages (pages several rows
 * cite first, they list rows), the words two of its row names or more use, and the languages their letters show. Capped in
 * size (thresholds.json scout): its site lines are cut from the end until it fits, the cut ones counted. Generic (R10): it
 * names no site or use case of its own; the answer's are data.
 */
final class ScoutPrompt
{
    public const HEADING = 'A QUICK FIRST ANSWER (unchecked; use it to find sources, never as rows):';

    /** @return list<string> the section's lines, its heading first */
    public static function lines(ScoutAnswer $a): array
    {
        $hosts = $a->hosts();
        $pages = count($a->pages());
        $rows = count($a->rows);
        $counted = sprintf('%d %s citing %d %s on %d %s', $rows, $rows === 1 ? 'row' : 'rows', $pages, $pages === 1 ? 'page' : 'pages',
            count($hosts), count($hosts) === 1 ? 'site' : 'sites');
        $head = self::HEADING . ' ' . ($a->searched
            ? "a model with web search answered this request with $counted. The pages exist (it read them), but its rows are not checked: the engine reads "
                . 'each cited page itself and keeps only the rows the page shows. Plan the sites it cites like any source where they hold many rows of this kind '
                . '(their own search, a listing page, a web search on the site); an address it cites may be a read_listing url.'
            : "a model answered this request from memory, with no web access, with $counted. Its addresses may not exist and its rows are not checked: "
                . 'take its sites and words as leads, never as rows.');
        $tail = array_values(array_filter([self::words($a), self::languages($a)], static fn(?string $l): bool => $l !== null));
        $max = max(1, (int) Thresholds::get('scout.prompt_chars'));
        for ($shown = min(count($hosts), max(0, (int) Thresholds::get('scout.prompt_hosts'))); ; $shown--) {
            $lines = [$head, ...self::hostLines($hosts, $shown), ...$tail];
            if ($shown <= 1 || mb_strlen(implode("\n", $lines)) <= $max) { return $lines; }
        }
    }

    /**
     * The sites' lines: the first $shown sites, each with its rows and up to scout.prompt_pages of its pages (a page several rows
     * cite says how many), then one line counting the others.
     *
     * @param array<string, array{rows: int, pages: list<array{url: string, rows: list<string>}>}> $hosts
     * @return list<string>
     */
    private static function hostLines(array $hosts, int $shown): array
    {
        if ($hosts === []) { return []; }
        $perHost = max(1, (int) Thresholds::get('scout.prompt_pages'));
        $out = ['- SITES IT CITES (its rows on each; example pages, those several rows cite first):'];
        foreach (array_slice($hosts, 0, $shown, true) as $host => $h) {
            $pages = $h['pages'];
            // Pages several rows cite first (pages() order), then the shortest addresses: a listing before a row's own page.
            usort($pages, static fn(array $x, array $y): int => [count($y['rows']), strlen($x['url'])] <=> [count($x['rows']), strlen($y['url'])]);
            $shownPages = array_map(static fn(array $p): string => $p['url'] . (count($p['rows']) > 1 ? ' (' . count($p['rows']) . ' rows)' : ''),
                array_slice(array_values(array_filter($pages, static fn(array $p): bool => strlen($p['url']) <= 300)), 0, $perHost));
            $more = count($pages) - count($shownPages);
            $out[] = '  - ' . $host . ': ' . $h['rows'] . ($h['rows'] === 1 ? ' row' : ' rows') . ($shownPages !== [] ? '; ' . implode(', ', $shownPages) : '')
                . ($more > 0 ? '; and ' . $more . ' more ' . ($more === 1 ? 'page' : 'pages') : '');
        }
        $rest = array_slice($hosts, $shown, null, true);
        if ($rest !== []) {
            $restRows = array_sum(array_column($rest, 'rows'));
            $out[] = '  - and ' . count($rest) . ' more ' . (count($rest) === 1 ? 'site' : 'sites') . ' with ' . $restRows . ($restRows === 1 ? ' row' : ' rows')
                . (count($rest) === $restRows ? ($restRows === 1 ? '' : ', one each') : '');
        }
        return $out;
    }

    /**
     * The words two of its row names or more use (letters, at least an evidence word's length: Language\TextUnits), the most
     * used first, at most scout.prompt_words; null when none is shared.
     */
    private static function words(ScoutAnswer $a): ?string
    {
        $count = [];
        foreach ($a->rows as $r) {
            $seen = [];
            foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($r->name()), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
                if (isset($seen[$w]) || preg_match('/\p{L}/u', $w) !== 1 || !TextUnits::isEvidence($w)) { continue; }
                $seen[$w] = true;
                $count[$w] = ($count[$w] ?? 0) + 1;
            }
        }
        $shared = array_filter($count, static fn(int $n): bool => $n >= 2);
        if ($shared === []) { return null; }
        uksort($shared, static fn(string $x, string $y): int => [$shared[$y], $x] <=> [$shared[$x], $y]);
        $top = array_slice($shared, 0, max(1, (int) Thresholds::get('scout.prompt_words')), true);
        return '- WORDS TWO OR MORE OF ITS ROW NAMES USE (words real pages name such rows with): '
            . implode(', ', array_map(static fn(string $w, int $n): string => "$w ($n)", array_keys($top), $top));
    }

    /** The languages its row names' letters show (Language\LanguageGuess: script and marks only), the most names first; null when none tells. */
    private static function languages(ScoutAnswer $a): ?string
    {
        $count = [];
        $names = 0;
        foreach ($a->rows as $r) {
            $name = $r->name();
            if ($name === '') { continue; }
            $names++;
            $l = LanguageGuess::of($name);
            if ($l !== null && $l !== '') { $count[$l] = ($count[$l] ?? 0) + 1; }
        }
        if ($count === []) { return null; }
        arsort($count);
        $told = array_sum($count);
        return "- LANGUAGES ITS ROW NAMES' LETTERS SHOW: " . implode(', ', array_map(static fn(string $l, int $n): string => "$l ($n " . ($n === 1 ? 'name' : 'names') . ')',
            array_keys($count), $count)) . ($told < $names ? '; the other names\' letters do not tell' : '');
    }
}
