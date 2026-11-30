<?php
namespace App\Lib\Harvester\Understanding;

/**
 * The choices a request's reading makes where another reading would change the rows (app/Config/request_assumptions.json):
 * each what it chose, one to three alternatives, how much another answer would change the rows (its stakes), its impact (whether
 * it may be asked) and the question that settles it, in the request's language. The kinds are data; nothing here names a use case.
 *
 * One assumption, as kept on the reading (Assignment::$assumptions):
 *
 *   id            its handle ("counts-1"), stable while the search keeps it: a question's id, a plan card line's
 *   about         its kind (a key of the config: what a named thing is, what counts, the scope, what one row is, the place...)
 *   label         what it is about, in a few words ("Condition", "Retailers"; for a named thing, its name)
 *   chose         what the search plans with, in plain words: the reading's best guess, or the person's choice
 *   guess         the reading's best guess, once the person chose (what chose was before)
 *   alternatives  the other readings (at most max_alternatives)
 *   stakes        high, medium or low: how much another answer would change the rows, as the reading says (STAKES)
 *   impact        high when it may be asked: its kind's policy lets it be asked and it is a real choice (Impact, by rule)
 *   question      the question that settles it, in the request's language
 *   by            guess (the reading's) or person (an answer, or a choice changed on the plan card)
 *   ask           its place among the questions the search asks before it spends anything (1 to max_questions), absent when
 *                 it is not asked (Understander::assumptions decides: high impact, its stakes, not settled, room left)
 */
final class Assumptions
{
    /** Longest label, choice and question kept, in characters. */
    private const LABEL = 40;
    private const CHOICE = 120;
    private const QUESTION = 200;
    /** Most assumptions one reading keeps. */
    private const MAX_KEPT = 8;

    /** The handle an assumption's id takes: its kind and its number. */
    private const ID = '/^[a-z_]{1,20}-\d{1,2}$/';

    /** The policies a kind's `asks` may name (Impact): asked when open, asked when the request names no place, never. */
    public const POLICIES = ['open', 'unnamed', 'never'];

    /** The stakes the reading gives a choice, highest first: questions are asked in this order (an old reading's: medium). */
    public const STAKES = ['high', 'medium', 'low'];

    /** @var array{kinds: array<string, array{what: string, condition: bool, sets_kind: bool, asks: string}>, max_questions: int, max_alternatives: int}|null */
    private static ?array $config = null;

    /** @return array{kinds: array<string, array{what: string, condition: bool, sets_kind: bool, asks: string}>, max_questions: int, max_alternatives: int} */
    private static function config(): array
    {
        if (self::$config === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/request_assumptions.json'), true);
            $kinds = [];
            foreach ((array) ($j['kinds'] ?? []) as $k => $v) {
                if (is_string($k) && preg_match('/^[a-z_]{1,20}$/', $k) === 1 && is_array($v)) {
                    $asks = in_array($v['asks'] ?? null, self::POLICIES, true) ? (string) $v['asks'] : 'never';
                    $kinds[$k] = ['what' => trim((string) ($v['what'] ?? '')), 'condition' => ($v['condition'] ?? false) === true,
                        'sets_kind' => ($v['sets_kind'] ?? false) === true, 'asks' => $asks];
                }
            }
            self::$config = ['kinds' => $kinds, 'max_questions' => max(1, (int) ($j['max_questions'] ?? 3)),
                'max_alternatives' => max(1, min(Assignment::MAX_OPTIONS - 1, (int) ($j['max_alternatives'] ?? 3)))];
        }
        return self::$config;
    }

    /** @return array<string, array{what: string, condition: bool, sets_kind: bool, asks: string}> the kinds, in the order their questions are asked */
    public static function kinds(): array { return self::config()['kinds']; }

    /** Most questions a search asks before it plans, its reading's own question among them. */
    public static function maxQuestions(): int { return self::config()['max_questions']; }

    /** Most alternatives an assumption keeps (with its choice, at most Assignment::MAX_OPTIONS options). */
    public static function maxAlternatives(): int { return self::config()['max_alternatives']; }

    /** True when a choice of this kind is something every row must meet (folded into what makes a row count). */
    public static function isCondition(string $about): bool { return (self::kinds()[$about]['condition'] ?? false) === true; }

