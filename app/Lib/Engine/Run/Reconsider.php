<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

use App\Lib\Engine\Log\PassRecorder;
use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Steering\SteeringProfile;

/**
 * The reconsideration between batches (source-selection 6.3 to 6.5, the operator's steps 3 and 4): the approved plan,
 * what each family of sources cost and kept, a sample of the rows and what the person said since go back to the deciding
 * model, which returns typed changes. Code sorts them, never the model (ChangeSort): leaving a family code shows dead and
 * more searches like an approved one are applied and said in the Log; anything else is a suggestion, said and kept in the
 * run's trace, never applied (the 2026-11-18 rule: no strategy without approval).
 * It runs on a trigger only (the person wrote since the last review, this pass or between passes; a family was left;
 * spend crossed a quarter of the pass's credits; nothing left to run), within a cap per pass: reconsider.cap_share of the
 * pass's AI cap (each pass is approved and capped on its own), at least one call's expected cost.
 *
 * With a suggestion box (the parked reconsider_cards: Suggestions), the suggestions are typed (Suggestion: searches with
 * their search type, language and place, a site's address, a family to leave, words) and kept as cards the person accepts
 * or rejects; an accepted one is taken at the start of the next round, of this run or the next (beforeRound), and applied
 * in code, said in the Log. Without one, its system prompt, its schema and every line are as before. With cards or without,
 * each family's figures are rounded (FIGURES), so an exact replay that meters a few credits differently asks the same prompt.
 */
final class Reconsider implements Reconsideration
{
    public const PURPOSE = 'reconsider';

    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'changes' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => ['leave', 'more', 'suggest']],
                    'family' => ['type' => 'string'],
                    'queries' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'what' => ['type' => 'string'],
                    'why' => ['type' => 'string'],
                ],
                'required' => ['type', 'why'],
            ]],
        ],
        'required' => ['changes'],
    ];

    private const SYSTEM = <<<'TXT'
You review a list-building search between two batches of its work. You get its approved plan, what each family of sources (a search type in a language, a site's own search, one site's pages) cost and kept so far, a sample of the rows it kept, and what the person said.

Return the changes that would add verified rows for fewer credits, each typed:
- leave: stop a family that has stopped paying (name it exactly as listed);
- more: new searches like one family's (name the family; give the new words; the same tool, language and place are kept);
- suggest: anything else (a new search type, language, place or site, a column, a criterion), in a short sentence for the person; it is shown, never applied.
Follow what the person said. Return no change when the plan is working.
TXT;

    /**
     * A reconsideration with cards is told this instead of SYSTEM: each suggestion is typed (new searches, a site, or a note
     * for anything else), so accepting it applies it; on the iPhone canary of 2026-11-24 every untyped suggestion of new
     * searches came back as words, which no one can accept. Its figures are rounded (messages()), so a replay that spent a
     * few credits more is asked the same.
     */
    private const CARDS_SYSTEM = <<<'TXT'
You review a list-building search between two batches of its work. You get its approved plan, what each family of sources (a search type in a language, a site's own search, one site's pages) read, cost and kept so far, a sample of the rows it kept, and what the person said.

