<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * The reasons a user can give with a mark, as codes:
 * - a cut row: `wrong_entity` (a real entry, but not what the search is for), `not_entity` (a
 *   category, a directory or a list page, not an entry), `outside_area`, `duplicate`, `other`;
 * - a kept row: `verified` (the user checked its values), or none;
 * - one cell ("this value is wrong"): `wrong_value`, `wrong_column`, `other_entity` (the value is
 *   another entry's, or the site's own).
 *
 * Marks saved before the codes existed carry only free text: of() maps it to a code by keyword
 * (fromText), else `other`.
 */
final class MarkReason
{
    public const CUT = ['wrong_entity', 'not_entity', 'outside_area', 'duplicate', 'other'];
    public const KEEP = ['verified'];
    public const CELL = ['wrong_value', 'wrong_column', 'other_entity'];

    /** What each code says, as the UI shows it and as a prompt reads it. */
    public const LABELS = [
        'wrong_entity' => 'Not what I asked for',
        'not_entity' => 'Not an entry (a category or directory)',
        'outside_area' => 'Outside the area',
        'duplicate' => 'Duplicate',
        'other' => 'Other',
        'verified' => 'Verified',
        'wrong_value' => 'Wrong value',
        'wrong_column' => 'Wrong column',
        'other_entity' => 'Belongs to another entry',
    ];

    /** The cell reasons that take the value out of its cell (reversibly; the value stays in the row's history). */
    public const REMOVES_VALUE = ['wrong_value'];

    /** Free text => code, first match wins. Generic words only: no trade, place or language of one search. */
    private const KEYWORDS = [
        'duplicate' => '/\b(dup(e|licate|licated)?s?|same as|already (listed|there|have)|twice|repeated)\b/i',
        'not_entity' => '/\b(director(y|ies)|categor(y|ies)|list(ing)? page|aggregator|index|portal|not an? (entry|business|company|place|real)|search results?)\b/i',
        'outside_area' => '/\b(outside|out of (the )?(area|region|zone|range)|wrong (city|town|area|region|country|location|place)|too far|not in (the )?(area|city|region|country))\b/i',
        'wrong_entity' => '/\b(wrong|irrelevant|unrelated|off[- ]?topic|not relevant|not (what|the kind)|not a match|spam)\b/i',
    ];

    private const VERIFIED = '/\b(verified|checked|confirmed|correct|accurate|good|valid)\b/i';

    /** True when $code is a reason for $mark ('cut', 'keep' or 'cell'). */
    public static function valid(string $mark, string $code): bool
    {
        return in_array($code, match ($mark) { 'cut' => self::CUT, 'keep' => self::KEEP, 'cell' => self::CELL, default => [] }, true);
    }

    /**
     * The code a free-text reason stands for. A cut maps by keyword, else `other`; a keep is
     * `verified` when the text says so, else `other` (blank text: no code).
     */
    public static function fromText(string $state, string $text): ?string
    {
        $text = trim($text);
        if ($state === 'kept') {
            return $text === '' ? null : (preg_match(self::VERIFIED, $text) === 1 ? 'verified' : 'other');
        }
        if ($state !== 'cut') {
            return null;
        }
        foreach (self::KEYWORDS as $code => $re) {
            if (preg_match($re, $text) === 1) {
                return $code;
            }
        }
        return 'other';
    }

    /**
     * A row's mark code: the one saved with it, else its free-text reason mapped (a mark saved
     * before codes existed). A cut the engine made (RelevanceCuts) is no user mark: null.
     */
    public static function of(DatasetRow $row): ?string
    {
        if (!in_array($row->reviewState, ['kept', 'cut'], true) || !empty($row->notes['relevance']['cut'])) {
            return null;
        }
        if ($row->reviewCode !== null) {
            return $row->reviewCode;
        }
        $code = self::fromText($row->reviewState, (string) $row->reviewReason);
        return $code ?? ($row->reviewState === 'cut' ? 'other' : null);
    }

    public static function label(string $code): string
    {
        return self::LABELS[$code] ?? $code;
    }
}