    /** True when a choice of this kind is what one row is: the person's choice becomes the reading's kind (unitKind, Assignment::ofKind). */
    public static function setsKind(string $about): bool { return (self::kinds()[$about]['sets_kind'] ?? false) === true; }

    /** When a choice of this kind is asked (one of POLICIES; 'never' for a kind the config does not list). */
    public static function policy(string $about): string { return self::kinds()[$about]['asks'] ?? 'never'; }

    /**
     * What the reading is told of its assumptions (AssignmentReader::system): that the person answers questions made from them
     * before any search runs, what they are about (the config's kinds), their stakes, and that they are written in the request's
     * language. Which of them are asked is the search's rule (Impact, Understander::assumptions).
     */
    public static function rules(): string
    {
        $kinds = [];
        foreach (self::kinds() as $k => $v) { $kinds[] = '"' . $k . '" (' . $v['what'] . ')'; }
        return 'assumptions: before anything is searched, the person answers up to ' . self::maxQuestions() . ' multiple-choice questions made '
            . 'from these, so the list gets the ask right. List each choice you make where the request leaves it open and another answer '
            . 'would change which rows count or what they hold: what counts and what does not, where, what to include or exclude, what a '
            . 'named thing is when you do not know it, which details matter most. Their kinds: ' . implode('; ', $kinds) . '. Give each the '
            . 'one kind that fits it best. For each: about (its kind), label (what it is about, one to three words; for a named thing, its '
            . 'name), chose (your best guess, in plain words), alternatives (one to ' . self::maxAlternatives() . ' other answers the person '
            . 'could mean, each in a few words and a real answer: never "other" or "something else", the person can always write their own), question (one short question that settles it; for a named thing you do not know, "What is '
            . '<name>?" with your guesses at what it is as chose and alternatives), stakes (high when another answer would change most of '
            . 'the rows, medium when some of them, low when few). List them highest stakes first. Write label, chose, alternatives and '
            . 'question in the request\'s language. Never one about how or where to search (sources, sites, directories, tools), never '
            . 'what value a column holds, never one the request already answers. '
            . 'clear: when the request leaves nothing to guess (it names what one row is, what counts and where, when that matters), list '
            . 'no assumption and say why in one sentence; empty when you list any.';
    }

    /**
     * The reading's assumptions, cleaned: a known kind, a label and a choice, the alternatives other than the choice (at
     * most max_alternatives), stakes one of STAKES (medium unless said), impact high or low as kept (low unless said:
     * Understander::assumptions sets it by rule), its place among the questions asked (ask: 1 and up), texts trimmed and capped,
     * a unique id each, in the kinds' order.
     * @return list<array<string, mixed>>
     */
    public static function clean(mixed $list): array
    {
        $t = static fn($v, int $max): string => is_scalar($v) ? self::shorten((string) preg_replace('/\s+/u', ' ', (string) $v), $max) : '';
        $kinds = self::kinds();
        $out = [];
        $ids = [];
        $seen = [];
        foreach (is_array($list) ? array_values($list) : [] as $x) {
            if (!is_array($x) || count($out) >= self::MAX_KEPT) { continue; }
            $about = $t($x['about'] ?? '', 20);
            $label = $t($x['label'] ?? '', self::LABEL);
            $chose = $t($x['chose'] ?? '', self::CHOICE);
            if (!isset($kinds[$about]) || $label === '' || $chose === '') { continue; }
            $key = $about . '|' . mb_strtolower($label);
            if (isset($seen[$key])) { continue; }
            $seen[$key] = true;
            $alts = [];
            foreach ((array) ($x['alternatives'] ?? []) as $alt) {
                $alt = $t($alt, self::CHOICE);
                if ($alt === '' || mb_strtolower($alt) === mb_strtolower($chose) || in_array(mb_strtolower($alt), array_map('mb_strtolower', $alts), true)) { continue; }
                $alts[] = $alt;
                if (count($alts) >= self::maxAlternatives()) { break; }
            }
            $id = is_string($x['id'] ?? null) && preg_match(self::ID, $x['id']) === 1 && !isset($ids[$x['id']]) ? $x['id'] : '';
            if ($id === '') {
                for ($n = 1; isset($ids[$about . '-' . $n]); $n++) {}
                $id = $about . '-' . $n;
            }
            $ids[$id] = true;
            $ask = $x['ask'] ?? null;
            $out[] = array_filter([
                'id' => $id, 'about' => $about, 'label' => $label, 'chose' => $chose,
                'guess' => ($x['by'] ?? null) === 'person' ? $t($x['guess'] ?? '', self::CHOICE) : '', 'alternatives' => $alts,
                'stakes' => in_array($x['stakes'] ?? null, self::STAKES, true) ? (string) $x['stakes'] : 'medium',
                'impact' => ($x['impact'] ?? null) === 'high' ? 'high' : 'low',
                'question' => $t($x['question'] ?? '', self::QUESTION),
                'by' => ($x['by'] ?? null) === 'person' ? 'person' : 'guess',
                // Its place among the questions asked (an old reading's true: asked, in the kinds' order).
                'ask' => is_int($ask) && $ask > 0 ? $ask : (!empty($ask) ? 1 : null),
            ], static fn($v): bool => $v !== null && $v !== '' && $v !== []);
        }
        // The kinds' order (a named thing, what counts, the scope, ...), as the plan card lists them.
        $order = array_flip(array_keys($kinds));
        usort($out, static fn(array $a, array $b): int => $order[$a['about']] <=> $order[$b['about']]);
        return $out;
    }

