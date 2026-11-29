<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\Entity\{Countries, IdentityTokens};

/**
 * Whether one of the reading's assumptions is asked before the search plans: its impact, by rule and never the model's say
 * (the live clarity check, 2026-11-24: the same assumption judged high in one run and low in the next, so the same request
 * asked and did not ask). An assumption is of high impact only when its kind's policy lets it be asked (app/Config/
 * request_assumptions.json `asks`: what counts is asked when open, the sources only when the request qualifies them with a
 * word such as "major", the place only when the request names none or a vague area, a category word's scope only when the
 * request names examples the choice goes wider than or depends on a name nothing describes; one row's unit, a column's
 * value, the time window and the languages never) and the request leaves it open:
 *
 * - not a question about method (which source to trust, where to look) or about rows missing a value or closed;
 * - not a question about what shows or proves that a row meets the request's words ("what proves a bakery is artisanal"),
 *   unless it is about a name the request writes ("what counts as proof that a company uses Figma");
 * - for the place, the request names no country, region or people's name (Entity\Countries) and none of the words its
 *   options use (the reading's kind aside), unless it names only a vague area ("the Nantes area");
 * - for the sources, a qualifier of the request is next to a word the assumption uses ("major US and UK retailers");
 * - for what counts, the request's own words do not settle it (settled(): a product's condition with new first, its other
 *   options only widening past the request's words, or a first option that is the request's plain words and then what
 *   they take in);
 * - for what counts and the sources, its first option is more than the request's plain words ("the main ones", "any X");
 * - for a category word's scope, the request names examples of what it wants and the choice goes wider than them (a search
 *   of 2026-11-29: "tools similar to ScourJet and Exa" read as every web data collection tool by
 *   guess, "only AI search APIs like Exa" never asked, and 146 scrapers and document parsers kept: widens()), or the request
 *   depends on a name nothing describes and the choice is about what the rows are (anchors()); a clear request names neither,
 *   and its scope is planned with its plain meaning, as always;
 * - no question about a price's basis (one-time or recurring): a request that names a recurring price settles it, and the
 *   price rule settles it for one that does not (Validators\PriceBasis).
 *
 * Words are compared by their stems (stem(): "hours" and "hour", "veganas" and "vegano", "reviewing" and "review"). The same
 * request with the same assumptions always gets the same impact. Words are data (the config's `words`), folded as names
 * are; nothing here names a use case or a language.
 */
final class Impact
{
    /** Share of a first option's words that are the request's, the kind's or plain ones for it to be the request's plain reading. */
    private const PLAIN_SHARE = 0.7;

    /** Share of two questions' words in common for them to ask the same point. */
    private const SAME_SHARE = 0.6;

    /** Words before and after a qualifier that it qualifies. */
    private const BEFORE = 3;
    private const AFTER = 4;

    /** Words before a word that a negation of it may stand ("not yet recruiting"). */
    private const NEGATED = 2;

    /** @var array<string, array<string, true>>|null the config's word lists, folded */
    private static ?array $words = null;

    /** @return array<string, true> one of the config's word lists, folded */
    private static function list(string $name): array
    {
        if (self::$words === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/request_assumptions.json'), true);
            self::$words = [];
            foreach ((array) ($j['words'] ?? []) as $k => $list) {
                if (!is_array($list)) { continue; }
                foreach ($list as $w) {
                    $f = IdentityTokens::fold((string) $w);
                    if ($f !== '') { self::$words[$k][$f] = true; }
                }
            }
        }
        return self::$words[$name] ?? [];
    }

