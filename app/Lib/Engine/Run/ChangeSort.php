<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;

/**
 * Sorts a reconsideration's changes in code, never by the model (source-selection 6.3; the 2026-11-18 rule: no strategy
 * applied without approval):
 * - applied, and said in the Log: leaving a family code shows dead (enough settled actions, no row kept; never one the
 *   person named), and new searches like an approved one (its tool, language and place copied), at most reconsider.max_more;
 * - everything else is a suggestion, said in the Log and kept in the run's trace: a new search type, language, place or
 *   site, a column or a criterion, leaving a family code does not show dead or that the person named, and the searches
 *   past the cap. Nothing the model asked is dropped without a word (R5). Each is also typed (Suggestion: searches, a
 *   site, leaving a family, a note) with its expected effect from the run's numbers, for the person to accept or reject
 *   (the parked reconsider_cards: Reconsider stores them as cards; accepted, code applies them from the next round).
 */
final class ChangeSort
{
    /**
     * @param list<mixed> $changes the model's typed changes
     * @return array{added: int, applied: list<string>, suggested: list<string>, suggestions: list<Suggestion>}
     */
    public static function apply(Frontier $frontier, ActionModel $m, array $changes): array
    {
        $added = 0;
        $applied = [];
        $suggested = [];
        $typed = [];
        $maxMore = max(0, (int) Thresholds::get('reconsider.max_more'));
        $k = max(1, (int) Thresholds::get('action.zero_streak'));
        foreach ($changes as $c) {
            if (!is_array($c)) { continue; }
            $type = (string) ($c['type'] ?? '');
            $family = trim((string) ($c['family'] ?? ''));
            $because = mb_substr(trim((string) ($c['why'] ?? '')), 0, 160);
            $stats = $m->families()[$family] ?? null;
            if ($type === 'leave' && $stats !== null) {
                if ($stats->left()) { continue; }   // already left: nothing to do or say
                if ($stats->settled >= $k && $stats->rows === 0 && $m->leave($family, $because !== '' ? $because : 'it kept no row')) {
                    $applied[] = 'leave ' . $family;
                } else {
                    $suggested[] = 'stop ' . $stats->label . ($because !== '' ? ': ' . $because : '');
                    $typed[] = Suggestion::leave($family, $stats->label, $because, self::leaveEffect($stats));
                }
                continue;
            }
            if ($type === 'more' && $stats !== null && !$stats->left() && ($template = self::rootOf($frontier, $family)) !== null) {
                $over = [];
                foreach ((array) ($c['queries'] ?? []) as $q) {
                    $q = trim((string) $q);
                    if ($q === '') { continue; }
                    if ($added >= $maxMore) { $over[] = $q; continue; }
                    if ($frontier->add(new Cursor($template->kind, $q, '', $template->params, Cursor::FROM_EVALUATOR))) {
                        $added++;
                        $applied[] = 'search ' . $q;
                    }
                }
                if ($over !== []) {
                    $suggested[] = 'more ' . $stats->label . ': ' . implode('; ', array_slice($over, 0, 6));
                    // Never a search the run holds already (an accepted card's, one the model repeats).
                    $fresh = array_values(array_filter($over, static fn(string $q): bool => $frontier->get((new Cursor($template->kind, $q, '', $template->params))->id()) === null));
                    if ($fresh !== []) { $typed[] = Suggestion::searches($fresh, $because, self::searchEffect($m, $stats, count($fresh)), $family, familyLabel: $stats->label); }
                }
                continue;
            }
            $what = trim((string) ($c['what'] ?? ''));
            if ($what === '' && in_array($type, ['more', 'searches'], true)) { $what = 'searches ' . implode('; ', array_slice(array_map('strval', (array) ($c['queries'] ?? [])), 0, 6)); }
            if ($what === '' && $type === 'site' && is_string($c['url'] ?? null)) { $what = 'read ' . trim($c['url']); }
            if ($what !== '') { $suggested[] = mb_substr($what, 0, 200); }
            $typed[] = self::fresh($frontier, self::typed($m, $c, $type, $family, $what, $because));
        }
        return ['added' => $added, 'applied' => $applied, 'suggested' => $suggested, 'suggestions' => array_values(array_filter($typed))];
    }

