<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\LlmMeter;

/**
 * Understand the assignment first (the understand_first feature, Strictness::feature): before a
 * search is drafted, read the request (AssignmentReader); when it names things the plan depends on
 * that the reading cannot place, look each up (NameLookup: one web search, and one read of its own
 * site when the top result is it) and read the request again with what was found. The result
 * (Assignment) says what one row is, what makes it in scope, the choices it made where the request
 * leaves them open (its assumptions), and the questions the search must ask before it spends: its
 * own when it is unsure, and those assumptions of high impact the request leaves open (assumptions()),
 * at most three in all.
 *
 * Cost: one AI call for a request that names nothing to look up; two AI calls and, per name looked
 * up (at most two), one search and at most one page read when it does; one more AI call after the
 * user answers the reading's own question; none after answers about its assumptions only, nor after
 * a choice changed on the plan card (the reading is settled: planned with as it is). Lookups are
 * skipped when the search's credit room is below what they may cost.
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
     * @param ?Assignment $prior the reading the search asked its question with (its facts kept), and the user's answer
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
        $calls = 0;
        $credits = 0.0;
        $lookups = 0;
        $reads = 0;
        if ($prior !== null && $prior->settled) {
            // The person settled the reading (answered its questions about its assumptions, or changed a choice on the plan card):
            // planned with as it is, with no reading again and nothing asked.
            return $prior->with(['settled' => null])->folded();
        }
        if ($prior !== null && $prior->answer !== null) {
            // The answer decides: one more reading with it and the facts already found, and no second question.
            $out = $this->reader->read($request, [], $prior->facts, $prior->question, $prior->answer, [], $prior->chosen());
            $calls++;
            $a = Assignment::fromArray(['facts' => $prior->facts, 'lookups' => $prior->lookups] + $out + ['question' => null]);
            $cost = (array) $prior->cost;
            $a = $a?->with(['answer' => $prior->answer, 'question' => $prior->question, 'facts' => $prior->facts,
                'confidence' => 'high', 'readings' => [], 'cost' => [
                    'ai_calls' => (int) ($cost['ai_calls'] ?? 0) + $calls, 'credits' => (float) ($cost['credits'] ?? 0),
                    'lookups' => (int) ($cost['lookups'] ?? 0), 'reads' => (int) ($cost['reads'] ?? 0),
                    'llm_usd' => round((float) ($cost['llm_usd'] ?? 0) + $spent(), 4),
                ]]);
            return $a !== null ? self::carried($a, $prior) : null;
        }

        // The choices the person made before (a search planned again with a change): told to the reading, never asked again.
        $carry = $prior?->chosen() ?? [];
        $first = $this->reader->read($request, [], [], null, null, [], $carry);
        $calls++;
        $names = self::names($first, $request);
        $evidence = [];
        $lookup = $names !== [] && $this->lookupFor !== null ? ($this->lookupFor)((string) ($context['workspace'] ?? '')) : null;
        $room = (float) ($context['credit_room'] ?? PHP_FLOAT_MAX);
        if ($lookup !== null) {
            foreach ($names as $name) {
                if ($room - $credits < self::LOOKUP_CREDITS) { break; }
                $e = $lookup->lookup($name, array_intersect_key($context, ['location' => 1, 'lang' => 1]));
                $credits += (float) $e['credits'];
                $lookups++;
                $reads += (int) $e['reads'];
                $evidence[] = $e;
            }
        }
        $out = $first;
        if ($evidence !== []) {
            $out = $this->reader->read($request, $evidence, [], null, null, [], $carry);
            $calls++;
        }
        // Every name the reading needed was found by its own lookup, as one kind of thing: there is nothing to ask about it.
        $found = $names !== [] && self::allFound($names, $evidence) && self::ambiguous($out, $names) === [];
        // Found, yet the reading states no kind of thing (only the relation, or nothing): read once more, told the facts
        // describe them (live, a reading of "Ujeebu competitors" with Ujeebu's own site in its facts still gave "competitor").
        // A reading that then states a kind drafts from it; one that still cannot keeps its question.
        if ($found && !(Assignment::fromArray($out)?->usable() ?? false)) {
            $again = $this->reader->read($request, $evidence, [], null, null, $names, $carry);
            $calls++;
            if (Assignment::fromArray($again)?->usable() ?? false) { $out = $again; } else { $found = false; }
        }
        $out['facts'] = self::factsFound((array) ($out['facts'] ?? []), $evidence);
        $out['lookups'] = $names;
        $out['cost'] = ['ai_calls' => $calls, 'credits' => $credits, 'lookups' => $lookups, 'reads' => $reads,
            'llm_usd' => round($spent(), 4)];
        // A name the reading needed and nothing could be found for leaves the kind a guess: unsure.
        if ($names !== [] && $evidence === [] && ($out['confidence'] ?? '') === 'high') { $out['confidence'] = 'medium'; }
        $a = Assignment::fromArray($out);
        // Never a question about a name the lookup found (whether it exists, what it is): only a lookup that found nothing, or
        // one whose results show the name to be different kinds of things, leaves the reading unsure enough to ask.
        if ($a !== null && $a->question !== null && $found && !self::kindsDiffer($out)) {
            $a = $a->with(['question' => null, 'confidence' => $a->confidence === 'low' ? 'medium' : $a->confidence,
                // Said first: a reason is kept to its first 200 characters (Assignment), and this is why no question is asked.
                'reason' => trim('Its lookup found ' . implode(' and ', $names) . '. ' . $a->reason)]);
        }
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
        return $a !== null ? self::assumptions($a, $request, $prior?->assumptions ?? [], array_values(array_filter((array) ($out['named'] ?? []), 'is_array'))) : null;
    }

    /**
     * Which of the reading's assumptions the search asks before it plans (the impact rule, Impact: by rule, never the model's
     * say) and which it plans with as its best guess, shown on the plan card. Asked: an assumption of high impact (its kind's
     * policy lets it be asked and the request leaves it open: Impact::of) while there is room: at most
     * Assumptions::maxQuestions questions, the reading's own question (its kind, scope or side) among them and first. Never
     * asked, planned with and shown: one of low impact (a price's basis among them: the request or the price rule settles it),
     * one past that room, and one the plan showed before (a search planned again with a change: $before's best guesses, the
     * person saw them and went on). Merged: one that asks the same point as a question asked before it (the reading's own, or
     * another assumption's: Impact::sameQuestion), left out as that question settles it. Dropped: one the request states (one
     * of its readings is in the request's own words: Assumptions::stated), and one the person chose before ($before's, kept as
     * they chose it). A choice about a category word's scope is weighed against the examples the request names and the names
     * it depends on that nothing describes (Impact::anchors, from the reading and $named). The same reading of the same request
     * always asks the same questions.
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
        $anchors = Impact::anchors($a, $request, $named);
        foreach ($a->assumptions as $x) {
            if (isset($chosen[$key($x)])) { continue; }
            $options = Assumptions::options($x);
            if (Assumptions::stated($options, $request) !== null) { continue; }   // the request settles it
            $question = trim((string) ($x['question'] ?? ''));
            if (self::askedAlready($question, $asked)) { continue; }   // the same point as a question asked: that one settles it
            $x['impact'] = Impact::of($x, $request, $kind, $anchors)[0];
            $ask = $x['impact'] === 'high' && ($x['by'] ?? 'guess') !== 'person' && !isset($shown[$key($x)]);
            if ($ask && $room > 0) {
                $room--;
                $asked[] = $question;
            } else {
                $ask = false;
            }
            $kept[] = ['ask' => $ask ?: null] + $x;
        }
        return $a->with(['assumptions' => $kept])->folded();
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

    /**
     * True when the reading's readings collect different kinds of rows (its reading_kinds name two
     * or more heads: "data feed API" and "relay provider"), not readings of one kind of row (a
     * product available now or later is one kind: its price listings). The head is the last word
     * before a linking word, folded, a plural's ending off.
     */
    public static function kindsDiffer(array $out): bool
    {
        $heads = [];
        foreach ((array) ($out['reading_kinds'] ?? []) as $k) {
            $p = is_scalar($k) ? mb_strtolower(trim((string) $k)) : '';
            $p = preg_split('/\s+(?:of|to|for|like|vs|versus|in|at|from|with)\s+/u', $p, 2)[0] ?? $p;
            $w = array_values(array_filter(explode(' ', \App\Lib\Harvester\Entity\IdentityTokens::fold($p)), 'strlen'));
            $h = \App\Lib\Harvester\Judge\KindCheck::singular((string) end($w));
            if ($h === '') { continue; }
            $heads[$h] = true;
        }
        return count($heads) >= 2;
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

    /** The looked-up names the reading says its facts show to be different kinds of things. @param list<string> $names @return list<string> */
    public static function ambiguous(array $out, array $names): array
    {
        $said = array_map('mb_strtolower', array_filter(array_map(static fn($n): string => is_scalar($n) ? trim((string) $n) : '', (array) ($out['ambiguous'] ?? [])), 'strlen'));
        return array_values(array_filter($names, static fn(string $n): bool => in_array(mb_strtolower($n), $said, true)));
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