    /**
     * $list in the order its questions are asked: highest stakes first (STAKES), then the kinds' order, each group as listed.
     * @param list<array<string, mixed>> $list @return list<array<string, mixed>>
     */
    public static function byStakes(array $list): array
    {
        $stakes = array_flip(self::STAKES);
        $kinds = array_flip(array_keys(self::kinds()));
        $keyed = [];
        foreach (array_values($list) as $i => $x) {
            $keyed[] = [$stakes[$x['stakes'] ?? 'medium'] ?? 1, $kinds[$x['about'] ?? ''] ?? PHP_INT_MAX, $i, $x];
        }
        usort($keyed, static fn(array $a, array $b): int => [$a[0], $a[1], $a[2]] <=> [$b[0], $b[1], $b[2]]);
        return array_map(static fn(array $k): array => $k[3], $keyed);
    }

    /**
     * What one row is, as a choice about it names it, when it does: the words after a phrase at its start that says what one
     * row is (`unit_phrases`: "one row per individual agent", "une ligne par agence"), up to a clause's end or a word of
     * `unit_ends` ("one row per estate agency, with the agency name": estate agency); for a kind that sets what one row is
     * (`sets_kind`), the choice itself when it is a few words ("Individual agents": individual agent). Null when the choice
     * names no kind of row.
     *
     * @param array<string, mixed> $x an assumption
     */
    public static function unitKind(array $x): ?string
    {
        $choice = trim((string) ($x['chose'] ?? ''));
        if ($choice === '' || !self::isCondition((string) ($x['about'] ?? ''))) { return null; }
        $tokens = preg_split('/\s+/u', $choice) ?: [];
        $folded = array_map(static fn(string $t): string => \App\Lib\Harvester\Entity\IdentityTokens::fold($t), $tokens);
        $from = null;
        foreach (Impact::phrases('unit_phrases') as $p) {
            $words = explode(' ', $p);
            if (array_slice($folded, 0, count($words)) === $words) { $from = count($words); break; }
        }
        if ($from === null) {
            if (!self::setsKind((string) ($x['about'] ?? ''))) { return null; }
            $from = 0;
        }
        $ends = Impact::phrases('unit_ends');
        $kind = [];
        for ($i = $from; $i < count($tokens); $i++) {
            if ($kind !== [] && in_array($folded[$i], $ends, true)) { break; }
            $word = rtrim($tokens[$i], ',;:.');
            if (preg_match('/^[(\[]/u', $word) === 1) { break; }
            if ($word !== '') { $kind[] = $word; }
            if ($word !== $tokens[$i]) { break; }   // a clause ends with it
        }
        if ($kind === [] || count($kind) > 5) { return null; }
        // One row is one of them: the last word in the singular ("individual agents": individual agent).
        $last = array_pop($kind);
        $kind[] = preg_match('/^\p{Ll}+$/u', $last) === 1 ? \App\Lib\Harvester\Judge\KindCheck::singular($last) : $last;
        // An option written in sentence case ("Individual agents") names a kind as a kind is written: in lower case.
        if (preg_match('/^\p{Lu}\p{Ll}+$/u', $kind[0]) === 1) { $kind[0] = mb_strtolower($kind[0]); }
        return implode(' ', $kind);
    }

