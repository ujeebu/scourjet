<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\LlmMeter;

/**
 * Understand the assignment first (the understand_first feature, Strictness::feature): before a search is drafted, read the
 * request (AssignmentReader, AI only) and ask the person before anything is searched, looked up or spent (the operator,
 * 2026-11-29: "We need a couple of questions to get the ask right before spending one second looking for stuff"). The
 * reading (Assignment) says what one row is, what makes it in scope, the choices it made where the request leaves them open
 * (its assumptions), and the questions the search waits on: its own when it is unsure, then its open assumptions, highest
 * stakes first (assumptions()), at most three in all; a name it does not know is one of them ("What is X?"). It asks none
 * only when the request leaves nothing to guess, and says why (Assignment::$clear).
 *
 * The names it needs looked up wait for the answers (Assignment::$lookupAfter): once the person answered (or chose "Use your
 * best guesses"), each name the answers left unclear is looked up (NameLookup: one web search, and one read of its own site
 * when the top result is it), and the request read again with what was found and the person's choices. A reading that asks
 * nothing looks its names up at once: nothing waits on an answer.
 *
 * Cost: one AI call before the questions, no credits. After the answers: none when they settle everything; one AI call when a
 * name is looked up (and per name, at most two, one search and at most one page read), when the reading's own question was
 * answered, or when an answer changes what a named thing is (Assignment::renamed); a choice changed on the plan card later
 * costs none (the reading is settled: planned with as it is). Lookups are skipped when the search's credit room is below what
 * they may cost.
 */
final class Understander
{
    /** Most names looked up for one search. */
    public const MAX_LOOKUPS = 2;
    /** What one lookup may cost at most (a web search and a page read), in credits: the room a search needs to run one. */
    public const LOOKUP_CREDITS = 40;

    /** @param ?\Closure(string $workspaceId): ?NameLookup $lookupFor the lookup for a search's workspace (its account's key), null when none can run */
    public function __construct(
        private readonly AssignmentReader $reader,
        private readonly ?\Closure $lookupFor = null,
        private readonly ?LlmMeter $meter = null,
    ) {}

    /**
     * @param ?Assignment $prior the reading the search asked its questions with (its facts kept), and the person's answers
     * @param array{workspace?:string, credit_room?:float, location?:string, lang?:string} $context
     */
    public function understand(string $request, ?Assignment $prior = null, array $context = []): ?Assignment
    {
        // What the readings cost: the meter's when one is given, else what the calls reported (SpendProbe), never an estimate.
        $probe = \App\Lib\Harvester\Llm\SpendProbe::start();
        try {
            return $this->read($request, $prior, $context, $this->meter !== null ? $this->meter->usdSpent() : null, $probe);
        } finally {
            $probe->stop();
        }
    }

    /** understand(), with what was spent before ($usd0: the meter's; null: none, the probe counts). */
    private function read(string $request, ?Assignment $prior, array $context, ?float $usd0, \App\Lib\Harvester\Llm\SpendProbe $probe): ?Assignment
    {
        $spent = fn(): float => $usd0 !== null && $this->meter !== null ? $this->meter->usdSpent() - $usd0 : $probe->usd();
        if ($prior !== null && ($prior->settled || $prior->answer !== null)) {
            return $this->answered($request, $prior, $context, $spent);
        }

        // The choices the person made before (a search planned again with a change): told to the reading, never asked again.
        $carry = $prior?->chosen() ?? [];
        $out = $this->reader->read($request, [], [], null, null, [], $carry);
        $names = self::names($out, $request);
        $out['facts'] = [];
        $out['lookups'] = [];
        $out['lookup_after'] = $names;
        $out['cost'] = ['ai_calls' => 1, 'credits' => 0.0, 'lookups' => 0, 'reads' => 0, 'llm_usd' => round($spent(), 4)];
        $a = self::checked(Assignment::fromArray($out), $request, $out);
        if ($a === null) { return null; }
        $a = self::assumptions($a, $request, $prior?->assumptions ?? [], array_values(array_filter((array) ($out['named'] ?? []), 'is_array')));
        // Questions first: nothing is looked up before they are answered. A reading that asks nothing looks its names up now.
        if ($a->waits() || $names === []) { return $a; }
        return $this->lookedUp($request, $a, $names, $context, $spent)
            // A name the reading needed and nothing could be looked up for leaves the kind a guess: not sure.
            ?? $a->with(['lookup_after' => [], 'confidence' => $a->confidence === 'high' ? 'medium' : $a->confidence]);
    }

