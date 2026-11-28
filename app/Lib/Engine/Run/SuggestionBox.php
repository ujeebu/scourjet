<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * Where one pass's reconsideration puts the suggestions it cannot apply, for the person to answer (Suggestions: cards in
 * the command center, the parked reconsider_cards), and takes back the ones the person accepted, at the start of a round.
 */
interface SuggestionBox
{
    /**
     * @param list<Suggestion> $suggestions
     * @return list<array<string, mixed>> the ones stored now (one stored before, in any state, is not stored again)
     */
    public function propose(array $suggestions): array;

    /** @return list<array<string, mixed>> the accepted ones not applied yet, now marked applied in this round */
    public function takeAccepted(int $round): array;
}
