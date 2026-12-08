<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\LocationRelevance;
use App\Lib\Harvester\Entity\Normalizer;
use App\Lib\Harvester\Validators\RelativeDate;
use App\Lib\Harvester\Validators\RequestConditions;
use App\Lib\Harvester\Validators\RequestRanges;

/**
 * What a source's judged sample is checked against beside the kind of row (SourceSamples): the request's own checks, the
 * ones the pass end cuts rows by, in code and for free: a value outside a range the request names (RequestRanges: "in 2027",
 * "over 100,000 subscribers"), a condition it requires that the row's own pages answer against it (parked:
 * condition_columns), and a place outside the search's location (Entity\LocationRelevance, from the rows' own values: no
 * saved page is read). A value the row does not give fails nothing; a row whose requested range is still unknown is not
 * settled, and is the last one a sample takes.
 */
final class SampleChecks
{
    public const RANGE = 'range';
    public const PLACE = 'place';
    public const CONDITIONS = 'conditions';

    /** @var array<string, array<string, mixed>> */
    private readonly array $ranges;
    /** @var array<string, string> */
    private readonly array $types;
    /** @var array<string, array{condition: string, expected: bool}> */
    private readonly array $conditions;
    private readonly string $identity;

    /**
     * @param array<int, mixed> $schema the search's columns
     * @param array<string, mixed> $sources the search's sources (its constraints and its location)
     */
    public function __construct(private readonly string $objective, private readonly array $schema, private readonly array $sources)
    {
        $this->ranges = $schema !== [] ? RequestRanges::of($objective, $schema, array_values(array_filter((array) ($sources['constraints'] ?? []), 'is_array'))) : [];
        $types = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '') { $types[$name] = (string) $type; }
        }
        $this->types = $types;
        $this->conditions = $schema !== [] ? RequestConditions::of($schema) : [];
        $this->identity = (string) (Normalizer::identityFieldName($schema) ?? '');
    }

    private ?bool $active = null;

    /** True when the request names anything a row's own values can fail: a range, a condition, a location (read once). */
    public function active(): bool
    {
        return $this->active ??= $this->ranges !== [] || $this->conditions !== []
            || LocationRelevance::forSearch(LocationRelevance::rowsPlace($this->sources), $this->objective, $this->schema, []) !== null;
    }

    /** True when the row gives a value for each range the request names (a sample can judge it on them). */
    public function settled(DatasetRow $row): bool
    {
        return $this->ranges === [] || RequestRanges::unknown($row->fields, $this->ranges, is_scalar($row->fields[$this->identity] ?? null) ? (string) $row->fields[$this->identity] : '',
            RelativeDate::readTimes($row)) === [];
    }

    /**
     * The rows of $rows that fail one of the request's own checks, each with the check and what shows it ("start_date
     * 2026-12-01", the place's label, the condition), the first check that fails.
     *
     * @param array<string, DatasetRow> $rows by key
     * @return array<string, array{check: string, detail: string}>
     */
    public function failures(array $rows): array
    {
        $place = LocationRelevance::forSearch(LocationRelevance::rowsPlace($this->sources), $this->objective, $this->schema, array_values($rows));
        $out = [];
        foreach ($rows as $key => $row) {
            if (($o = RequestRanges::outside($row->fields, $this->ranges, $this->types, RelativeDate::readTimes($row))) !== null) {
                $out[$key] = ['check' => self::RANGE, 'detail' => $o['field'] . ' ' . $o['value']];
                continue;
            }
            if ($this->conditions !== []) {
                foreach (RequestConditions::standing($row, $this->conditions, $this->schema) as $col => $s) {
                    if ($s['state'] === RequestConditions::UNMET) {
                        $out[$key] = ['check' => self::CONDITIONS, 'detail' => (string) ($this->conditions[$col]['condition'] ?? $col)];
                        continue 2;
                    }
                }
            }
            if ($place !== null && $place->classify($row)['class'] === LocationRelevance::OUT) {
                $out[$key] = ['check' => self::PLACE, 'detail' => $place->label()];
            }
        }
        return $out;
    }
}