    /**
     * The reading once the person answered its questions (or chose "Use your best guesses", or changed a choice on the plan
     * card): planned with as it is, unless the answers leave a name unclear (it is looked up, then the request read again with
     * what was found), the reading's own question was answered, or an answer changes what a named thing is (read again with the
     * answers, AI only). Nothing is asked again.
     */
    private function answered(string $request, Assignment $prior, array $context, \Closure $spent): ?Assignment
    {
        $names = $prior->unclear();
        if ($names !== [] && ($a = $this->lookedUp($request, $prior, $names, $context, $spent)) !== null) { return $a; }
        if ($prior->answer === null && !$prior->renamed()) {
            return $prior->with(['settled' => null, 'lookup_after' => []])->folded();
        }
        return $this->again($request, $prior, [], [], $spent);
    }

    /**
     * $prior with $names looked up (at most MAX_LOOKUPS, while the credit room covers one) and the request read again with what
     * was found and the person's choices; null when nothing could be looked up (no lookup for this workspace, no room).
     *
     * @param list<string> $names
     */
    private function lookedUp(string $request, Assignment $prior, array $names, array $context, \Closure $spent): ?Assignment
    {
        $lookup = $this->lookupFor !== null ? ($this->lookupFor)((string) ($context['workspace'] ?? '')) : null;
        if ($lookup === null) { return null; }
        $room = (float) ($context['credit_room'] ?? PHP_FLOAT_MAX);
        $evidence = [];
        $cost = ['credits' => 0.0, 'lookups' => 0, 'reads' => 0];
        foreach ($names as $name) {
            if ($room - $cost['credits'] < self::LOOKUP_CREDITS) { break; }
            $e = $lookup->lookup($name, array_intersect_key($context, ['location' => 1, 'lang' => 1]));
            $cost['credits'] += (float) $e['credits'];
            $cost['lookups']++;
            $cost['reads'] += (int) $e['reads'];
            $evidence[] = $e;
        }
        if ($evidence === []) { return null; }
        return $this->again($request, $prior, $names, $evidence, $spent, $cost);
    }

    /**
     * The request read again after the answers (one AI call; a second when the names it looked up were all found and it still
     * states no kind): with the evidence looked up for $names, the reading's own question and its answer, and the person's
     * choices; what it states is planned with, the person's choices kept and nothing asked again (carried()).
     *
     * @param list<string> $names
     * @param list<array<string, mixed>> $evidence
     * @param array{credits?: float, lookups?: int, reads?: int} $cost what the lookups cost
     */
    private function again(string $request, Assignment $prior, array $names, array $evidence, \Closure $spent, array $cost = []): ?Assignment
    {
        $asked = $prior->answer !== null ? $prior->question : null;
        $out = $this->reader->read($request, $evidence, $prior->facts, $asked, $prior->answer, [], $prior->chosen());
        $calls = 1;
        // Found, yet the reading states no kind of thing (only the relation, or nothing): read once more, told the facts
        // describe them (live, a reading of "Ujeebu competitors" with Ujeebu's own site in its facts still gave "competitor").
        if ($names !== [] && self::allFound($names, $evidence) && !(Assignment::fromArray($out)?->usable() ?? false)) {
            $more = $this->reader->read($request, $evidence, $prior->facts, $asked, $prior->answer, $names, $prior->chosen());
            $calls++;
            if (Assignment::fromArray($more)?->usable() ?? false) { $out = $more; }
        }
        $facts = [...$prior->facts, ...self::factsFound((array) ($out['facts'] ?? []), $evidence)];
        $was = (array) $prior->cost;
        $a = Assignment::fromArray(['facts' => $facts, 'question' => null] + $out);
        if ($a === null) { return null; }
        // The person answered: what they said decides. Else (a reading that asked nothing) it is as sure as it says, never unsure
        // of a kind it states. Either way nothing is asked again.
        $byPerson = $prior->answer !== null || $prior->chosen() !== [];
        $found = $names !== [] && self::allFound($names, $evidence);
        $a = $a->with([
            'facts' => $facts, 'question' => $asked, 'answer' => $prior->answer, 'readings' => [], 'lookups' => [...$prior->lookups, ...$names],
            'lookup_after' => [], 'clear' => $prior->clear, 'settled' => null,
            'confidence' => !$a->usable() ? $a->confidence : ($byPerson ? 'high' : ($a->confidence === 'low' ? 'medium' : $a->confidence)),
            // Said first: a reason is kept to its first 200 characters (Assignment).
            'reason' => $found ? trim('Its lookup found ' . implode(' and ', $names) . '. ' . $a->reason) : $a->reason,
            'cost' => [
                'ai_calls' => (int) ($was['ai_calls'] ?? 0) + $calls, 'credits' => (float) ($was['credits'] ?? 0) + (float) ($cost['credits'] ?? 0),
                'lookups' => (int) ($was['lookups'] ?? 0) + (int) ($cost['lookups'] ?? 0), 'reads' => (int) ($was['reads'] ?? 0) + (int) ($cost['reads'] ?? 0),
                'llm_usd' => round((float) ($was['llm_usd'] ?? 0) + $spent(), 4),
            ],
        ]);
        if ($asked === null) { $a = $a->with(['question' => null, 'answer' => null]); }
        return self::carried($a, $prior);
    }

