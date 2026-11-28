<?php

declare(strict_types=1);

namespace App\Test\Engine\Scout;

/**
 * Made-up first answers in the shapes a head-to-head run stores them (Test\Eval\HeadToHead\ArmSearch: <run>/searches/<arm>/
 * <case>.json): a search's dataset, one pass, its rows with their values, row source, sources and each value's own source.
 */
final class ScoutFixture
{
    public const REQUEST = 'Tea shops in a country with website, city and the price of 100 g of green tea';
    public const COLUMNS = ['Shop', 'Website', 'City', 'Price'];

    /**
     * @param list<array{0: array<string, string>, 1: string, 2?: array<string, string>}> $rows values, the row's page, value => page
     * @param list<string> $columns
     * @return array<string, mixed>
     */
    public static function stored(array $rows, array $columns = self::COLUMNS, string $request = self::REQUEST, string $arm = 'chatgpt'): array
    {
        $out = [];
        foreach (array_values($rows) as $i => $r) {
            [$values, $page] = $r;
            $fieldSources = [];
            foreach ($r[2] ?? [] as $col => $u) { $fieldSources[$col] = [['value' => (string) ($values[$col] ?? ''), 'url' => $u, 'host' => (string) parse_url($u, PHP_URL_HOST)]]; }
            $out[] = ['id' => sprintf('%s-%03d', $arm, $i + 1), 'datasetId' => "$arm-case", 'fields' => $values,
                'source' => $page !== '' ? ['source' => 'answer', 'url' => $page, 'host' => (string) parse_url($page, PHP_URL_HOST)] : ['source' => 'answer'],
                'sources' => $page !== '' ? [['url' => $page, 'host' => (string) parse_url($page, PHP_URL_HOST)]] : [], 'fieldSources' => $fieldSources, 'reviewState' => 'pending'];
        }
        return ['dataset' => ['id' => "$arm-case", 'objective' => $request, 'schema' => array_map(static fn(string $c): array => ['name' => $c], $columns),
            'search' => ['status' => 'done', 'stopReason' => 'answered'], 'stats' => []],
            'runs' => [['id' => 'answer', 'datasetId' => "$arm-case", 'cycle' => 1, 'summary' => ['credits' => 0, 'llmUsd' => 0.5]]],
            'rows' => $out, 'answer' => ['arm' => $arm, 'format' => 'json', 'note' => null]];
    }

    /** The tea shops' answer: two shops on one listing page, three on their own pages (one on a www host), one with no page. @return array<string, mixed> */
    public static function teaShops(string $request = self::REQUEST): array
    {
        return self::stored([
            [['Shop' => 'Gruener Teeladen', 'Website' => 'https://teeladen.example/', 'City' => 'Hanau', 'Price' => '5.29'], 'https://www.teeladen.example/gruener-tee', ['City' => 'https://teeladen.example/impressum']],
            [['Shop' => 'Das Sylter Teehaus', 'Website' => 'https://teehaus.example/', 'City' => 'Sylt', 'Price' => '6.10'], 'https://list.example/best-tea-shops'],
            [['Shop' => 'Tee Kontor Kiel', 'Website' => 'https://kontor.example/', 'City' => 'Kiel', 'Price' => '4.90'], 'https://list.example/best-tea-shops'],
            [['Shop' => 'Hamburger Teehaus', 'Website' => 'https://hamburg.example/', 'City' => 'Hamburg', 'Price' => '3.50'], 'https://hamburg.example/shop/gruener-tee'],
            [['Shop' => 'Teeladen Herzberg', 'Website' => 'https://herzberg.example/', 'City' => 'Herzberg', 'Price' => ''], 'https://herzberg.example/'],
            [['Shop' => 'No Page Tea', 'Website' => '', 'City' => '', 'Price' => ''], ''],
        ], self::COLUMNS, $request);
    }

    /**
     * Writes a head-to-head run's answers: $byArm arm => case => stored answer (null: the arm answered nothing for it).
     *
     * @param array<string, array<string, ?array<string, mixed>>> $byArm
     */
    public static function run(string $dir, array $byArm): void
    {
        foreach ($byArm as $arm => $cases) {
            @mkdir("$dir/searches/$arm", 0775, true);
            foreach ($cases as $case => $stored) {
                $stored ??= self::stored([], self::COLUMNS, self::REQUEST, $arm);
                file_put_contents("$dir/searches/$arm/$case.json", json_encode($stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            }
        }
    }
}