Return the changes that would add verified rows for fewer credits, each typed:
- leave: stop a family that has stopped paying (name it exactly as listed, in family);
- more: new searches like one family's (name the family; give the new words in queries; the same tool, language and place are kept);
- searches: new searches of a search type, language or place the plan does not have: their words in queries (each one search, as typed in a search box), their search_type (web, maps, news or jobs), and their language and place when they differ from the plan's;
- site: a site to read: the address of its page that lists the rows, in url;
- note: only what is none of these (a column, a criterion), in a short sentence for the person.
A suggestion is shown to the person, who may accept it; then it is applied as you typed it, so new searches or a site to read are never a note. Keep what in one short sentence, and why in one.
Follow what the person said. Return no change when the plan is working.
TXT;

    /** The change types with cards (CARDS_SYSTEM): a suggestion typed as searches, a site or a note, never untyped. */
    private const CARDS_TYPES = ['leave', 'more', 'searches', 'site', 'note'];

    /** The typed parts of a suggestion with cards (CARDS_SYSTEM). */
    private const CARDS_FIELDS = [
        'search_type' => ['type' => 'string', 'enum' => ['web', 'maps', 'news', 'jobs']],
        'language' => ['type' => 'string'],
        'place' => ['type' => 'string'],
        'url' => ['type' => 'string'],
    ];

    private float $spent = 0.0;
    private int $calls = 0;
    private int $leftSeen = 0;
    private int $quarterSeen = 0;
    private string $steeringSeen;
    /** @var list<array<string, mixed>> */
    private array $log = [];

    /**
     * @param \Closure(): SteeringProfile $steering the search's steering now (the person's notes and rules)
     * @param \Closure(): list<array<string, mixed>> $rows the search's stored rows (a sample is sent)
     * @param array<string, mixed> $planBody the approved plan
     * @param ?string $seenBefore the fingerprint of the steering the last review of the search saw (null: none yet, so
     *        what the person wrote before the first pass counts as seen: the plan was made with it)
     */
    public function __construct(
        private readonly Llm $llm,
        private readonly string $model,
        private readonly array $planBody,
        private readonly string $request,
        private readonly \Closure $steering,
        private readonly \Closure $rows,
        private readonly float $aiCapUsd,
        private readonly int $creditCap,
        ?string $seenBefore = null,
        /** The pass's planning log (null: off): each reconsideration, what it proposed, what was applied, its cost. */
        private readonly ?PassRecorder $record = null,
        /** Where its suggestions wait for the person, and the accepted ones come back (null: said in the Log only, as before). */
        private readonly ?SuggestionBox $box = null,
    ) {
        $this->steeringSeen = $seenBefore ?? self::fingerprint(self::steeringText(($this->steering)()));
    }

    /**
     * How each family's figures are given (messages()): what it read, and what it cost on the 1-2-5 scale, so a replay that
     * metered a few credits more or less asks the same prompt. With cards since 7f7843e7, without them since 2026-11-24 (the
     * conferences re-canary's own replay metered 290 credits where the run metered 300: its reconsideration missed). Part of
     * the prompt's version.
     */
    private const FIGURES = 'family: steps, pages, credits on the 1-2-5 scale, rows kept, share of the wanted columns';

    /**
     * A short hash of the reconsideration's prompt (its system prompt and how its figures are given) and answer schema, as the
     * planning log names its version: with cards ($cards, else the switch) or without.
     */
    public static function promptVersion(?bool $cards = null): string
    {
        $cards ??= Suggestions::on();
        return substr(sha1(self::system($cards) . json_encode(self::schema($cards)) . self::FIGURES), 0, 12);
    }

    /** The system prompt: SYSTEM, with cards CARDS_SYSTEM. */
    private static function system(bool $cards): string
    {
        return $cards ? self::CARDS_SYSTEM : self::SYSTEM;
    }

    /** @return array<string, mixed> the answer's schema: SCHEMA, with cards its typed suggestions and their parts */
    private static function schema(bool $cards): array
    {
        $schema = self::SCHEMA;
        if ($cards) {
            $schema['properties']['changes']['items']['properties']['type']['enum'] = self::CARDS_TYPES;
            $schema['properties']['changes']['items']['properties'] += self::CARDS_FIELDS;
        }
        return $schema;
    }

    public function between(LoopParts $p, ActionModel $m, string $trigger): int
    {
        $why = $this->trigger($p, $m, $trigger);
        if ($why === null) { return 0; }
        $expected = (float) Thresholds::get('reconsider.call_usd');
        $cap = max($expected, (float) Thresholds::get('reconsider.cap_share') * $this->aiCapUsd);
        if ($this->spent + $expected > $cap) {
            $this->log[] = ['trigger' => $why, 'skipped' => 'cap'];
            $this->record?->reconsider(['trigger' => $why, 'skipped' => 'cap', 'calls' => 0, 'cost_usd' => 0.0]);
            return 0;
        }
        $before = ($p->aiUsd)();
        $usd = 0.0;
        try {
            \App\Lib\Harvester\Campaign\StepStarted::say('Rethinking where to look next');   // the AI weighs the sources so far
            $answer = $this->llm->extract(self::schema($this->box !== null), $this->messages($p, $m), self::callOptions($this->model));
        } catch (\Throwable $e) {
            $this->log[] = ['trigger' => $why, 'error' => $e::class];
            $usd = max(0.0, ($p->aiUsd)() - $before);
            $this->record?->reconsider(['trigger' => $why, 'error_type' => \App\Lib\Engine\Log\PlanningEvents::errorType($e), 'calls' => 1, 'cost_usd' => round($usd, 6)]);
            return 0;
        } finally {
            $this->calls++;
            $usd = max(0.0, ($p->aiUsd)() - $before);
            $this->spent += $usd;
        }
        return $this->apply($p, $m, (array) ($answer['changes'] ?? []), $why, $usd);
    }

    /**
     * What a reconsideration is asked with: the deciding model, no sampling, and an output room of its own
     * (reconsider.max_output_tokens), so its worst cost is a real one; an answer cut there changes nothing.
     * @return array{model: string, temperature: float, max_tokens: int}
     */
    public static function callOptions(string $model): array
    {
        return ['model' => $model, 'temperature' => 0.0, 'max_tokens' => max(1, (int) Thresholds::get('reconsider.max_output_tokens'))];
    }

    public function trace(): array
    {
        return ['calls' => $this->calls, 'usd' => round($this->spent, 4), 'log' => $this->log, 'steering_seen' => $this->steeringSeen];
    }

    /** Why it runs now, or null: it does not. */
    private function trigger(LoopParts $p, ActionModel $m, string $trigger): ?string
    {
        if ($trigger === self::NOTHING_LEFT) { return 'nothing_left'; }
        $steering = self::fingerprint(self::steeringText(($this->steering)()));
        if ($steering !== $this->steeringSeen) {
            $this->steeringSeen = $steering;
            return 'steered';
        }
        $left = count(array_filter($m->families(), static fn(FamilyStats $s): bool => $s->left()));
        if ($left > $this->leftSeen) {
            $this->leftSeen = $left;
            return 'source_left';
        }
        if ($this->creditCap > 0) {
            $quarter = (int) floor(4 * $p->meter->total() / $this->creditCap);
            if ($quarter > $this->quarterSeen && $quarter < 4) {
                $this->quarterSeen = $quarter;
                return 'spend_quarter';
            }
        }
        return null;
    }

    /** @return list<array{role: string, content: string}> */
    private function messages(LoopParts $p, ActionModel $m): array
    {
        $plan = [];
        foreach ((array) ($this->planBody['v2']['actions'] ?? []) as $a) {
            if (!is_array($a)) { continue; }
            $plan[] = '- ' . (string) ($a['tool'] ?? '') . ': ' . (string) ($a['query'] ?? $a['url'] ?? $a['site'] ?? '');
        }
        // What the plan holds beyond its ranked actions: a v1 plan's searches, and what the person added in Setup.
        $listed = implode("\n", $plan);
        foreach ([...(array) ($this->planBody['queries'] ?? []), ...(array) ($this->planBody['seeds'] ?? [])] as $q) {
            if (is_string($q) && $q !== '' && !str_contains($listed, $q)) { $plan[] = '- ' . (preg_match('#^https?://#i', $q) ? 'read_listing' : 'web_search') . ': ' . $q; }
        }
        $fams = [];
        foreach ($m->families() as $s) {
            if ($s->steps === 0) { continue; }
            // Its rows' worth beside them: a family of bare names keeps rows that fill little of the request. What it read (its
            // pages) and what it cost rounded (FIGURES), so the prompt is the same in a replay that spent a few credits more or
            // less (one more link resolution, an AI call asked again): an exact replay then answers it.
            $fams[] = sprintf('- %s: %d steps, %d pages, %s, %d rows kept%s%s', $s->key, $s->steps, $s->pages, self::aboutCredits($s->cost), $s->rows,
                $s->rows > 0 ? sprintf(' filling %d%% of the wanted columns', (int) round(100 * $s->value / $s->rows)) : '', $s->left() ? ', left' : '');
        }
        $sample = [];
        foreach (array_slice(array_reverse(($this->rows)()), 0, (int) Thresholds::get('reconsider.sample_rows')) as $r) {
            $sample[] = '- ' . mb_substr((string) json_encode($r, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300);
        }
        $steering = self::steeringText(($this->steering)());
        $user = implode("\n", [
            'REQUEST: ' . $this->request,
            'APPROVED PLAN:', ...array_slice($plan, 0, 40),
            'FAMILIES SO FAR (credits rounded, AI included at the person\'s price):',
            ...($fams !== [] ? $fams : ['- none yet']),
            'ROWS KEPT: ' . $p->tally->total() . '; SAMPLE:', ...($sample !== [] ? $sample : ['- none yet']),
            'WHAT THE PERSON SAID: ' . ($steering !== '' ? $steering : 'nothing'),
        ]);
        return [['role' => 'system', 'content' => self::system($this->box !== null)], ['role' => 'user', 'content' => $user]];
    }

    /** The model's changes, sorted and applied (ChangeSort); what the Log says. @param list<mixed> $changes */
    private function apply(LoopParts $p, ActionModel $m, array $changes, string $why, float $usd = 0.0): int
    {
        $done = ChangeSort::apply($p->frontier, $m, $changes);
        // With cards: the suggestions wait for the person's answer (stored once each); the Log names the new ones.
        $cards = null;
        if ($this->box !== null) {
            try {
                $cards = $this->box->propose($done['suggestions']);
            } catch (\Throwable $e) {
                error_log('SJ reconsider: the suggestions were not stored as cards (' . $e::class . ': ' . $e->getMessage() . ')');
            }
        }
        try {
            $this->record?->reconsider(self::recorded($changes, $done, $why, $usd) + ($cards !== null ? ['suggested_cards' => count($cards)] : []));
        } catch (\Throwable $e) {
            $this->record?->log()->failed($e);   // the log never fails the pass
        }
        foreach ($m->drainNotices() as $line) { $p->events->notice($line); }
        if ($done['added'] > 0) {
            $p->events->notice('Reconsidered the plan: ' . $done['added'] . ' more ' . ($done['added'] === 1 ? 'search' : 'searches') . ' like approved ones');
            $p->stepper->save();
        }
        if ($cards !== null) {
            foreach ($cards as $c) { $p->events->notice('Suggested for your answer: ' . (string) $c['label']); }
        } else {
            foreach ($done['suggested'] as $line) { $p->events->notice('Suggested, not applied: ' . $line); }
        }
        $this->log[] = ['trigger' => $why, 'applied' => $done['applied'], 'suggested' => $done['suggested']] + ($cards !== null ? ['cards' => array_column($cards, 'id')] : []);
        return $done['added'];
    }

    /**
     * At the start of a round (the first one of a run too): the suggestions the person accepted since, taken from the box
     * and applied in code: searches added (a family's tool, language and place copied, or the ones the suggestion names), a
     * site's page added as a listing, a family left (the person's word: one they named too). Each said in the Log. With no
     * box (the switch off), nothing.
     *
     * @return int the actions it added to the frontier
     */
    public function beforeRound(LoopParts $p, ActionModel $m, int $round): int
    {
        if ($this->box === null) { return 0; }
        try {
            $taken = $this->box->takeAccepted($round);
        } catch (\Throwable $e) {
            error_log('SJ reconsider: the accepted suggestions were not read (' . $e::class . ': ' . $e->getMessage() . ')');
            return 0;
        }
        if ($taken === []) { return 0; }
        $added = 0;
        $applied = [];
        foreach ($taken as $s) {
            $label = (string) ($s['label'] ?? '');
            $n = self::applyAccepted($p->frontier, $m, $s);
            if ($n === null) {
                $p->events->notice('Accepted, but nothing left to change in this run: ' . $label);
                continue;
            }
            $added += $n;
            $applied[] = $label;
            // Its place too, when it names one (a card's label says its search type and language, not its place).
            $place = is_string($s['place'] ?? null) ? trim($s['place']) : '';
            $p->events->notice('Applied the change you accepted: ' . $label . ($place !== '' ? ' (in ' . $place . ')' : ''));
        }
        if ($added > 0) { $p->stepper->save(); }
        $this->log[] = ['trigger' => 'accepted', 'round' => $round, 'applied' => $applied];
        try {
            $this->record?->reconsider(['trigger' => 'accepted', 'calls' => 0, 'cost_usd' => 0.0, 'applied_accepted' => count($applied), 'applied_added' => $added]);
        } catch (\Throwable $e) {
            $this->record?->log()->failed($e);
        }
        return $added;
    }

    /**
     * An accepted suggestion (Suggestions' stored form), applied: the actions it added (0 for a family left), or null when it
     * changed nothing (its searches all in the frontier already, its family left already).
     *
     * @param array<string, mixed> $s
     */
    public static function applyAccepted(Frontier $frontier, ActionModel $m, array $s): ?int
    {
        switch ((string) ($s['kind'] ?? '')) {
            case Suggestion::SEARCHES:
                $n = 0;
                foreach (self::searchCursors($frontier, $s) as $c) {
                    if ($frontier->add($c)) { $n++; }
                }
                return $n > 0 ? $n : null;
            case Suggestion::SITE:
                $url = trim((string) ($s['url'] ?? ''));
                return $url !== '' && $frontier->add(Cursor::forInput(new DiscoveryInput('url', $url), [], Cursor::FROM_EVALUATOR)) ? 1 : null;
            case Suggestion::LEAVE:
                return $m->leaveForPerson((string) ($s['family'] ?? ''), (string) ($s['family_label'] ?? '')) ? 0 : null;
        }
        return null;
    }

    /**
     * The searches a suggestion of new searches adds when accepted (its stored form, $s), not added: as a family's (its root's
     * tool, language and place copied, when this run holds it), else of its own search type, language and place (a family's
     * that this run no longer holds, read from its key).
     *
     * @param array<string, mixed> $s
     * @return list<Cursor>
     */
    public static function searchCursors(Frontier $frontier, array $s): array
    {
        $family = is_string($s['family'] ?? null) ? $s['family'] : null;
        $template = $family !== null ? ChangeSort::rootOf($frontier, $family) : null;
        $params = [];
        if ($template === null) {
            $type = (string) ($s['search_type'] ?? '');
            $lang = (string) ($s['lang'] ?? '');
            if ($family !== null && preg_match('/^search:([a-z]+)(?::([a-z-]{2,8}))?$/', $family, $f) === 1) { [$type, $lang] = [$f[1], $f[2] ?? '']; }
            $params = array_filter(['search_type' => $type !== '' && $type !== 'search' ? $type : null, 'lang' => $lang !== '' ? $lang : null,
                'location' => is_string($s['place'] ?? null) && trim($s['place']) !== '' ? trim($s['place']) : null], static fn($v): bool => $v !== null);
        }
        $out = [];
        foreach ((array) ($s['queries'] ?? []) as $q) {
            $q = trim((string) $q);
            if ($q === '') { continue; }
            $out[] = $template !== null ? new Cursor($template->kind, $q, '', $template->params, Cursor::FROM_EVALUATOR)
                : Cursor::forInput(new DiscoveryInput('query', $q, $params), [], Cursor::FROM_EVALUATOR);
        }
        return $out;
    }

    /**
     * A reconsideration as the planning log keeps it: each change the model proposed (its type, family, how many searches,
     * and its words), what code applied (families left, searches added) and suggested, and the call's cost.
     *
     * @param list<mixed> $changes
     * @param array{added: int, applied: list<string>, suggested: list<string>} $done
     * @return array<string, mixed>
     */
    private static function recorded(array $changes, array $done, string $why, float $usd): array
    {
        $proposed = [];
        foreach ($changes as $c) {
            if (!is_array($c)) { continue; }
            $queries = array_values(array_map('strval', array_filter((array) ($c['queries'] ?? []), 'is_scalar')));
            $proposed[] = ['change_type' => (string) ($c['type'] ?? ''), 'family' => (string) ($c['family'] ?? ''), 'queries_count' => count($queries),
                'queries' => $queries, 'what' => (string) ($c['what'] ?? ''), 'why' => (string) ($c['why'] ?? '')];
        }
        $left = count(array_filter($done['applied'], static fn(string $a): bool => str_starts_with($a, 'leave ')));
        return ['trigger' => $why, 'calls' => 1, 'cost_usd' => round($usd, 6), 'changes' => $proposed, 'applied_left' => $left,
            'applied_added' => $done['added'], 'applied' => $done['applied'], 'suggested_count' => count($done['suggested']), 'suggested' => $done['suggested']];
    }

    /**
     * Credits on the 1-2-5 scale ("about 100 credits" for 70 to 140, "about 20 credits" for 14 to 31): enough to weigh one
     * family's cost against another's, and the same for a cost a few credits off (each step's credits are one family's, its
     * AI at the person's price included).
     */
    public static function aboutCredits(float $credits): string
    {
        if ($credits < 0.5) { return 'no credits'; }
        $best = 1.0;
        for ($e = 10 ** (int) floor(log10($credits)), $i = 0; $i < 2; $i++, $e *= 10) {
            foreach ([1, 2, 5] as $m) {
                if (abs(log($credits) - log($m * $e)) < abs(log($credits) - log($best))) { $best = (float) ($m * $e); }
            }
        }
        $n = (int) round($best);
        return 'about ' . number_format($n) . ' ' . ($n === 1 ? 'credit' : 'credits');
    }

    /** The fingerprint of the person's steering text, as a pass hands it to the next. */
    public static function fingerprint(string $steering): string
    {
        return md5(trim($steering));
    }

    private static function steeringText(SteeringProfile $s): string
    {
        return trim(implode("\n", array_values(array_filter([trim($s->guidance), ...array_map('strval', $s->notes)], 'strlen'))));
    }
}
