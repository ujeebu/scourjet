<?php
namespace App\Lib\Harvester\Service;

use App\Lib\I18n\Lang;

require_once dirname(__DIR__, 2) . '/I18n/functions.php';

/**
 * The card a new search asks its questions on, before anything is searched (Understanding\Understander): its own words in the
 * request's language, as the questions and their options are (the reading writes those). The words come from the public
 * catalogs (app/Translations, context "question card"); a request in a language they do not hold has the card's words in
 * English, its questions in its own language.
 */
final class QuestionCard
{
    /** The catalogs' context the card's words are kept under. */
    public const CONTEXT = 'question card';

    /**
     * The card's words in $lang (the request's language, Assignment::$language) for $count questions ($change: a change typed
     * after a run asks them, SteerAsk): its title, the line
     * under it, the mark on each question's best guess, the "Other" box's label and placeholder, the two buttons and what
     * they say while the answers are sent, and the language they are in.
     *
     * @return array{lang: string, title: string, hint: string, best: string, other: string, own: string, send: string, guesses: string, busy: string}
     */
    public static function words(string $lang, int $count, bool $change = false): array
    {
        $was = Lang::current();
        Lang::set(in_array($lang, Lang::LOCALES, true) ? $lang : Lang::SOURCE);
        try {
            return [
                'lang' => Lang::current() === Lang::PSEUDO ? Lang::SOURCE : Lang::current(),
                // A change typed after a run asks on the same card (SteerAsk): nothing changes until the person answers.
                'title' => $change ? \t('Before I change the search', [], self::CONTEXT) : \t('Before we start', [], self::CONTEXT),
                'hint' => $change
                    ? \t('{count, plural, one {One question} =2 {Two questions} =3 {Three questions} other {# questions}} first. Nothing changes until you answer.', ['count' => max(1, $count)], self::CONTEXT)
                    : \t('{count, plural, one {One question} =2 {Two questions} =3 {Three questions} other {# questions}} first. Nothing is searched until you answer.', ['count' => max(1, $count)], self::CONTEXT),
                'best' => \t('Best guess', [], self::CONTEXT),
                'other' => \t('Other', [], self::CONTEXT),
                'own' => \t('In your own words', [], self::CONTEXT),
                'send' => \t('Continue', [], self::CONTEXT),
                'guesses' => \t('Use your best guesses', [], self::CONTEXT),
                'busy' => $change ? \t('Reading…', [], self::CONTEXT) : \t('Planning…', [], self::CONTEXT),
            ];
        } finally {
            Lang::set($was === Lang::PSEUDO ? Lang::SOURCE : $was);
        }
    }
}
