<?php

namespace App\Lib\I18n;

/**
 * Sentences the public pages share, each one whole message in the page's language: the trial (from hosted.json, never a
 * number written into a page) and the beta line before it.
 */
final class PublicCopy
{
    /** "Trial: 30,000 credits for 14 days, no card." @param array{credits: int, days: ?int, card: bool} $trial */
    public static function trial(array $trial): string
    {
        $credits = Formats::number((int) ($trial['credits'] ?? 0));
        $days = $trial['days'] ?? null;
        $card = !empty($trial['card']);
        if ($days === null) {
            return $card ? t('Trial: {credits} credits.', ['credits' => $credits])
                : t('Trial: {credits} credits, no card.', ['credits' => $credits]);
        }
        return $card
            ? t('Trial: {credits} credits for {days, plural, one {# day} other {# days}}.', ['credits' => $credits, 'days' => (int) $days])
            : t('Trial: {credits} credits for {days, plural, one {# day} other {# days}}, no card.', ['credits' => $credits, 'days' => (int) $days]);
    }

    /** The home page's credits heading: "Start with 30,000 credits for 14 days. No card." @param array{credits: int, days: ?int, card: bool} $trial */
    public static function trialHeading(array $trial): string
    {
        $credits = Formats::number((int) ($trial['credits'] ?? 0));
        $days = $trial['days'] ?? null;
        $card = !empty($trial['card']);
        if ($days === null) {
            return $card ? t('Start with {credits} credits.', ['credits' => $credits])
                : t('Start with {credits} credits. No card.', ['credits' => $credits]);
        }
        return $card
            ? t('Start with {credits} credits for {days, plural, one {# day} other {# days}}.', ['credits' => $credits, 'days' => (int) $days])
            : t('Start with {credits} credits for {days, plural, one {# day} other {# days}}. No card.', ['credits' => $credits, 'days' => (int) $days]);
    }

    /** The line before the trial: the beta opens by invite (for a visitor while it does), else that ScourJet is in beta. */
    public static function beta(bool $inviteOnly, bool $signedIn): string
    {
        return $inviteOnly && !$signedIn ? t('The beta opens by invite.') : t('ScourJet is in beta.');
    }
}