    /**
     * The reading held to the rules every reading meets before it asks anything: never a question about a price's basis on a
     * request that names no recurring price (the price rule settles it), about method or rows missing a value, or about what
     * the request already states; the side of its subject asked when the request does not say it (relation_direction on).
     *
     * @param array<string, mixed> $out the reading as answered
     */
    private static function checked(?Assignment $a, string $request, array $out): ?Assignment
    {
        // Never a question about a price's basis (one-time, or monthly and in instalments) when the request names no recurring
        // price: the price rule settles it (Validators\PriceBasis: a plain price column keeps the item's one-time price, and a price
        // that recurs is kept out of it), so no answer could change what is kept. Live, the iPhone canary was held on "Upfront
        // purchase prices only / Monthly payment plans from carriers included / All retailers" (phase 5, run 3).
        if ($a !== null && !\App\Lib\Harvester\Validators\PriceBasis::asks($request)) {
            if ($a->question !== null && self::asksPriceBasis($a->question, $request)) {
                $a = $a->with(['question' => null, 'confidence' => $a->confidence === 'low' ? 'medium' : $a->confidence,
                    'reason' => trim('A price\'s basis is the price rule\'s to settle: the one-time price is kept, and prices that recur are kept out, as the request names none. ' . $a->reason)]);
            }
            // Nor is such a reading offered on the plan for the user to confirm: no answer could change what is kept.
            if (self::asksPriceBasis(['text' => '', 'options' => $a->readings], $request)) {
                $a = $a->with(['readings' => array_values(array_filter($a->readings, static fn(string $r): bool => !\App\Lib\Harvester\Validators\PriceBasis::asks($r)))]);
            }
        }
        // Never a question about method (where to look, which source to trust) or about rows missing a value or closed ones
        // (Impact::pesters): the search decides where to look, and keeps such rows as the request says.
        if ($a !== null && $a->question !== null && Impact::pesters((string) ($a->question['text'] ?? ''))) {
            $a = $a->with(['question' => null, 'readings' => [], 'confidence' => $a->confidence === 'low' && $a->usable() ? 'medium' : $a->confidence,
                'reason' => trim($a->reason . ' Where to look, and rows missing a value, are the search\'s to settle.')]);
        }
        // Never a question about what the request already states: the request settles it, and the search goes on as it says.
        if ($a !== null && $a->question !== null && ($stated = $a->statedOption($request)) !== null) {
            $a = $a->with(['question' => null, 'readings' => [], 'confidence' => $a->usable() ? 'high' : $a->confidence,
                'reason' => trim($a->reason . ' The request states it: ' . $stated . '.')]);
        }
        if ($a !== null && \App\Lib\Harvester\Parked::on(Assignment::SWITCH)) {
            $a = self::sided($a, $request, $out);
        }
        return $a;
    }

