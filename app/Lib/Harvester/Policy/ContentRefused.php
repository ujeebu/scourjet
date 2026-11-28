<?php
namespace App\Lib\Harvester\Policy;

/**
 * A person's text the content check refused: nothing was saved or planned. $surface is where it came
 * from (ContentCheck); $reason is for the log and the operator, never shown as it is. $verdict is the
 * check's (ContentPolicy): its category names the refusal in copy (RefusalCopy), its request id is the
 * one a review request names. A test's refusal may carry none.
 */
final class ContentRefused extends \RuntimeException
{
    /** $reason of a text longer than the check reads (max_chars): refused before any AI, never logged as a decision. */
    public const TOO_LONG = 'too_long';

    /** @param int $limit for a text too long (TOO_LONG): the most characters its surface takes, which the message names */
    public function __construct(public readonly string $surface, public readonly string $reason = '', public readonly ?Verdict $verdict = null,
        public readonly int $limit = 0)
    {
        parent::__construct('Refused by the content check (' . $surface . ')');
    }

    /** True when the text was refused for its length alone (RefusalCopy says so plainly, with no policy category). */
    public function tooLong(): bool { return $this->reason === self::TOO_LONG && $this->verdict === null; }

    /** The usage policy's category the text was refused for ('' when not known). */
    public function category(): string { return $this->verdict?->category ?? ''; }

    /** The check's id ('' when not known). */
    public function requestId(): string { return $this->verdict?->requestId ?? ''; }
}
