<?php
namespace App\Lib\Harvester\Feedback;

/**
 * Pure, deterministic, no-LLM helper that computes run statistics for the AI critic.
 * Never throws. All computation is local and reproducible.
 */
final class RowAggregates
{
    /**
     * Compute aggregate statistics over a list of harvested rows.
     *
     * @param list<array<string,mixed>> $rows            harvested rows (assoc: name/phone/address/url/…)
     * @param list<string>              $schemaFieldNames field names declared in the job schema
     *
     * @return array{
     *     count:int,
     *     host_histogram:array<string,int>,
     *     field_coverage:array<string,float>,
     *     name_like_host:list<int>,
     *     dup_groups:list<list<int>>,
     *     sample:list<array<string,mixed>>
     * }
     */
    public static function of(array $rows, array $schemaFieldNames): array
    {
        $count = count($rows);

        // ── field_coverage ────────────────────────────────────────────────────
        $fieldCoverage = [];
        foreach ($schemaFieldNames as $field) {
            if ($count === 0) {
                $fieldCoverage[$field] = 0.0;
                continue;
            }
            $nonEmpty = 0;
            foreach ($rows as $row) {
                $val = $row[$field] ?? null;
                if ($val !== null && $val !== '' && $val !== false) {
                    $nonEmpty++;
                }
            }
            $fieldCoverage[$field] = round($nonEmpty / $count, 2);
        }

        // ── host_histogram ────────────────────────────────────────────────────
        $hostHistogram = [];
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if ($url === '') {
                continue;
            }
            $host = (string) parse_url($url, PHP_URL_HOST);
            if ($host === '') {
                continue;
            }
            $hostHistogram[$host] = ($hostHistogram[$host] ?? 0) + 1;
        }

        // ── name_like_host ────────────────────────────────────────────────────
        $nameLikeHost = [];
        foreach ($rows as $idx => $row) {
            $name = strtolower(trim((string) ($row['name'] ?? '')));
            $url  = (string) ($row['url'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }
            $host = strtolower((string) parse_url($url, PHP_URL_HOST));
            if ($host === '') {
                continue;
            }
            // strip leading www.
            $bareHost = preg_replace('/^www\./', '', $host);
            $bareName = preg_replace('/^www\./', '', $name);

            // match if name equals/contains host or host equals/contains name (case-insensitive)
            if (
                $bareName === $bareHost
                || str_contains($bareHost, $bareName)
                || str_contains($bareName, $bareHost)
            ) {
                $nameLikeHost[] = $idx;
            }
        }

        // ── dup_groups ────────────────────────────────────────────────────────
        /** @var array<string,list<int>> $sigMap */
        $sigMap = [];
        foreach ($rows as $idx => $row) {
            $name    = strtolower(trim((string) ($row['name'] ?? '')));
            $address = strtolower(trim((string) ($row['address'] ?? '')));
            $sig     = $name . '|' . $address;
            $sigMap[$sig][] = $idx;
        }
        $dupGroups = [];
        foreach ($sigMap as $group) {
            if (count($group) >= 2) {
                $dupGroups[] = array_values($group);
            }
        }

        // ── sample ────────────────────────────────────────────────────────────
        $maxSample = 30;
        if ($count <= $maxSample) {
            $sample = $rows;
        } else {
            $sample  = [];
            $step    = $count / $maxSample;
            for ($i = 0; $i < $maxSample; $i++) {
                $sample[] = $rows[(int) round($i * $step)];
            }
        }

        return [
            'count'          => $count,
            'host_histogram' => $hostHistogram,
            'field_coverage' => $fieldCoverage,
            'name_like_host' => $nameLikeHost,
            'dup_groups'     => $dupGroups,
            'sample'         => $sample,
        ];
    }
}
