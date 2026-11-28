<?php
namespace App\Lib\Harvester\Judge;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Row;

/**
 * Whether a row is about the SUBJECT the request asks for ("tech conference", "paper on
 * solid-state batteries"), as the row judge reads it from the row's own values. A row the judge
 * keeps on target but finds off the subject is never dropped: the judge leaves its verdict on the
 * row (provenance `subject`, stored with the row's source) and the pass end cuts it reversibly
 * with the reason "not what was asked for" (Service\RelevanceCuts), the user's marks winning.
 *
 * Off the subject takes the judge's confidence of at least MIN_CONFIDENCE and a quote that is one
 * of the row's own values, or part of one: the evidence the row itself gives. Anything less is
 * `unsure`: the row is kept and flagged.
 */
final class SubjectCheck
{
    public const CODE = 'off_topic';
    public const REASON = 'not what was asked for';

    /** Least confidence of the judge for an off-subject verdict to cut. */
    public const MIN_CONFIDENCE = 0.8;

    /** The judge's verdict on the row's subject, as noted on the row; null when there is nothing to note (on the subject, or no answer). @return array{class: string, quote: string, reason: string}|null */
    public static function note(Row $row, Verdict $v): ?array
    {
        if ($v->subject !== 'no' && $v->subject !== 'unsure') {
            return null;
        }
        $off = $v->subject === 'no' && $v->subjectConfidence >= self::MIN_CONFIDENCE && self::quoted($v->subjectQuote, $row->data);
        return ['class' => $off ? 'off' : 'unsure', 'quote' => $v->subjectQuote, 'reason' => $v->subjectReason];
    }

    /** The quote is one of the values, or part of one, written alike (case, accents and punctuation aside). @param array<string, mixed> $values */
    private static function quoted(string $quote, array $values): bool
    {
        $q = IdentityTokens::fold($quote);
        if ($q === '') {
            return false;
        }
        foreach ($values as $v) {
            if (is_scalar($v) && str_contains(' ' . IdentityTokens::fold((string) $v) . ' ', ' ' . $q . ' ')) {
                return true;
            }
        }
        return false;
    }
}