    /**
     * Which of the reading's assumptions the search asks before anything is searched, looked up or spent, and which it plans
     * with as its best guess, shown on the plan card. Asked: the open ones (high impact: Impact::of, by rule), the reading's
     * highest stakes first (Assumptions::byStakes), at most Assumptions::maxQuestions questions with the reading's own question
     * (its kind, scope or side) first among them; each keeps its place (ask: 1, 2, 3). One of low stakes (it changes few rows)
     * is asked only when nothing weightier is, alone. Never asked, planned with and shown: one
     * of low impact (about method, sources or tools, a column's value, a price's basis, a place the request names), one past that
     * room, and one the plan showed before (a search planned again with a change: $before's best guesses, the person saw them
     * and went on). Merged: one that asks the same point as a question asked before it (Impact::sameQuestion), left out as that
     * question settles it. Dropped: one the request states (one of its options is in the request's own words:
     * Assumptions::stated), and one the person chose before ($before's, kept as they chose it). A reading that asks nothing says
     * why (clear): its own words, or why none of its choices is asked. The same reading of the same request always asks the
     * same questions.
     *
     * @param list<array<string, mixed>> $before the assumptions of the reading the search had before (a search planned again)
     * @param list<array<string, mixed>> $named the named things the reading read (its `named`: each name and whether it knows it)
     */
    public static function assumptions(Assignment $a, string $request, array $before = [], array $named = []): Assignment
    {
        $key = static fn(array $x): string => $x['about'] . '|' . mb_strtolower((string) $x['label']);
        $kept = [];
        $chosen = [];
        $shown = [];
        foreach ($before as $x) {
            if (($x['by'] ?? 'guess') === 'person') {
                $kept[] = ['ask' => null] + $x;
                $chosen[$key($x)] = true;
            } elseif (empty($x['ask'])) {
                $shown[$key($x)] = true;
            }
        }
        // The questions asked so far, in the order they are asked: the reading's own first.
        $asked = $a->asks() ? [(string) $a->question['text']] : [];
        $room = Assumptions::maxQuestions() - count($asked);
        $kind = Impact::kindWords($a);
        $why = [];
        $mine = [];
        foreach ($a->assumptions as $x) {
            if (isset($chosen[$key($x)])) { continue; }
            if (Assumptions::stated(Assumptions::options($x), $request) !== null) { continue; }   // the request settles it
            [$x['impact'], $because] = Impact::of($x, $request, $kind);
            if ($because !== '') { $why[] = $x['label'] . ': ' . $because; }
            $mine[] = ['ask' => null] + $x;
        }
        $merged = [];
        foreach (Assumptions::byStakes($mine) as $x) {
            $open = $x['impact'] === 'high' && ($x['by'] ?? 'guess') !== 'person' && !isset($shown[$key($x)]);
            if (!$open) { continue; }
            $question = trim((string) ($x['question'] ?? ''));
            if (self::askedAlready($question, $asked)) { $merged[$x['id']] = true; continue; }   // the same point as a question asked
            // A choice that changes few rows is asked only when nothing weightier is: one question, never one more beside others.
            if ($room <= 0 || (($x['stakes'] ?? 'medium') === 'low' && $asked !== [])) { continue; }
            $room--;
            $asked[] = $question;
            foreach ($mine as $i => $m) { if ($m['id'] === $x['id']) { $mine[$i]['ask'] = count($asked) - ($a->asks() ? 1 : 0); } }
        }
        foreach ($mine as $x) { if (!isset($merged[$x['id']])) { $kept[] = $x; } }
        $a = $a->with(['assumptions' => $kept])->folded();
        if ($a->questions() !== []) { return $a->with(['clear' => null]); }
        // It asks nothing: why, in the reading's words when it said, else from the rule.
        $clear = $a->clear !== '' ? $a->clear : ($why !== [] ? 'Nothing to ask: ' . implode('; ', $why) . '.' : 'Nothing to ask: the request leaves nothing to guess.');
        return $a->with(['clear' => $clear]);
    }

    /** True when $question asks the same point as one of $asked (Impact::sameQuestion). @param list<string> $asked */
    private static function askedAlready(string $question, array $asked): bool
    {
        if ($question === '') { return false; }
        foreach ($asked as $q) {
            if (Impact::sameQuestion($q, $question)) { return true; }
        }
        return false;
    }

    /**
     * The reading made again with the person's answer ($a), keeping the assumptions the search asked with ($prior's: the
     * answered ones as the person chose them, the others as guessed), then those the new reading adds; nothing is asked
     * again.
     */
    public static function carried(Assignment $a, Assignment $prior): Assignment
    {
        $key = static fn(array $x): string => $x['about'] . '|' . mb_strtolower((string) $x['label']);
        $kept = [];
        $have = [];
        foreach ([...$prior->assumptions, ...$a->assumptions] as $x) {
            if (isset($have[$key($x)])) { continue; }
            $have[$key($x)] = true;
            $kept[] = ['ask' => null] + $x;
        }
        return $a->with(['assumptions' => $kept])->folded();
    }

