<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\RowPages;
use App\Lib\Harvester\Entity\Normalizer;

/**
 * How much of the request a row fills: its wanted columns that hold a value that counts (filled, and not only ever seen
 * flagged unverified: RowPages::isVerified), over its wanted columns. The wanted columns are the columns the table shows:
 * the search's named columns less those the person hid, whatever their role (the workbook's "complete" counts the same
 * ones; the planner marks a requested website column meta, and the person asked for it). The identity column counts
 * like any other. A source is scored by the sum over the rows it kept (its useful rows), so a list of bare names is
 * worth less than the same number of rows that fill the request.
 */
final class RowValue
{
    /** @param list<string> $wanted */
    private function __construct(private readonly array $wanted) {}

    /**
     * @param array<int, mixed> $schema the search's columns
     * @param list<string> $hidden the columns the person hid (output.hidden_columns)
     */
    public static function of(array $schema, array $hidden = []): self
    {
        $hide = array_flip(array_map('strval', $hidden));
        $wanted = [];
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            if ($name === '' || isset($hide[$name])) { continue; }
            $wanted[] = $name;
        }
        return new self(array_values(array_unique($wanted)));
    }

    /** @return list<string> */
    public function wanted(): array
    {
        return $this->wanted;
    }

    /** The share of the wanted columns the row fills (a search that wants none: every row counts whole). */
    public function fill(DatasetRow $row): float
    {
        if ($this->wanted === []) { return 1.0; }
        $n = 0;
        foreach ($this->wanted as $c) { $n += RowPages::isVerified($row, $c) ? 1 : 0; }
        return $n / count($this->wanted);
    }

    /** @param iterable<DatasetRow> $rows the useful rows among them: each counted by the share it fills */
    public function sum(iterable $rows): float
    {
        $v = 0.0;
        foreach ($rows as $r) { $v += $this->fill($r); }
        return $v;
    }

    /** What $rows kept rows are worth when none of them was read: each counts action.default_fill. */
    public static function unread(float $rows): float
    {
        return $rows * (float) Thresholds::get('action.default_fill');
    }
}
