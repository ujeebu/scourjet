<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The parts of a plan the reviewer judges one by one, each "Good" or "Fix": the setup's take (what one row is, the columns,
 * the place and languages) and the plan's (the tools, the sites, the search terms). The score is the share of them accepted
 * unchanged.
 */
final class ReviewParts
{
    public const ONE_ROW = 'one_row';
    public const COLUMNS = 'columns';
    public const PLACE = 'place';
    public const TOOLS = 'tools';
    public const SITES = 'sites';
    public const TERMS = 'terms';

    /** part => its name on the page and in the planner's examples, in the page's order */
    public const LABELS = [
        self::ONE_ROW => 'One row',
        self::COLUMNS => 'Columns',
        self::PLACE => 'Place and languages',
        self::TOOLS => 'Tools',
        self::SITES => 'Sites',
        self::TERMS => 'Search terms',
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    public static function label(string $part): string
    {
        return self::LABELS[$part] ?? $part;
    }
}