    /**
     * The side of its subject the rows are on, never guessed (relation_direction on): the request's own words settle it
     * (Assignment::statedSide: no question about it then); a reading tied to a subject whose words do not say it asks the
     * person, however sure the reading is, with the reading's own question in the request's language (side_question) or,
     * without one, Assignment::sideQuestion ("Do you want companies that buy or use <subject>, or companies that sell it?"
     * [Buyers] [Sellers], in the request's language and with its own noun). A request with no subject asks nothing about it.
     *
     * @param array<string,mixed> $out the reading as answered
     */
    public static function sided(Assignment $a, string $request, array $out): Assignment
    {
        if ($a->answer !== null) { return $a; }
        $stated = Assignment::statedSide($request);
        $aboutSide = ($out['question_about'] ?? '') === 'side';
        if ($stated !== null) {
            $patch = ['direction' => $stated];
            if ($a->question !== null && $aboutSide) {
                $patch += ['question' => null, 'readings' => [], 'confidence' => $a->usable() ? ($a->confidence === 'low' ? 'medium' : $a->confidence) : $a->confidence];
            }
            return $a->with($patch);
        }
        $subject = trim($a->subject !== '' ? $a->subject : (string) ($out['subject'] ?? ''));
        $tied = $subject !== '' || $a->relation !== '';
        if (!$tied) { return $a; }
        // The request's words do not say the side: a reading sure of one guessed it ("Unternehmen rund um X" read as X's own
        // kind, live), so the person is asked whatever the reading's confidence.
        if ($a->question !== null && $a->asks()) { return $a; }   // the reading asks already (about its side or its kind)
        $q = is_array($out['side_question'] ?? null) ? $out['side_question'] : [];
        $text = is_scalar($q['text'] ?? null) ? trim((string) $q['text']) : '';
        $options = array_values(array_filter(array_map(static fn($o): string => is_scalar($o) ? trim((string) $o) : '', (array) ($q['options'] ?? [])), 'strlen'));
        if ($text === '' || count($options) < Assignment::MIN_OPTIONS) {
            // In the request's language, naming its rows as it does (relation_words.json side_question).
            ['text' => $text, 'options' => $options] = Assignment::sideQuestion($request, $subject);
        }
        return $a->with(['question' => ['text' => $text, 'options' => array_slice($options, 0, Assignment::MAX_OPTIONS)], 'confidence' => 'low',
            'direction' => '', 'reason' => trim('The request does not say which side of ' . ($subject !== '' ? $subject : 'its subject') . ' the rows are on. ' . $a->reason)]);
    }

    /**
     * True when the question is about a price's basis: one of its options names a recurring basis
     * (a period's words or a recurring kind of price: Validators\PriceBasis::asks, every language of
     * app/Config/price_basis.json), and the request or the question names a price (a word of
     * app/Config/field_synonyms.json for a price field). A question whose option names a period
     * about something else ("monthly active users") on a request that names no price is not one.
     *
     * @param array{text:string, options:list<string>} $question
     */
    public static function asksPriceBasis(array $question, string $request): bool
    {
        $recurring = false;
        foreach ((array) ($question['options'] ?? []) as $o) {
            if (\App\Lib\Harvester\Validators\PriceBasis::asks((string) $o)) { $recurring = true; break; }
        }
        if (!$recurring) { return false; }
        $words = static fn(string $t): array => array_values(array_filter(explode(' ', \App\Lib\Harvester\Entity\IdentityTokens::fold($t)), 'strlen'));
        $said = [...$words($request), ...$words((string) ($question['text'] ?? '')), ...$words(implode(' ', array_map('strval', (array) ($question['options'] ?? []))))];
        return array_intersect(self::priceWords(), $said) !== [];
    }

    /** The words that name a price, folded (app/Config/field_synonyms.json: a price field's names). @return list<string> */
    private static function priceWords(): array
    {
        static $w = null;
        if ($w === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/field_synonyms.json'), true);
            $w = array_values(array_unique(array_filter(array_map(static fn($x): string => \App\Lib\Harvester\Entity\IdentityTokens::fold((string) $x),
                (array) ($j['types']['price'] ?? [])), static fn(string $x): bool => $x !== '' && !str_contains($x, ' '))));
        }
        return $w;
    }