    /** The options an assumption's question offers: its choice first, then its alternatives. @return list<string> */
    public static function options(array $x): array
    {
        return array_slice([(string) ($x['chose'] ?? ''), ...array_map('strval', (array) ($x['alternatives'] ?? []))], 0, Assignment::MAX_OPTIONS);
    }

    /** The question that settles an assumption, as the search asks it. @return array{id: string, text: string, options: list<string>} */
    public static function question(array $x): array
    {
        return ['id' => (string) $x['id'], 'text' => (string) ($x['question'] ?? ''), 'options' => self::options($x)];
    }

    /**
     * The option the request states among $options (its words, less a part in brackets, as one run of the request's
     * words, each compared by its stem: "24 hours emergency vet" in "24 hour emergency vets"), when exactly one is; null for
     * none or more than one.
     *
     * @param list<string> $options
     */
    public static function stated(array $options, string $request): ?string
    {
        $words = static fn(string $t): array => array_map(Impact::stem(...), array_values(array_filter(explode(' ', \App\Lib\Harvester\Entity\IdentityTokens::fold($t)), 'strlen')));
        $req = $words($request);
        $in = static function (array $run) use ($req): bool {
            if ($run === []) { return false; }
            for ($i = 0; $i + count($run) <= count($req); $i++) {
                if (array_slice($req, $i, count($run)) === $run) { return true; }
            }
            return false;
        };
        $stated = [];
        foreach ($options as $o) {
            $head = trim((string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', (string) $o));
            if ($in($words($head))) { $stated[] = (string) $o; }
        }
        return count($stated) === 1 ? $stated[0] : null;
    }

    /**
     * The choices about what counts as they are folded into what makes a row count, after $read (the reading's own words:
     * "sold by a major retailer; New, Unlocked"): each such choice planned with (not one still asked) that $read does not
     * say already, every one of them in $max characters with $read: none is ever left out. When they do not fit, each is
     * shortened to its first clause, then each cut at a word to an equal share of the room, and the cut is logged (the
     * iPhone canary, 2026-11-24: its one guess about what counts was dropped whole at 200 characters, and a refurbished
     * seller stayed). '' when there is none.
     *
     * @param list<array<string, mixed>> $assumptions
     */
    public static function fold(string $read, array $assumptions, int $max): string
    {
        $read = rtrim(trim($read), '.; ');
        $add = [];
        foreach ($assumptions as $x) {
            if (!self::isCondition((string) ($x['about'] ?? '')) || !empty($x['ask'])) { continue; }
            $c = rtrim(trim((string) ($x['chose'] ?? '')), '.;');
            if ($c === '' || mb_stripos($read, $c) !== false || in_array($c, $add, true)) { continue; }
            $add[] = $c;
        }
        if ($add === []) { return ''; }
        $room = $max - mb_strlen($read) - ($read !== '' ? 2 : 0);
        $whole = implode(', ', $add);
        if (mb_strlen($whole) <= $room) { return $whole; }
        $part = implode(', ', array_map(self::firstClause(...), $add));
        if (mb_strlen($part) > $room) {
            $share = max(1, intdiv($room - 2 * (count($add) - 1), count($add)));
            $part = implode(', ', array_map(static fn(string $c): string => self::cut($c, $share), array_map(self::firstClause(...), $add)));
            if (mb_strlen($part) > $room) { $part = self::cut($part, max(0, $room)); }
        }
        error_log('SJ understanding: the choices about what counts were shortened to fit what makes a row count (' . mb_strlen($whole)
            . ' to ' . mb_strlen($part) . ' characters' . ($part === '' ? ', none left: the request\'s own words fill it' : '') . '): ' . $whole);
        return $part;
    }

    /** A choice's first clause (up to a comma, a semicolon or a bracket), when it keeps two words or more; else the choice. */
    private static function firstClause(string $c): string
    {
        $head = trim((string) preg_split('/\s*[,;(]\s*/u', $c, 2)[0]);
        return count(preg_split('/\s+/u', $head) ?: []) >= 2 ? $head : $c;
    }

    /** $s cut to at most $n characters (shorten()). */
    private static function cut(string $s, int $n): string
    {
        return self::shorten($s, $n);
    }

    /**
     * $s in at most $max characters, cut where a clause or a word ends and never inside a word (the iPhone canary,
     * 2026-11-24: its guess about what counts was cut at 120 characters to "... no carrier contract or trade-in. Any colou",
     * and so it read on the plan card and in what makes a row count): at the last end of a clause (".", ";", ":", "," or
     * "!" and "?" before a space, or a space before a bracket) in its second half, else at the last whole word, then without
     * trailing punctuation or a joining word left hanging ("Currys and"). Only a first word longer than $max is cut inside
     * it. As it is, trimmed, when it fits.
     */
    public static function shorten(string $s, int $max): string
    {
        $s = trim($s);
        if ($max <= 0) { return ''; }
        if (mb_strlen($s) <= $max) { return $s; }
        $head = mb_substr($s, 0, $max);
        $next = mb_substr($s, $max, 1);
        $min = intdiv($max, 2);
        if (preg_match('/^(.{' . $min . ',})(?:[.;:,!?]\s|\s[(\[])/su', $head . $next, $m) === 1) {
            $out = $m[1];
        } elseif (preg_match('/\s/u', $next) === 1) {
            $out = $head;
        } else {
            $space = mb_strrpos($head, ' ');
            $out = $space !== false && $space > 0 ? mb_substr($head, 0, $space) : $head;
        }
        $out = self::trimEnd($out);
        // A bracket left open ("stock sites (Unsplash, Pexels"): cut before it when that keeps half the room, else closed.
        foreach (['(' => ')', '[' => ']'] as $open => $close) {
            $at = self::unclosed($out, $open, $close);
            if ($at === null) { continue; }
            $before = self::trimEnd(mb_substr($out, 0, $at));
            if (mb_strlen($before) >= $min) { $out = $before; continue; }
            while (mb_strlen($out) + 1 > $max && ($space = mb_strrpos($out, ' ')) !== false && $space > $at) { $out = self::trimEnd(mb_substr($out, 0, $space)); }
            if (mb_strlen($out) + 1 <= $max && self::unclosed($out, $open, $close) !== null) { $out .= $close; }
        }
        return $out;
    }

    /** $s without trailing punctuation or a joining word left hanging ("and", "with", "de", "including"). */
    private static function trimEnd(string $s): string
    {
        $s = rtrim($s, " \t,;.:-(");
        $join = array_flip([...Impact::phrases('function'), ...Impact::phrases('includes'), ...Impact::phrases('widen')]);
        while (preg_match('/^(.+?)[\s,;:]+(\S+)$/su', $s, $m) === 1 && isset($join[\App\Lib\Harvester\Entity\IdentityTokens::fold($m[2])])) {
            $s = rtrim($m[1], " \t,;.:-(");
        }
        return $s;
    }

    /** Where the last bracket left open in $s starts (characters), null when every one is closed. */
    private static function unclosed(string $s, string $open, string $close): ?int
    {
        $stack = [];
        $chars = mb_str_split($s);
        foreach ($chars as $i => $c) {
            if ($c === $open) { $stack[] = $i; } elseif ($c === $close && $stack !== []) { array_pop($stack); }
        }
        return $stack === [] ? null : (int) end($stack);
    }

    /**
     * The choices as the planners are told them, one line each: "Condition: New (the person's answer)" or "Retailers: the
     * national chains (assumed: the best guess, shown on the plan)". None for a reading without assumptions.
     *
     * @param list<array<string, mixed>> $assumptions
     * @return list<string>
     */
    public static function lines(array $assumptions): array
    {
        $out = [];
        foreach ($assumptions as $x) {
            if (!empty($x['ask'])) { continue; }
            $out[] = $x['label'] . ': ' . $x['chose'] . (($x['by'] ?? '') === 'person' ? ' (the person\'s choice)' : ' (assumed: the best guess, shown on the plan)')
                . (self::isCondition((string) $x['about']) ? '; every row must meet it' : '');
        }
        return $out;
    }
}