    /**
     * A suggestion of new searches without those the run holds already, in the same search type, language and place (as
     * accepting it would add them: Reconsider::applyAccepted): the iPhone re-canary's second run suggested again the searches
     * of the card the person had accepted, which that run had just added. Null when none is left; any other suggestion as it is.
     */
    private static function fresh(Frontier $frontier, ?Suggestion $s): ?Suggestion
    {
        if ($s === null || $s->kind !== Suggestion::SEARCHES) { return $s; }
        $left = [];
        foreach ((array) ($s->payload['queries'] ?? []) as $q) {
            $c = Reconsider::searchCursors($frontier, ['queries' => [(string) $q]] + $s->payload)[0] ?? null;
            if ($c === null || $frontier->get($c->id()) === null) { $left[] = (string) $q; }
        }
        if ($left === (array) ($s->payload['queries'] ?? [])) { return $s; }
        if ($left === []) { return null; }
        return Suggestion::searches($left, $s->why, $s->effect, is_string($s->payload['family'] ?? null) ? $s->payload['family'] : null,
            (string) ($s->payload['search_type'] ?? 'search'), (string) ($s->payload['lang'] ?? ''), (string) ($s->payload['place'] ?? ''));
    }

    /**
     * A change code does not apply, typed for the person (Suggestion): new searches (of a family the run does not hold, as
     * its key says, or the search type, language and place a suggestion names), a site's address, or words. With cards the
     * model types each one (searches, site, note: Reconsider::CARDS_SYSTEM); an untyped suggestion (suggest) is typed by
     * what it gives: its searches' words, else a site's address, else it is words. A note is only what is none of these.
     *
     * @param array<string, mixed> $c
     */
    private static function typed(ActionModel $m, array $c, string $type, string $family, string $what, string $because): ?Suggestion
    {
        $queries = array_values(array_filter(array_map(static fn($q): string => is_scalar($q) ? trim((string) $q) : '', (array) ($c['queries'] ?? [])), 'strlen'));
        $url = is_string($c['url'] ?? null) ? trim($c['url']) : '';
        if ($queries !== [] && $type === 'more' && preg_match('/^search:([a-z]+)(?::([a-z-]{2,8}))?$/', $family, $f) === 1) {
            return Suggestion::searches($queries, $because, self::searchEffect($m, null, count($queries)), null, $f[1], $f[2] ?? '');
        }
        $searches = static function () use ($m, $c, $queries, $because): ?Suggestion {
            if ($queries === []) { return null; }
            $searchType = strtolower(trim((string) ($c['search_type'] ?? 'search')));
            return Suggestion::searches($queries, $because, self::searchEffect($m, null, count($queries)), null, $searchType === 'web' || $searchType === '' ? 'search' : $searchType,
                (string) ($c['language'] ?? ''), (string) ($c['place'] ?? ''));
        };
        $site = static fn(): ?Suggestion => $url !== '' ? Suggestion::site($url, $because, 'Not read in this run yet.') : null;
        return match ($type) {
            'searches', 'suggest' => $searches() ?? $site() ?? Suggestion::note($what, $because),
            'site' => $site() ?? $searches() ?? Suggestion::note($what, $because),
            default => Suggestion::note($what, $because),
        };
    }

    /**
     * What $n more searches are expected to give: at the rate of $stats' searches so far, else at the run's own cost a search
     * (its search families' credits over the searches they started), else unknown.
     */
    private static function searchEffect(ActionModel $m, ?FamilyStats $stats, int $n): string
    {
        if ($stats !== null && $stats->started > 0 && $stats->cost > 0.0) {
            $rows = (int) round($n * $stats->rows / $stats->started);
            $credits = number_format((int) max(1, round($n * $stats->cost / $stats->started)));
            return $rows > 0 ? 'About ' . number_format($rows) . ' more ' . ($rows === 1 ? 'row' : 'rows') . ' for about ' . $credits . ' credits, at its searches\' rate so far.'
                : 'Its searches so far kept no row: about ' . $credits . ' credits.';
        }
        $cost = 0.0;
        $started = 0;
        foreach ($m->families() as $s) {
            if (($s->type === Family::SEARCH || $s->type === Family::ROWS_SEARCH) && $s->started > 0) { $cost += $s->cost; $started += $s->started; }
        }
        return $started > 0 && $cost > 0.0
            ? 'Not tried in this run: about ' . number_format((int) max(1, round($n * $cost / $started))) . ' credits for ' . $n . ' ' . ($n === 1 ? 'search' : 'searches') . '.'
            : 'Not tried in this run yet.';
    }

    /** What stopping a family saves, said with what it did so far. */
    private static function leaveEffect(FamilyStats $s): string
    {
        return 'Saves the credits of its next steps. So far it kept ' . number_format($s->rows) . ' ' . ($s->rows === 1 ? 'row' : 'rows')
            . ' for ' . number_format((int) round($s->cost)) . ' credits.';
    }

    /** An approved search of the family, whose tool, language and place a new search copies (null: none). */
    public static function rootOf(Frontier $frontier, string $family): ?Cursor
    {
        foreach ($frontier->all() as $c) {
            if ($c->isQuery() && !$c->isLeadFollowUp() && $c->parent === null && Family::of($c)->key === $family) { return $c; }
        }
        return null;
    }
}
