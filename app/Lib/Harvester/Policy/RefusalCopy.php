<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Account\Edition;

/**
 * What a person reads when the content check refuses or cannot decide (spec 4.5). A refusal names its
 * category in the usage policy's words, never a rule or a score, so the check can't be tuned against.
 * Plain words, sentence case, no dashes, no exclamation marks (ContentPolicyCopyTest). Hosted, a
 * refusal ends by offering a review (PolicyReviews); self-hosted, the person runs the install and there
 * is no one to ask.
 */
final class RefusalCopy
{
    /** The check could not decide: nothing was saved (hosted: the same words as a search that cannot start). */
    public const UNAVAILABLE = 'Searches are not available right now. We have been told.';
    public const UNAVAILABLE_SELF_HOSTED = 'The content check did not answer, so nothing was saved. Try again in a minute.';

    /**
     * A text longer than its surface takes: said plainly, naming that surface's own limit (Home's request: 2,000), else the
     * most the check reads (max_chars), with no policy link (review N4).
     */
    public static function tooLong(int $limit = 0): string
    {
        $limit = $limit > 0 ? $limit : (int) PolicyRules::load()->setting('max_chars', 12000);
        return 'This is too long. Keep it under ' . number_format($limit) . ' characters. Nothing was saved.';
    }

    /** The words of the review offer, and of the two links shown with a refusal. */
    public const ASK_REVIEW = 'If you think we got this wrong, ask for a review.';
    public const READ_POLICY_LINK = 'Read the usage policy';
    public const ASK_REVIEW_LINK = 'Ask for a review';

    /** "It asks for sexual content, which the usage policy doesn't allow." ('' category: the policy as a whole). */
    public static function reason(string $category): string
    {
        $words = UsagePolicy::words($category);
        return $words !== '' ? 'It asks for ' . $words . ", which the usage policy doesn't allow." : "The usage policy doesn't allow it.";
    }

    /** Home, Setup, a plan edit and the Steer box: the search can't run as asked, why, and (hosted) the review offer. */
    public static function refused(string $category): string
    {
        return "ScourJet can't run this search. " . self::reason($category) . (self::reviewable() ? ' ' . self::ASK_REVIEW : '');
    }

    /** The side panel's answer (P2): "I can't help with that. It asks for ...". */
    public static function panel(string $category): string
    {
        return "I can't help with that. " . self::reason($category);
    }

    /** The check could not decide, in this edition's words. */
    public static function unavailable(): string
    {
        return Edition::isHosted() ? self::UNAVAILABLE : self::UNAVAILABLE_SELF_HOSTED;
    }

    /** True where a refusal can be reviewed by a person (hosted). */
    public static function reviewable(): bool
    {
        return Edition::isHosted();
    }

    /** The review request page for check $requestId. */
    public static function reviewUrl(string $requestId): string
    {
        return '/policy/review?request=' . rawurlencode($requestId);
    }

    /**
     * A refusal as HTML for a field's error or the Steer box's message: the sentence, then the policy's link and (hosted, with
     * a request id) the review link. $class: the message's classes.
     */
    public static function html(ContentRefused $e, string $class = 'msg err field'): string
    {
        $h = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
        if ($e->tooLong()) { return '<p class="' . $h($class) . '" role="alert">' . $h(self::tooLong($e->limit)) . '</p>'; }
        $links = '<a href="/policy" target="_blank" rel="noopener">' . self::READ_POLICY_LINK . '</a>';
        if (self::reviewable() && $e->requestId() !== '') {
            $links .= ' <a href="' . $h(self::reviewUrl($e->requestId())) . '" target="_blank" rel="noopener">' . self::ASK_REVIEW_LINK . '</a>';
        }
        return '<p class="' . $h($class) . ' refused" role="alert"><span>' . $h(self::refused($e->category())) . '</span> <span class="links">' . $links . '</span></p>';
    }

    /**
     * Any reason a person's text was not taken, as the message shown where it was typed ($class's classes): the usage policy's
     * refusal (html), a check that could not decide, or the AI's funds or budgets refused before the check (their own words).
     */
    public static function htmlOf(\Throwable $e, string $class = 'msg err field'): string
    {
        return match (true) {
            $e instanceof ContentRefused => self::html($e, $class),
            $e instanceof \App\Lib\Harvester\Service\AiActionRefused => '<p class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" role="alert">' . $e->html() . '</p>',
            default => self::unavailableHtml($class),
        };
    }

    /** The one-line message ($class's classes) for a check that could not decide. */
    public static function unavailableHtml(string $class = 'msg err field'): string
    {
        return '<p class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" role="alert">' . htmlspecialchars(self::unavailable(), ENT_QUOTES, 'UTF-8') . '</p>';
    }
}
