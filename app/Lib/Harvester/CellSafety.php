<?php
namespace App\Lib\Harvester;

/**
 * Spreadsheet formula-injection guard for CSV and TSV output. Excel and Sheets run a cell that
 * starts with = + - @ (or TAB / CR) as a formula, and exported cells are scraped from the web.
 * Such a cell gets a leading single quote. A + or - start is left alone when the whole cell is
 * a plain number or phone shape, so +212 522 000 001 and -12.5 stay usable.
 */
final class CellSafety
{
    public static function cell(string $v): string
    {
        if ($v === '') { return $v; }
        $c = $v[0];
        if ($c === '=' || $c === '@' || $c === "\t" || $c === "\r") { return "'" . $v; }
        if (($c === '+' || $c === '-') && !preg_match('/^[+-]?[\d\s().\/-]+$/', $v)) { return "'" . $v; }
        return $v;
    }
}