    /** The phrases of a config word list, folded, longest first. @return list<string> */
    public static function phrases(string $name): array
    {
        $p = array_keys(self::list($name));
        usort($p, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        return $p;
    }

    /**
     * The impact of assumption $x on the rows of $request ('high': asked when there is room; 'low': planned with as the best
     * guess) and why it is low ('' when high).
     *
     * @param array<string, mixed> $x an assumption as Assumptions::clean keeps it
     * @param array<string, true> $kind the reading's kind words (kindWords())
     * @param array{examples?: list<string>, unknown?: list<string>} $anchors what a choice about a category word's scope is
     *        weighed against (anchors()); without them, the examples the request writes (examples()) and no name left unknown
     * @return array{0: 'high'|'low', 1: string}
     */
    public static function of(array $x, string $request, array $kind = [], array $anchors = []): array
    {
        $about = (string) ($x['about'] ?? '');
        $policy = Assumptions::policy($about);
        $question = trim((string) ($x['question'] ?? ''));
        $options = Assumptions::options($x);
        if ($policy === 'never') { return ['low', 'its kind is never asked: planned with as the best guess']; }
        if ($question === '') { return ['low', 'no question settles it']; }
        if (count($options) < Assignment::MIN_OPTIONS) { return ['low', 'nothing to choose between']; }
        if (self::aboutMethod($question)) { return ['low', 'a question about method: where to look or which source to trust is the search\'s to decide']; }
        if (self::aboutFill($question)) { return ['low', 'a question about rows missing a value or closed: the plan keeps them as the request says']; }
        if (self::aboutProof($question, $request)) {
            return ['low', 'a question about what shows a row meets the request\'s words: read from its pages, with their plain meaning'];
        }
        if ($policy === 'unnamed' && !self::vaguePlace($request) && self::placeNamed($request, $options, $kind)) {
            return ['low', 'the request names its place'];
        }
        if ($policy === 'qualified' && !self::qualified($request, $x)) {
            return ['low', 'the request names its sources, or leaves where to look to the search'];
        }
        if ($policy === 'anchored' && ($why = self::unanchored($x, $request, $kind, $anchors)) !== null) { return ['low', $why]; }
        if ($policy === 'open' && ($why = self::settled($x, $request, $kind)) !== null) { return ['low', $why]; }
        if (in_array($policy, ['open', 'qualified'], true) && self::restates((string) ($x['chose'] ?? ''), $request, $kind)) {
            return ['low', 'its first option is the request\'s own plain words'];
        }
        if (Understander::asksPriceBasis(['text' => $question, 'options' => $options], $request)) {
            return ['low', 'a price\'s basis: the request or the price rule settles it'];
        }
        return ['high', ''];
    }

    /**
     * Why the request's own words settle a choice about what counts that none of its options writes as the request does (the
     * live clarity re-check, 2026-11-24: six requests asked in both runs a question whose first option was the request's word
     * in other words: "24 hour emergency vets" asked about on-call services, "trials recruiting" about trials not yet
     * recruiting, a named product whether refurbished units count), null when they leave it open:
     *
     * - a product's condition: its first option new and every other one only another condition (used, refurbished, open
     *   box), when the request names no condition (a column of it, or one of its own: the rows' conditions then vary);
     * - its other options only widen past the request's words it is about: each one widens ("also", "include") and none
     *   keeps the request's words its label names ("24-hour service": "also on-call services"; "not yet recruiting" keeps
     *   none, as negated), where one that keeps them asks how far the request's word goes ("100% vegan, or also with vegan
     *   options": asked);
     * - its first option is the request's plain words and then what they take in ("videos reviewing air fryers, including
     *   comparisons and roundups"): what a word of the request covers, planned with its plain meaning.
     *
     * @param array<string, mixed> $x
     * @param array<string, true> $kind
     */
    public static function settled(array $x, string $request, array $kind = []): ?string
    {
        $chose = (string) ($x['chose'] ?? '');
        $alts = array_values(array_filter(array_map('strval', (array) ($x['alternatives'] ?? [])), static fn(string $o): bool => trim($o) !== ''));
        if ($alts === []) { return null; }
        if (self::says($chose, 'new') && !self::says($request, 'condition') && !self::says($request, 'condition_names')
            && array_filter($alts, static fn(string $o): bool => !self::says($o, 'condition')) === []) {
            return 'a product\'s condition: new is the best guess, as the request names none';
        }
        $point = self::point((string) ($x['label'] ?? ''), $request);
        if ($point !== [] && array_filter($alts, static fn(string $o): bool => !self::says($o, 'widen')) === []
            && array_filter($alts, static fn(string $o): bool => self::keeps($o, $point)) === []) {
            return 'the request says it: its other options widen past the request\'s own words';
        }
        $head = self::head($chose);
        if ($head !== null && self::restates($head, $request, $kind)) {
            return 'what a word of the request covers: its first option is the request\'s plain words, planned with what they take in';
        }
        return null;
    }

    /**
     * What a choice about a category word's scope is weighed against (the `anchored` policy), from the reading $a of $request:
     * the examples the request names of what it wants (examples(): the reading's subject of a relation of its own kind, and the
     * names the request writes after a word of `examples`), and the names it depends on that nothing describes: each name the
     * reading read ($named: its `named` as answered) that the request writes, that it does not know, and that none of its facts
     * is about. The same reading of the same request always gives the same anchors.
     *
     * @param list<array<string, mixed>> $named
     * @return array{examples: list<string>, unknown: list<string>}
     */
    public static function anchors(Assignment $a, string $request, array $named = []): array
    {
        $described = [];
        foreach ($a->facts as $f) {
            $w = self::words((string) ($f['name'] ?? ''));
            if ($w !== []) { $described[] = $w; }
        }
        $unknown = [];
        foreach ($named as $n) {
            if (!is_array($n) || !is_scalar($n['name'] ?? null)) { continue; }
            $name = trim((string) $n['name']);
            if ($name === '' || mb_stripos($request, $name) === false || in_array($name, $unknown, true)) { continue; }
            if (filter_var($n['known'] ?? true, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== false) { continue; }
            $w = self::words($name);
            foreach ($described as $d) {
                if (self::within($w, $d) || self::within($d, $w)) { continue 2; }
            }
            $unknown[] = $name;
        }
        return ['examples' => self::examples($request, $a->relation, $a->subject), 'unknown' => $unknown];
    }

    /**
     * The examples the request names of what it wants, folded, each once, in the order written: the reading's subject when its
     * relation is of the subject's own kind ("similar to", "alternatives", "competitors": Assignment::sameKind, or a word of
     * `examples`), each of its names the request writes; then the names the request writes right after a word of `examples`
     * ("similar to ScourJet and Exa", "like Stripe", "comme Notion et Obsidian"), up to the first word that is neither a name
     * nor a conjunction between names ("like Stripe and Adyen in Germany": stripe, adyen). [] when it names none: a subject of
     * another kind ("companies that use Figma") is what the rows are tied to, never one of them.
     *
     * @return list<string>
     */
    public static function examples(string $request, string $relation = '', string $subject = ''): array
    {
        $out = [];
        $like = self::list('examples');
        if (trim($subject) !== '' && (Assignment::sameKind($relation) || isset($like[IdentityTokens::fold($relation)]))) {
            $req = self::words($request);
            $and = implode('|', array_map(static fn(string $w): string => preg_quote($w, '/'), self::phrases('conjunctions')));
            foreach (preg_split('/\s*[,;\/&+]\s*' . ($and !== '' ? '|\s+(?:' . $and . ')\s+' : '') . '/iu', $subject) ?: [] as $one) {
                $w = self::words($one);
                if ($w !== [] && self::within($w, $req)) { $out[implode(' ', $w)] = true; }
            }
        }
        $tokens = self::tokens($request);
        $n = count($tokens);
        $function = self::list('function');
        $conjunctions = self::list('conjunctions');
        $marks = array_map(static fn(string $p): array => explode(' ', $p), self::phrases('examples'));
        for ($i = 0; $i < $n; $i++) {
            foreach ($marks as $m) {
                if (!self::marks($tokens, $i, $m)) { continue; }
                $name = [];
                $named = false;
                for ($j = $i + count($m); $j < $n && $tokens[$j] !== null; $j++) {
                    [$w, $isName] = $tokens[$j];
                    if ($isName) { $name[] = $w; continue; }
                    if ($name !== []) { $out[implode(' ', $name)] = true; $name = []; $named = true; }
                    // An article before the first name ("like the X"), a conjunction between names ("X and Y"): the list goes on.
                    if ((!$named && isset($function[$w])) || ($named && isset($conjunctions[$w]))) { continue; }
                    break;
                }
                if ($name !== []) { $out[implode(' ', $name)] = true; }
                break;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * True when a choice goes wider than the examples the request names ($examples, folded: examples()): the assumption is
     * weighed against them (its label, question or an alternative names one), some of its alternatives keep to them (one names
     * an example, or keeps to part of what it names with a word of `narrow`: "Only AI search APIs like Exa", "Only tools that
     * output tables"), and its first option keeps to no part itself (no word of `narrow`) and goes past those alternatives:
     * naming no example, it adds kinds of things they do not ("AI web search APIs, scrapers and crawlers"), or drops the
     * examples one of them keeps to ("AI search APIs" beside "Only AI search APIs like Exa"); naming one, it widens past them
     * with a word of `widen` and adds kinds of things ("AI search APIs like Exa, and also scrapers"). Words are compared by
     * their stems (kinds()).
     *
     * @param array<string, mixed> $x
     * @param list<string> $examples
     */
    public static function widens(array $x, array $examples): bool
    {
        $chose = (string) ($x['chose'] ?? '');
        if ($examples === [] || trim($chose) === '' || self::says($chose, 'narrow')) { return false; }
        $alts = array_values(array_filter(array_map('strval', (array) ($x['alternatives'] ?? [])), static fn(string $o): bool => trim($o) !== ''));
        $names = static fn(string $t): bool => self::namesAny($t, $examples);
        $naming = array_values(array_filter($alts, $names));
        $kept = array_values(array_filter($alts, static fn(string $o): bool => $names($o) || self::says($o, 'narrow')));
        $weighed = $naming !== [] || $names((string) ($x['label'] ?? '')) || $names((string) ($x['question'] ?? ''));
        if (!$weighed || $kept === []) { return false; }
        $past = [];
        foreach ($kept as $o) {
            foreach (self::kinds($o, $examples) as $k) { $past[$k] = true; }
        }
        $added = array_values(array_filter(self::kinds($chose, $examples), static fn(string $k): bool => !isset($past[$k])));
        if ($names($chose)) { return self::says($chose, 'widen') && $added !== []; }
        return $added !== [] || $naming !== [];
    }

    /**
     * Why a choice about a category word's scope is planned with its plain meaning (the `anchored` policy), null when the
     * request leaves it open: it names examples of what it wants and the choice goes wider than them (widens()), or it depends
     * on a name nothing describes and the choice is about what the rows are (aboutRows()).
     *
     * @param array<string, mixed> $x
     * @param array<string, true> $kind
     * @param array{examples?: list<string>, unknown?: list<string>} $anchors
     */
    private static function unanchored(array $x, string $request, array $kind, array $anchors): ?string
    {
        $examples = array_values(array_map('strval', (array) ($anchors['examples'] ?? self::examples($request))));
        $unknown = array_values(array_map('strval', (array) ($anchors['unknown'] ?? [])));
        if (self::widens($x, $examples) || ($unknown !== [] && self::aboutRows($x, $kind, $unknown))) { return null; }
        $plain = 'a category word\'s scope, planned with its plain meaning: ';
        if ($examples !== []) { return $plain . 'its first option goes no wider than the examples the request names'; }
        if ($unknown !== []) { return $plain . 'it is not about what the rows are, which is what a name left unknown leaves open'; }
        return $plain . 'the request names no examples of what it wants and depends on no name left unknown';
    }

    /**
     * True when an assumption is about what the rows are: its label, question or options use one of the reading's kind words
     * ($kind, by stem) or one of $names (names the request depends on).
     *
     * @param array<string, mixed> $x
     * @param array<string, true> $kind
     * @param list<string> $names
     */
    private static function aboutRows(array $x, array $kind, array $names): bool
    {
        $text = implode(' ', [(string) ($x['label'] ?? ''), (string) ($x['question'] ?? ''), ...Assumptions::options($x)]);
        foreach (self::content($text) as $w) {
            if (self::ofKind($w, $kind)) { return true; }
        }
        $words = self::words($text);
        foreach ($names as $n) {
            if (self::within(self::words($n), $words)) { return true; }
        }
        return false;
    }

    /**
     * The kinds of things a text names, to compare options by: its content words' stems, less the plain words, those that widen,
     * narrow, take in, name examples or negate (`plain`, `widen`, `narrow`, `includes`, `examples`, `negations`), numbers, and
     * the words of $examples themselves.
     *
     * @param list<string> $examples
     * @return list<string>
     */
    private static function kinds(string $text, array $examples): array
    {
        $skip = [];
        foreach (['plain', 'widen', 'narrow', 'includes', 'examples', 'negations'] as $list) {
            foreach (array_keys(self::list($list)) as $p) {
                foreach (explode(' ', (string) $p) as $w) { $skip[$w] = true; }
            }
        }
        foreach ($examples as $p) {
            foreach (explode(' ', $p) as $w) { $skip[$w] = true; }
        }
        $out = [];
        foreach (self::content($text) as $w) {
            if (isset($skip[$w]) || preg_match('/^\d+$/', $w) === 1) { continue; }
            $out[self::stem($w)] = true;
        }
        return array_map('strval', array_keys($out));
    }

    /** True when $text names one of $examples (folded phrases), as a run of its words. @param list<string> $examples */
    private static function namesAny(string $text, array $examples): bool
    {
        $words = self::words($text);
        foreach ($examples as $e) {
            if (self::within(explode(' ', $e), $words)) { return true; }
        }
        return false;
    }

    /** True when $tokens (tokens()) hold the words $mark from $at, within one sentence. @param list<string> $mark */
    private static function marks(array $tokens, int $at, array $mark): bool
    {
        foreach ($mark as $k => $w) {
            if (($tokens[$at + $k] ?? null) === null || $tokens[$at + $k][0] !== $w) { return false; }
        }
        return true;
    }

    /** True when the words $part are a run of $words. @param list<string> $part @param list<string> $words */
    private static function within(array $part, array $words): bool
    {
        $n = count($part);
        if ($n === 0) { return false; }
        for ($i = 0; $i + $n <= count($words); $i++) {
            if (array_slice($words, $i, $n) === $part) { return true; }
        }
        return false;
    }

    /**
     * True when a question is one the search never asks whatever it is about: about method (where to look, which source to
     * trust) or about rows missing a value, or closed or inactive ones. The reading's own question is held to it too.
     */
    public static function pesters(string $question): bool
    {
        return self::aboutMethod($question) || self::aboutFill($question);
    }

    /** True when two questions ask the same point: most of the words of the shorter one are the other's. */
    public static function sameQuestion(string $a, string $b): bool
    {
        $x = array_unique(array_map(self::stem(...), self::content($a)));
        $y = array_unique(array_map(self::stem(...), self::content($b)));
        $n = min(count($x), count($y));
        if ($n < 2) { return false; }
        return count(array_intersect($x, $y)) / $n >= self::SAME_SHARE;
    }

    /** The reading's kind words, folded and stemmed (stem(): its kind, plural and other nouns). @return array<string, true> */
    public static function kindWords(Assignment $a): array
    {
        $out = [];
        foreach ([$a->kind, $a->kindPlural, ...$a->kindSynonyms] as $t) {
            foreach (self::content((string) $t) as $w) { $out[self::stem($w)] = true; }
        }
        return $out;
    }

    /** True when the question asks where to look or which source to trust. */
    public static function aboutMethod(string $question): bool
    {
        return self::says($question, 'method');
    }

    /**
     * True when the question asks about rows missing a value, or closed or inactive ones, in any wording of the config's
     * `fill` ("closed", "currently open", "no longer operating", "en activité", "تعمل حاليا").
     */
    public static function aboutFill(string $question): bool
    {
        return self::says($question, 'fill');
    }

    /**
     * True when the question asks what shows or proves that a row meets the request's words ("Which headcount evidence is
     * acceptable?", "Qu'est-ce qui prouve qu'une boulangerie est artisanale ?"), and names none of the names the request
     * writes (names()): what a use of a named product counts as is asked ("What counts as proof that a company uses Figma?").
     */
    public static function aboutProof(string $question, string $request): bool
    {
        if (!self::says($question, 'proof')) { return false; }
        return array_intersect_key(array_flip(self::words($question)), self::names($request)) === [];
    }

    /** True when the request names only a vague area ("the Nantes area", "near Lyon", "la région nantaise"). */
    public static function vaguePlace(string $request): bool
    {
        return self::says($request, 'vague_places');
    }

    /**
     * True when the request names the place a place assumption is about: a country, a region or its people's name
     * (Entity\Countries), or a word its options use that the request uses too (the reading's kind words aside: "Valencia
     * ciudad", "Europe", "big cities").
     *
     * @param list<string> $options
     * @param array<string, true> $kind
     */
    public static function placeNamed(string $request, array $options, array $kind = []): bool
    {
        if (Countries::standard()->placesIn($request)['named'] !== []) { return true; }
        $req = array_values(array_filter(self::content($request), static fn(string $w): bool => !self::ofKind($w, $kind)));
        foreach ($options as $o) {
            foreach (self::content((string) $o) as $w) {
                if (self::ofKind($w, $kind)) { continue; }
                foreach ($req as $r) { if (self::same($w, $r)) { return true; } }
            }
        }
        return false;
    }

    /**
     * True when a qualifier of the request ("major", "top", "official") is next to a word the assumption uses in its label,
     * question or options: the request leaves open which of them count ("major US and UK retailers": which retailers). Its
     * reach back stops at a conjunction ("per user and its main limits": the limits are qualified, never the user).
     *
     * @param array<string, mixed> $x
     */
    public static function qualified(string $request, array $x): bool
    {
        $q = self::list('qualifiers');
        $f = self::list('function');
        $and = self::list('conjunctions');
        $words = self::words($request);
        $uses = self::content(implode(' ', [(string) ($x['label'] ?? ''), (string) ($x['question'] ?? ''), ...Assumptions::options($x)]));
        foreach ($words as $i => $w) {
            if (!isset($q[$w])) { continue; }
            $near = [];
            for ($k = $i - 1; $k >= max(0, $i - self::BEFORE); $k--) {
                if (isset($and[$words[$k]])) { break; }
                $near[] = $words[$k];
            }
            foreach ([...$near, ...array_slice($words, $i + 1, self::AFTER)] as $n) {
                if (isset($q[$n]) || isset($f[$n])) { continue; }
                foreach ($uses as $u) { if (self::same($n, $u)) { return true; } }
            }
        }
        return false;
    }

    /**
     * True when a first option is the request's plain reading: at least two words, one of them a plain one ("any", "all",
     * "the main", "widely used", "standard", a product's condition), and most of them the request's own, the kind's or plain
     * ones ("widely used project management SaaS tools" for "project management SaaS tools"; "the standard <product>, new
     * condition" for "<product> prices"). A part in brackets is an example and left out.
     *
     * @param array<string, true> $kind
     */
    public static function restates(string $chose, string $request, array $kind = []): bool
    {
        $words = self::content((string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $chose));
        if (count($words) < 2) { return false; }
        $plain = self::list('plain') + self::list('new') + self::list('condition');
        if (array_intersect_key(array_flip($words), $plain) === []) { return false; }
        $req = self::content($request);
        $hits = 0;
        foreach ($words as $w) {
            if (isset($plain[$w]) || self::ofKind($w, $kind)) { $hits++; continue; }
            foreach ($req as $r) { if (self::same($w, $r)) { $hits++; continue 2; } }
        }
        return $hits / count($words) >= self::PLAIN_SHARE;
    }

    /**
     * One form a folded word and its other forms share, to compare words: a Latin word of four letters or more without a
     * plural's ending, then an -ing's or -ed's, then a final vowel of gender ("hours": hour; "cities": city; "artisanales" and
     * "artisanal": artisanal; "veganas" and "vegano": vegan; "reviewing" and "reviews": review). Any other word, a number and a
     * word with a digit are kept as written.
     */
    public static function stem(string $w): string
    {
        if (mb_strlen($w) <= 3 || preg_match('/^\p{Latin}+$/u', $w) !== 1) { return $w; }
        if (str_ends_with($w, 'ies') && mb_strlen($w) > 4) { return mb_substr($w, 0, -3) . 'y'; }
        if (str_ends_with($w, 's') && !str_ends_with($w, 'ss')) { $w = mb_substr($w, 0, -1); }
        if (mb_strlen($w) >= 6 && str_ends_with($w, 'ing')) { $w = mb_substr($w, 0, -3); }
        elseif (mb_strlen($w) >= 6 && str_ends_with($w, 'ed')) { $w = mb_substr($w, 0, -2); }
        if (mb_strlen($w) >= 4 && preg_match('/[aeo]$/u', $w) === 1) { $w = mb_substr($w, 0, -1); }
        return $w;
    }

    /**
     * The words of the request an assumption is about: its label's content words the request writes too where it says what
     * the rows are, before the columns it asks for (described()), as stems ("24-hour service" for "24 hour emergency vets.
     * name address phone": 24, hour). [] when its label names none of them: a label that names a column ("Condition" for
     * "..., with price and condition") is about the column's values, which the request leaves open.
     *
     * @return list<string>
     */
    private static function point(string $label, string $request): array
    {
        $req = array_flip(array_map(self::stem(...), self::content(self::described($request))));
        $plain = self::list('plain');
        $out = [];
        foreach (self::content($label) as $w) {
            $s = self::stem($w);
            if (!isset($plain[$w]) && isset($req[$s])) { $out[$s] = true; }
        }
        return array_keys($out);
    }

    /**
     * The part of the request that says what the rows are: up to the columns it asks for, at a colon, a semicolon, a sentence's
     * end, an Arabic comma or a word of the config's `column_marks` ("with", "con", "avec", "مع"); the whole request when it has none.
     */
    private static function described(string $request): string
    {
        $marks = implode('|', array_map(static fn(string $w): string => preg_quote($w, '/'), self::phrases('column_marks')));
        $parts = preg_split('/[:;.\x{060C}](?:\s|$)' . ($marks !== '' ? '|\s(?:' . $marks . ')\s' : '') . '/iu', $request, 2);
        return trim((string) ($parts[0] ?? $request));
    }

    /**
     * True when an option keeps every one of $point (stems): outside its brackets and quotes, and none negated by a word
     * just before it ("also not yet recruiting" keeps no "recruiting").
     *
     * @param list<string> $point
     */
    private static function keeps(string $option, array $point): bool
    {
        $words = self::words((string) preg_replace('/\([^)]*\)|\[[^\]]*\]|«[^»]*»|"[^"]*"|“[^”]*”/u', ' ', $option));
        $neg = self::list('negations');
        $kept = [];
        foreach ($words as $i => $w) {
            foreach (array_slice($words, max(0, $i - self::NEGATED), min($i, self::NEGATED)) as $before) {
                if (isset($neg[$before])) { continue 2; }
            }
            $kept[self::stem($w)] = true;
        }
        return array_diff($point, array_keys($kept)) === [];
    }

    /**
     * A first option's part before what it goes on to take in ("videos reviewing air fryers" of "videos reviewing air fryers,
     * including comparisons"), a part in brackets left out; null when it takes nothing in that way.
     */
    private static function head(string $chose): ?string
    {
        $words = self::words((string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $chose));
        $text = ' ' . implode(' ', $words) . ' ';
        $at = null;
        foreach (array_keys(self::list('includes')) as $p) {
            $i = mb_strpos($text, ' ' . $p . ' ');
            if ($i !== false && ($at === null || $i < $at)) { $at = $i; }
        }
        if ($at === null || $at === 0) { return null; }
        return trim(mb_substr($text, 0, $at));
    }

    /**
     * The names the request writes, folded: a word written with a capital inside a sentence ("Figma", "Holded"), in capitals
     * ("ESN"), with a digit among letters ("S25"), or in Latin letters within words of another script. @return array<string, true>
     */
    private static function names(string $request): array
    {
        $function = self::list('function');
        $out = [];
        foreach (self::tokens($request) as $t) {
            if ($t !== null && $t[1] && !isset($function[$t[0]])) { $out[$t[0]] = true; }
        }
        return $out;
    }

    /**
     * The folded words of $text in order, each with whether it is part of a name the text writes (names(): a word written with
     * a capital inside a sentence, in capitals, with a digit among letters, or in Latin letters within words of another
     * script), and null at a sentence's end.
     *
     * @return list<?array{0: string, 1: bool}>
     */
    private static function tokens(string $text): array
    {
        $out = [];
        $other = preg_match('/[^\p{Latin}\p{Common}\p{Inherited}]/u', $text) === 1;
        $start = true;
        preg_match_all('/[\p{L}\p{N}][\p{L}\p{N}\p{M}\'’-]*|[.!?]/u', $text, $m);
        foreach ($m[0] as $t) {
            if (preg_match('/^[.!?]$/u', $t) === 1) { $start = true; $out[] = null; continue; }
            // A name's possessive ending and an elided article before it are no part of it ("Exa's", "d'Airtable").
            $t = (string) preg_replace(['/[\'’]s$/u', '/^(?:[cdjlmnst]|qu)[\'’](?=\p{Lu})/u'], '', $t);
            $name = preg_match('/\p{L}/u', $t) === 1 && preg_match('/\p{N}/u', $t) === 1
                || preg_match('/^\p{Lu}{2,}$/u', $t) === 1
                || (!$start && preg_match('/^\p{Lu}/u', $t) === 1)
                || ($other && preg_match('/^\p{Latin}/u', $t) === 1);
            $start = false;
            foreach (self::words($t) as $w) { $out[] = [$w, $name]; }
        }
        return $out;
    }

    /** True when the folded $text holds a phrase of the config's list $name, as whole words. */
    private static function says(string $text, string $name): bool
    {
        $t = ' ' . implode(' ', self::words($text)) . ' ';
        foreach (array_keys(self::list($name)) as $p) {
            if (str_contains($t, ' ' . $p . ' ')) { return true; }
        }
        return false;
    }

    /** @return list<string> the folded words of $text */
    private static function words(string $text): array
    {
        $f = IdentityTokens::fold($text);
        return $f === '' ? [] : array_values(array_filter(explode(' ', $f), 'strlen'));
    }

    /** @return list<string> the folded words of $text but its function words */
    private static function content(string $text): array
    {
        $f = self::list('function');
        return array_values(array_filter(self::words($text), static fn(string $w): bool => !isset($f[$w])));
    }

    /** True when a word is one of the reading's kind words, by its stem. @param array<string, true> $kind */
    private static function ofKind(string $w, array $kind): bool
    {
        return $kind !== [] && isset($kind[self::stem($w)]);
    }

    /** True when two folded words are one word by their stems ("cities" and "city", "ciudades" and "ciudad"). */
    private static function same(string $a, string $b): bool
    {
        return $a === $b || self::stem($a) === self::stem($b);
    }
}