    /**
     * True when each name's lookup found it: a result whose title, address or snippet (the text the
     * search shows under it) names every word of it (folded), or its own site. A lookup that found
     * nothing, or only pages that never name it, leaves the name unknown. (The snippet counts too: a
     * phone's retailer pages are titled "iPhone" or "Shop" while their snippets name the model.)
     *
     * @param list<string> $names
     * @param list<array{name:string, results?:list<array{title?:string, url?:string, description?:string}>, own_site?:?string}> $evidence
     */
    public static function allFound(array $names, array $evidence): bool
    {
        // Folded words, a number joined to a unit word after it (app/Config/unit_words.json: "256 GB" and "256GB" are one word).
        $units = self::unitWords();
        $words = static function (string $t) use ($units): array {
            $w = array_values(array_filter(explode(' ', \App\Lib\Harvester\Entity\IdentityTokens::fold($t)), 'strlen'));
            $out = [];
            foreach ($w as $i => $x) {
                if ($out !== [] && isset($units[$x]) && preg_match('/^\d+(?:[.,]\d+)?$/', (string) end($out)) === 1) { $out[count($out) - 1] .= $x; continue; }
                $out[] = $x;
            }
            return $out;
        };
        $measure = static function (string $w) use ($units): bool {
            return preg_match('/^\d+(?:[.,]\d+)?(\p{L}+)$/u', $w, $m) === 1 && isset($units[$m[1]]);
        };
        foreach ($names as $name) {
            // A measure the name carries (256gb, 65inch) qualifies the thing named, it is no part of its name: a page of the
            // "iPhone 17 Pro" found the "iPhone 17 Pro 256 GB".
            $all = $words($name);
            $want = array_values(array_filter($all, static fn(string $w): bool => !$measure($w))) ?: $all;
            $found = false;
            foreach ($evidence as $e) {
                if (mb_strtolower((string) ($e['name'] ?? '')) !== mb_strtolower($name)) { continue; }
                if (is_string($e['own_site'] ?? null) && $e['own_site'] !== '') { $found = true; break; }
                foreach ((array) ($e['results'] ?? []) as $r) {
                    $url = (string) ($r['url'] ?? '');
                    $text = $words((string) ($r['title'] ?? '') . ' ' . (string) parse_url($url, PHP_URL_HOST) . ' ' . str_replace(['/', '-', '_', '.'], ' ', (string) parse_url($url, PHP_URL_PATH))
                        . ' ' . (string) ($r['description'] ?? ''));
                    if ($want !== [] && array_diff($want, $text) === []) { $found = true; break 2; }
                }
            }
            if (!$found) { return false; }
        }
        return true;
    }

    /** @return array<string, true> the unit words a measure is written with (app/Config/unit_words.json) */
    private static function unitWords(): array
    {
        static $u = null;
        if ($u === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/unit_words.json'), true);
            $u = array_fill_keys(array_map(static fn($w): string => mb_strtolower((string) $w), (array) ($j['words'] ?? [])), true);
        }
        return $u;
    }

    /**
     * The names to look up: those the reading asked for, each one the request itself writes (a name
     * the model made up is never searched), at most MAX_LOOKUPS.
     *
     * @return list<string>
     */
    public static function names(array $out, string $request): array
    {
        $names = [];
        foreach ((array) ($out['lookups'] ?? []) as $n) {
            $n = is_scalar($n) ? trim((string) $n) : '';
            if ($n === '' || mb_strlen($n) > 80 || mb_stripos($request, $n) === false) { continue; }
            if (!in_array(mb_strtolower($n), array_map('mb_strtolower', $names), true)) { $names[] = $n; }
            if (count($names) >= self::MAX_LOOKUPS) { break; }
        }
        return $names;
    }

    /**
     * The facts whose url the evidence gives (a result's or the own site's), each marked own_site
     * when it came from the name's own site; any other is dropped (never a fact from memory).
     *
     * @return list<array{name:string, fact:string, url:string, own_site?:bool}>
     */
    public static function factsFound(array $facts, array $evidence): array
    {
        $norm = static fn(string $u): string => rtrim(strtolower((string) preg_replace('#^https?://(www\.)?#i', '', trim($u))), '/');
        $urls = [];
        $own = [];
        foreach ($evidence as $e) {
            foreach ((array) ($e['results'] ?? []) as $r) { $urls[$norm((string) ($r['url'] ?? ''))] = true; }
            if (is_string($e['own_site'] ?? null)) { $urls[$norm($e['own_site'])] = true; $own[$norm($e['own_site'])] = true; }
        }
        $out = [];
        foreach ($facts as $f) {
            if (!is_array($f)) { continue; }
            $u = $norm((string) ($f['url'] ?? ''));
            if ($u === '' || !isset($urls[$u])) { continue; }
            $out[] = ['name' => (string) ($f['name'] ?? ''), 'fact' => (string) ($f['fact'] ?? ''), 'url' => (string) $f['url']]
                + (isset($own[$u]) ? ['own_site' => true] : []);
        }
        return $out;
    }
}
