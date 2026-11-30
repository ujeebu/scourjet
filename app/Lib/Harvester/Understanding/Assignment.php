<?php
namespace App\Lib\Harvester\Understanding;

/**
 * What a search is for, stated before it is drafted (Understander): what ONE row is, as a kind of
 * thing a person can identify on a page without the request ("kind", never a relation such as
 * "competitor"), what makes a row in scope ("criteria"), the relation and named subject the request
 * states ("competitors" of "Name", kept for display), a one-line fact per named thing with the page
 * it came from, how sure the reading is and why, and, when it is unsure, the one question the
 * search waits with and the user's answer; and its assumptions (Assumptions): each choice it made where another reading
 * would change the rows, its open ones asked before anything is searched, looked up or spent, highest stakes first
 * (questions(): at most Assumptions::maxQuestions with its own question), the others planned with and shown on the plan card;
 * why it asks nothing when the request leaves nothing to guess (clear); and the names it looks up once the person answered
 * (lookupAfter), never before.
 *
 * Stored on the search as sources.understanding (toArray) and in the plan body; a search without
 * it is drafted as before.
 */
final class Assignment
{
    /** Longest kind, criteria (the reading's own words), question or answer kept, in characters. */
    private const MAX_TEXT = 200;
    /**
     * Longest what makes a row count once the choices about what counts are folded into it (folded()): the reading's own words
     * and room as long again for the choices, so a choice every row must meet always reaches the row checks (the iPhone
     * canary, 2026-11-24: "New units sold at the retailer's standard price, unlocked" was dropped at 200 and a refurbished
     * seller stayed). A person's own words on the plan card may be as long.
     */
    public const MAX_CRITERIA = 400;
    /** Options a question offers (the free text "something else" is the page's own). */
    public const MIN_OPTIONS = 2;
    public const MAX_OPTIONS = 4;

    /**
     * @param list<string> $kindSynonyms
     * @param list<array{name:string, fact:string, url:string, own_site?:bool}> $facts
     * @param list<string> $readings
     * @param ?array{text:string, options:list<string>} $question
     * @param list<string> $lookups the names the reading asked to look up
     * @param array{ai_calls?:int, credits?:float, llm_usd?:float, lookups?:int, reads?:int} $cost
     */
    public function __construct(
        public readonly string $kind,
        public readonly string $kindPlural = '',
        public readonly array $kindSynonyms = [],
        public readonly string $criteria = '',
        public readonly string $relation = '',
        public readonly string $subject = '',
        public readonly array $facts = [],
        public readonly string $confidence = 'low',
        public readonly string $reason = '',
        public readonly array $readings = [],
        public readonly ?array $question = null,
        public readonly ?string $answer = null,
        public readonly array $lookups = [],
        public readonly array $cost = [],
        public readonly bool $edited = false,
        /**
         * The side of the relation the rows are on (relation_direction): SAME_KIND (the subject's kind:
         * its competitors), OTHER_KIND (the other side: its customers, users, buyers), '' unsaid or side-dependent (suppliers).
         */
        public readonly string $direction = '',
        /** @var list<array<string, mixed>> the reading's assumptions (Assumptions::clean) */
        public readonly array $assumptions = [],
        /**
         * The person settled the reading (answered its questions about its assumptions, or changed one on the plan card): the
         * next planning plans with it as it is, with no reading again (Understander). Planned once, it is no longer set.
         */
        public readonly bool $settled = false,
        /** The end of $criteria made of the choices about what counts (Assumptions::fold): '' when none is folded in. */
        public readonly string $folded = '',
        /**
         * Where the rows themselves must be, as the reading says (row_places): country or region names; [] when the request
         * sets no place for the rows (a place it names only for an event, a venue or a topic); null on a reading made before
         * the field, the search location then standing for it (LocationRelevance::rowsPlace).
         * @var ?list<string>
         */
        public readonly ?array $rowPlaces = null,
        /** Why the reading asks nothing: the request leaves nothing to guess (the reading's words), '' when it asks. */
        public readonly string $clear = '',
        /**
         * The names the reading needs looked up and that wait for the person's answers (no web search before them): looked up
         * after the answers, those the answers left unclear only (unclear()). [] once looked up, or when there is none.
         * @var list<string>
         */
        public readonly array $lookupAfter = [],
        /** The language the request is written in, as the reading says it (a two-letter code), '' when it does not: its questions' card's. */
        public readonly string $language = '',
    ) {}

    /** How a reading's [] row places are stored: the rows may be anywhere (array_filter would drop an empty list). */
    public const ROWS_ANYWHERE = 'anywhere';

    /** The id of the reading's own question (kind, scope, side) among the questions a search waits on. */
    public const READING = 'reading';

    /** The parked change that gives relations their direction (app/Config/parked.json). */
    public const SWITCH = 'relation_direction';

    /** A relation whose rows are of the kind its subject is ("competitors of X"). */
    public const SAME_KIND = 'same_kind';

    /** A relation whose rows are of another kind than its subject ("customers, users, buyers of X"). */
    public const OTHER_KIND = 'other_kind';

    /** @var array<string, list<string>>|null the word lists of relation_words.json, lower-cased */
    private static ?array $lists = null;

    /** @return list<string> one list of app/Config/relation_words.json ('words', 'same_kind', 'other_kind'), lower-cased */
    private static function list(string $name): array
    {
        if (self::$lists === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/relation_words.json'), true);
            self::$lists = [];
            foreach (['words', self::SAME_KIND, self::OTHER_KIND, 'side_dependent', 'requester_words', 'buyer_verbs', 'seller_nouns', 'seller_verbs',
                'relative_words', 'relative_after_comma', 'subject_links', 'subject_links_before', 'phrase_stops', 'passive_words', 'asker_words'] as $k) {
                self::$lists[$k] = array_values(array_map('mb_strtolower', array_map('strval', (array) ($j[$k] ?? []))));
            }
            self::$sideQuestions = is_array($j['side_question'] ?? null) ? $j['side_question'] : [];
        }
        return self::$lists[$name] ?? [];
    }

    /** @var array<string, array<string, mixed>> the side question per language (relation_words.json side_question) */
    private static array $sideQuestions = [];

    /**
     * The words that state a relation to something named, never a kind of thing (app/Config/relation_words.json):
     * its `words`, and with the parked change relation_direction on its other-kind words too ("lead", "user", "buyer").
     * @return list<string>
     */
    public static function relationWords(): array
    {
        $words = self::list('words');
        return \App\Lib\Harvester\Parked::on(self::SWITCH)
            ? array_values(array_unique([...$words, ...self::list(self::SAME_KIND), ...self::list(self::OTHER_KIND), ...self::list('side_dependent')])) : $words;
    }

    /**
     * True when the phrase only states a relation ("competitor", "alternatives to X", "client of
     * X"): its head word (the last word before "of", "to", "for" or "like", else the last word) is
     * a relation word, in the singular or plural.
     */
    public static function isRelation(string $phrase): bool
    {
        if (!\App\Lib\Harvester\Parked::on(self::SWITCH)) { return self::headIn($phrase, self::list('words')); }
        // Relations always: the words as before, the same-kind words, and the asker's words among the other kind (lead, prospect).
        $always = [...self::list('words'), ...self::list(self::SAME_KIND), ...array_intersect(self::list(self::OTHER_KIND), self::list('requester_words'))];
        if (self::headIn($phrase, $always)) { return true; }
        // A word of another kind, or one whose side depends on the subject, is a common kind alone ("Distributors in Germany",
        // "Investors in fintech") and a relation only tied to a subject ("distributors of medical devices", "utilisateurs de X").
        return self::headIn($phrase, [...self::list(self::OTHER_KIND), ...self::list('side_dependent')]) && self::tied($phrase);
    }

    /** The phrase ties its head to a subject: a subject link after it ("of", "for", "de", "von"…), or one before it ("Xの顧客"). */
    private static function tied(string $phrase): bool
    {
        $p = ' ' . mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', $phrase)) . ' ';
        foreach (self::list('subject_links') as $l) {
            if ($l !== '' && str_contains($p, ' ' . $l . ' ')) { return true; }
        }
        foreach (self::list('subject_links_before') as $l) {
            if ($l !== '' && mb_strpos(trim($p), $l) > 0) { return true; }
        }
        return false;
    }

    /**
     * The direction of the relation a phrase states (relation_direction on): SAME_KIND ("competitors of
     * X": rows of X's kind), OTHER_KIND ("customers of X", "leads", "users of X": rows of another kind
     * than X), or null when it states none or the switch is off.
     */
    public static function direction(string $phrase): ?string
    {
        if (!\App\Lib\Harvester\Parked::on(self::SWITCH)) { return null; }
        if (self::headIn($phrase, self::list(self::OTHER_KIND))) { return self::OTHER_KIND; }
        if (self::headIn($phrase, self::list(self::SAME_KIND))) { return self::SAME_KIND; }
        return null;
    }

    /**
     * The side of its subject the request's own words put the rows on (relation_direction on): OTHER_KIND when they buy,
     * use or need it ("customers of X", "users that need X", "companies using X"), SAME_KIND when they are of its kind or sell
     * it ("competitors of X", "X providers", "companies selling X"), null when the words say neither ("leads in the X market":
     * a lead is the person asking's, never the subject's) or the switch is off. Words of relation_words.json, any language.
     */
    public static function statedSide(string $request): ?string
    {
        if (!\App\Lib\Harvester\Parked::on(self::SWITCH)) { return null; }
        return self::readSide($request)['side'];
    }

    /**
     * The row's noun as the request writes it (its first phrase's head: "Empresas", "Contacts", "leads"), '' when the
     * request has none the engine can tell (relation_direction on: the side question names the rows by it).
     */
    public static function rowNoun(string $request): string
    {
        return self::readSide($request)['noun'];
    }

    /**
     * What the words attached to the rows say of their side (statedSide()): only the head noun of the request's first
     * phrase and the verbs of its first relative clause, or of a participle right after a noun, count. A seller noun or a
     * same-kind word at the head wins; an other-kind word holds unless a seller verb attaches too; a word whose side depends
     * on the subject, both sides, or none say nothing (null: the engine asks).
     *
     * @return array{side: ?string, noun: string}
     */
    private static function readSide(string $request): array
    {
        // An aside in brackets ("(emails preferably or LinkedIn profiles)") says what to collect, never who the rows are.
        $text = mb_strtolower((string) preg_replace('/\([^)]*\)|\[[^\]]*\]/u', ' ', $request));
        if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $text) === 1) {
            return ['side' => self::unspacedSide($text), 'noun' => ''];
        }
        $tokens = preg_split('/\s+/u', trim((string) preg_replace(['/[,;:]+/u', '/[^\p{L}\p{N}\s,]+/u'], [' , ', ' '], $text)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $in = static function (string $t, array $words): bool {
            foreach ($words as $w) {
                if ($w !== '' && ($t === $w || $t === $w . 's' || $t === $w . 'es' || (str_ends_with($w, 'y') && $t === mb_substr($w, 0, -1) . 'ies'))) { return true; }
            }
            return false;
        };
        $relative = self::list('relative_words');
        $afterComma = self::list('relative_after_comma');
        $stops = self::list('phrase_stops');
        // The first phrase: up to a comma, a relative word or a word that places or qualifies the rows ("in", "around", "liées").
        $end = count($tokens);
        foreach ($tokens as $i => $t) {
            if ($i > 0 && ($t === ',' || in_array($t, $relative, true) || in_array($t, $stops, true))) { $end = $i; break; }
        }
        $requester = self::list('requester_words');
        $nounLists = [self::SAME_KIND => [...self::list(self::SAME_KIND), ...self::list('seller_nouns')], self::OTHER_KIND => self::list(self::OTHER_KIND),
            'ask' => self::list('side_dependent')];
        $nounSide = null;
        $noun = '';
        // A word of another kind, or one whose side depends on the subject, says a side only tied to a subject ("users of X"):
        // alone it is a common kind ("Distributors in Germany", "Investors in fintech"). The words relations always are say it.
        $always = [...self::list('words'), ...self::list('requester_words')];
        $tied = self::tied(implode(' ', array_slice($tokens, 0, $end)));
        for ($i = 0; $i < $end; $i++) {
            $t = $tokens[$i];
            if ($in($t, $requester)) { $noun = $noun !== '' ? $noun : $t; continue; }   // the asker's: the phrase's next noun says the side
            foreach ($nounLists as $side => $words) {
                if (!$in($t, $words)) { continue; }
                $noun = $noun !== '' ? $noun : $t;
                if ($side === self::SAME_KIND || $tied || $in($t, $always)) { $nounSide = $side; }
                break 2;
            }
        }
        if ($noun === '') {
            // The head as written: the first phrase's last word before a subject link ("Empresas", "Unternehmen").
            $links = self::list('subject_links');
            $head = [];
            foreach (array_slice($tokens, 0, $end) as $t) { if (in_array($t, $links, true)) { break; } $head[] = $t; }
            // Only a short phrase's (a noun and its qualifiers): a longer one is a sentence whose head the engine cannot tell.
            $noun = count($head) <= 3 ? (string) end($head) : '';
            if (in_array($noun, self::list('asker_words'), true) || mb_strlen($noun) < 3 || preg_match('/\d/u', $noun) === 1) { $noun = ''; }
        }
        // The verbs attached to the rows: the first relative clause ("that use X", ", die X nutzen"), or a participle right after a
        // noun ("companies using X"), whichever comes first; never a verb the person asking says ("I need", "to buy").
        $buyer = self::list('buyer_verbs');
        $seller = self::list('seller_verbs');
        $passive = self::list('passive_words');
        $asker = self::list('asker_words');
        $verbs = [];
        $n = count($tokens);
        for ($i = 1; $i < $n && $verbs === []; $i++) {
            $t = $tokens[$i];
            $rel = in_array($t, $relative, true) || (in_array($t, $afterComma, true) && $tokens[$i - 1] === ',');
            if ($rel) {
                for ($k = $i + 1; $k < $n && $tokens[$k] !== ',' && !in_array($tokens[$k], $relative, true); $k++) {
                    if (in_array($tokens[$k + 1] ?? '', $passive, true)) { continue; }
                    if (in_array($tokens[$k], $buyer, true)) { $verbs[self::OTHER_KIND] = true; }
                    if (in_array($tokens[$k], $seller, true)) { $verbs[self::SAME_KIND] = true; }
                }
                if ($verbs === []) { break; }   // the first relative clause says no side: none later attaches to the rows
                continue;
            }
            $participle = preg_match('/(?:ing|ant|ando|iendo|endo)$/u', $t) === 1;
            $prev = $tokens[$i - 1];
            if ($participle && $prev !== ',' && !in_array($prev, $asker, true) && !in_array($tokens[$i + 1] ?? '', $passive, true)) {
                if (in_array($t, $buyer, true)) { $verbs[self::OTHER_KIND] = true; }
                if (in_array($t, $seller, true)) { $verbs[self::SAME_KIND] = true; }
            }
        }
        $side = match (true) {
            $nounSide === self::SAME_KIND => self::SAME_KIND,
            $nounSide === 'ask' => null,
            $nounSide === self::OTHER_KIND => isset($verbs[self::SAME_KIND]) ? null : self::OTHER_KIND,
            count($verbs) === 1 => (string) array_key_first($verbs),
            default => null,
        };
        return ['side' => $side, 'noun' => $noun];
    }

    /** A request in a script written without spaces: its side words are found inside it; both sides, or none, say nothing. */
    private static function unspacedSide(string $text): ?string
    {
        $has = static function (array $words) use ($text): bool {
            foreach ($words as $w) { if ($w !== '' && str_contains($text, $w)) { return true; } }
            return false;
        };
        if ($has(self::list('side_dependent'))) { return null; }
        $same = $has([...self::list(self::SAME_KIND), ...self::list('seller_nouns'), ...self::list('seller_verbs')]);
        $other = $has(array_diff([...self::list(self::OTHER_KIND), ...self::list('buyer_verbs')], self::list('requester_words')));
        return $same === $other ? null : ($same ? self::SAME_KIND : self::OTHER_KIND);
    }

    /**
     * The side question in the request's language (relation_words.json side_question: its script, else the language whose
     * marks it has most, else English), naming the rows by the request's own noun and the subject.
     *
     * @return array{text: string, options: list<string>}
     */
    public static function sideQuestion(string $request, string $subject): array
    {
        self::list('words');
        $qs = self::$sideQuestions;
        $lang = \App\Lib\Harvester\Language\LanguageGuess::of($request);
        $lang = $lang !== null ? \App\Lib\Harvester\Language\LanguageGuess::primary($lang) : null;
        if ($lang === null || !isset($qs[$lang])) {
            $words = preg_split('/[^\p{L}]+/u', mb_strtolower($request), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $best = 0;
            $lang = 'en';
            foreach ($qs as $l => $q) {
                $hits = count(array_intersect($words, array_map('mb_strtolower', (array) ($q['marks'] ?? []))));
                if ($hits > $best) { $best = $hits; $lang = (string) $l; }
            }
        }
        $q = (array) ($qs[$lang] ?? $qs['en'] ?? []);
        $noun = self::rowNoun($request);
        $default = (string) ($q['noun'] ?? 'companies');
        $isRequester = false;
        foreach (self::list('requester_words') as $w) { if ($noun === $w || $noun === $w . 's') { $isRequester = true; } }
        $noun = $noun === '' || $isRequester || mb_strtolower($default) === $noun ? $default : $noun;
        $text = strtr((string) ($q['text'] ?? 'Do you want {noun} that buy or use {subject}, or {noun} that sell it?'),
            ['{noun}' => $noun, '{subject}' => $subject !== '' ? $subject : 'it']);
        $options = array_values(array_map('strval', (array) ($q['options'] ?? ['Buyers: they use or need it', 'Sellers: they offer it'])));
        return ['text' => $text, 'options' => $options];
    }

    /** @param list<string> $words */
    private static function headIn(string $phrase, array $words): bool
    {
        $p = mb_strtolower(trim($phrase));
        if ($p === '') { return false; }
        if (\App\Lib\Harvester\Parked::on(self::SWITCH)) {
            // A phrase in a script written without spaces ends with its head ("テスラの顧客"); a subject link in any language ends it.
            if (preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', $p) === 1) {
                foreach ($words as $w) { if ($w !== '' && str_ends_with($p, $w)) { return true; } }
            }
            $links = implode('|', array_map(static fn(string $l): string => preg_quote($l, '/'), array_filter(self::list('subject_links'), static fn(string $l): bool => mb_strlen($l) > 1)));
            $p = (string) preg_replace('/^(.*?)\s+(?:' . $links . ')\s+.*$/u', '$1', str_replace(["'", '’'], ' ', $p));
        }
        $head = preg_split('/\s+(?:of|to|for|like|vs|versus)\s+/u', $p, 2)[0] ?? $p;
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $head, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $last = (string) end($parts);
        if ($last === '') { return false; }
        foreach ($words as $w) {
            if ($last === $w || $last === $w . 's' || $last === $w . 'es' || ($w !== '' && str_ends_with($w, 'y') && $last === substr($w, 0, -1) . 'ies')) { return true; }
        }
        return false;
    }

    /** The kind is said, and is a kind of thing rather than a relation: the drafter can use it. */
    public function usable(): bool
    {
        return trim($this->kind) !== '' && !self::isRelation($this->kind);
    }

    /**
     * The search waits with its question: not answered yet, the reading is unsure (low confidence,
     * or a kind that is only a relation), and the question has 2 to 4 options. Never when the
     * reading is confident or only assumes a detail (medium: its readings are shown on the plan for
     * the user to confirm, the search is not held for them), never twice (an answer ends it).
     */
    public function asks(): bool
    {
        if ($this->answer !== null || $this->question === null) { return false; }
        $unsure = $this->confidence === 'low' || !$this->usable();
        $n = count($this->question['options'] ?? []);
        return $unsure && trim((string) ($this->question['text'] ?? '')) !== '' && $n >= self::MIN_OPTIONS && $n <= self::MAX_OPTIONS;
    }

    /**
     * The option of the question the request already states (null: none, or more than one): its
     * words, less a part in brackets, as one run of the request's words ("iPhone 17 Pro 256GB (Pro
     * model)" in "iPhone 17 Pro 256GB prices"), and no other option's. The request then settles the
     * question: there is nothing to ask.
     */
    public function statedOption(string $request): ?string
    {
        return Assumptions::stated(array_map('strval', (array) ($this->question['options'] ?? [])), $request);
    }

    /**
     * The questions the search waits on before it plans, in the order they are asked: the reading's own question when it asks
     * (asks(), id READING), then each assumption it asks in its place (Understander::assumptions: high impact, highest stakes
     * first, not settled), at most Assumptions::maxQuestions in all. Each question's first option is the reading's best guess.
     * [] when it asks nothing.
     *
     * @return list<array{id: string, text: string, options: list<string>}>
     */
    public function questions(): array
    {
        $out = [];
        if ($this->asks()) {
            $out[] = ['id' => self::READING, 'text' => (string) $this->question['text'], 'options' => array_slice(array_map('strval', $this->question['options']), 0, self::MAX_OPTIONS)];
        }
        $asked = array_values(array_filter($this->assumptions, static fn(array $x): bool => !empty($x['ask']) && trim((string) ($x['question'] ?? '')) !== ''));
        usort($asked, static fn(array $a, array $b): int => (int) $a['ask'] <=> (int) $b['ask']);
        foreach ($asked as $x) {
            if (count($out) < Assumptions::maxQuestions()) { $out[] = Assumptions::question($x); }
        }
        return $out;
    }

    /**
     * The names to look up now the person has answered (lookupAfter): those the answers left unclear. A name is clear once the
     * person answered the question about what it is: an assumption about a named thing (its label or question names it) they
     * chose. With "Use your best guesses" none is answered, so each is looked up.
     *
     * @return list<string>
     */
    public function unclear(): array
    {
        $said = [];
        foreach ($this->assumptions as $x) {
            if (($x['by'] ?? 'guess') === 'person' && ($x['about'] ?? '') === 'name') { $said[] = (string) $x['label'] . ' ' . (string) ($x['question'] ?? ''); }
        }
        return array_values(array_filter($this->lookupAfter, static function (string $n) use ($said): bool {
            foreach ($said as $t) { if (mb_stripos($t, $n) !== false) { return false; } }
            return true;
        }));
    }

    /**
     * True when the person's answers change what a named thing is from the reading's guess (an assumption about a named thing
     * they chose otherwise than its best guess): the reading is made again with their answers before the search plans, so what
     * one row is follows them.
     */
    public function renamed(): bool
    {
        foreach ($this->assumptions as $x) {
            if (($x['by'] ?? 'guess') !== 'person' || ($x['about'] ?? '') !== 'name') { continue; }
            $guess = trim((string) ($x['guess'] ?? ''));
            if ($guess !== '' && mb_strtolower($guess) !== mb_strtolower(trim((string) $x['chose']))) { return true; }
        }
        return false;
    }

    /** The search waits before it plans: the reading asks one question or more (questions()). */
    public function waits(): bool
    {
        return $this->questions() !== [];
    }

    /**
     * The search's pending entry for $questions (PlanWorkflow): `question`, the first one's text and options, as a search
     * waiting on one question always kept it; and `questions`, every question with its id, when there are several or one
     * is about an assumption (a search waiting on its reading's one question keeps only `question`, as before).
     *
     * @param non-empty-list<array{id: string, text: string, options: list<string>}> $questions
     * @return array{question: array{text: string, options: list<string>}, questions?: list<array{id: string, text: string, options: list<string>}>}
     */
    public static function pendingOf(array $questions): array
    {
        $first = $questions[0];
        $out = ['question' => ['text' => $first['text'], 'options' => array_slice($first['options'], 0, self::MAX_OPTIONS)]];
        if (count($questions) > 1 || $first['id'] !== self::READING) { $out['questions'] = array_values($questions); }
        return $out;
    }

    /**
     * The questions a search waits on (its pending entry): `questions` when it has them, else its one `question` as the
     * reading's own (id READING). [] when it waits on none.
     *
     * @return list<array{id: string, text: string, options: list<string>}>
     */
    public static function pendingQuestions(array $pending): array
    {
        $out = [];
        foreach (is_array($pending['questions'] ?? null) ? $pending['questions'] : [] as $q) {
            if (!is_array($q) || !is_string($q['id'] ?? null) || trim((string) ($q['text'] ?? '')) === '') { continue; }
            $out[] = ['id' => $q['id'], 'text' => trim((string) $q['text']), 'options' => array_values(array_map('strval', array_slice((array) ($q['options'] ?? []), 0, self::MAX_OPTIONS)))];
        }
        if ($out === [] && is_array($pending['question'] ?? null)) {
            $out[] = ['id' => self::READING, 'text' => trim((string) ($pending['question']['text'] ?? '')),
                'options' => array_values(array_map('strval', array_slice((array) ($pending['question']['options'] ?? []), 0, self::MAX_OPTIONS)))];
        }
        return $out;
    }

    /**
     * The answers to the questions a search waits on, by question id: $answers by id, or in the questions' order (a list); each
     * an option or the person's own words, one line, at most MAX_TEXT characters. A question without an answer is left out
     * (it is planned with its best guess).
     *
     * @param array<int|string, mixed> $answers
     * @return array<string, string>
     */
    public static function answersFor(array $pending, array $answers): array
    {
        $out = [];
        foreach (self::pendingQuestions($pending) as $i => $q) {
            $v = $answers[$q['id']] ?? (array_is_list($answers) ? ($answers[$i] ?? null) : null);
            $v = is_scalar($v) ? Assumptions::shorten((string) preg_replace('/\s+/u', ' ', (string) $v), self::MAX_TEXT) : '';
            if ($v !== '') { $out[$q['id']] = $v; }
        }
        return $out;
    }

    /**
     * The reading with the person's answers ($byId, answersFor()): the reading's own question answered as it always was
     * (`answer`, read again with it), each assumption answered becomes the person's choice; none is asked again, an
     * assumption left unanswered keeps its best guess. Without the reading's own question among them the reading is
     * settled (no reading again: Understander).
     *
     * @param array<string, string> $byId
     * @param ?array{text: string, options: list<string>} $asked the reading's own question as the search asked it
     */
    public function answered(array $byId, ?array $asked = null): self
    {
        $assumptions = [];
        $unit = null;
        $units = [];
        foreach ($this->assumptions as $x) {
            $a = trim((string) ($byId[(string) $x['id']] ?? ''));
            $assumptions[] = $a !== '' ? self::chose($x, $a) : ['ask' => null] + $x;
            if ($a !== '' && ($u = Assumptions::unitKind(end($assumptions))) !== null) { $unit = $u; $units = self::units(end($assumptions)); }
        }
        $patch = ['assumptions' => $assumptions, 'readings' => []];
        if (isset($byId[self::READING])) {
            $patch += ['answer' => $byId[self::READING], 'question' => $asked ?? $this->question];
        } else {
            $patch += ['settled' => true, 'question' => null, 'confidence' => $this->usable() && $this->confidence === 'low' ? 'medium' : $this->confidence];
        }
        return $this->with($patch)->ofKind($unit, $units)->folded();
    }

    /**
     * The reading with $kind as what one row is, when a choice about what one row is names it (Assumptions::unitKind: "one row
     * per individual agent"): the kind, with the old kind's plural and other nouns dropped, and the old kind in the reading's
     * own words of what makes a row count written as the new one, so the kind and what makes a row count never contradict (a
     * canary, 2026-11-24: the answer "one row per individual ..." changed what makes a row count and left the kind of a
     * practice). The old kind is rewritten only where it stands alone: never inside the new kind that holds it, nor inside
     * another reading of what one row is ($units: the choice's options, "individual X" when "X location" is chosen), so no word
     * is doubled ("individual individual X") and no other reading is made a new one ("individual X location"). As it is for
     * null, or the kind it has.
     *
     * @param list<string> $units the kinds the choice's options name (units()), kept as they are written
     */
    public function ofKind(?string $kind, array $units = []): self
    {
        $kind = $kind !== null ? trim($kind) : '';
        if ($kind === '' || mb_strtolower($kind) === mb_strtolower($this->kind)) { return $this; }
        $read = $this->criteriaRead();
        if ($this->kind !== '') {
            // Kept as written: the new kind and the options' kinds that hold the old one ("individual X" holds "X"), longest first.
            $word = static fn(string $w): string => '(?<![\p{L}\p{N}])' . preg_quote($w, '/') . '(?![\p{L}\p{N}])';
            $keep = array_values(array_filter(array_unique([$kind, ...$units]), fn(string $u): bool => mb_strtolower($u) !== mb_strtolower($this->kind)
                && preg_match('/' . $word($this->kind) . '/iu', $u) === 1));
            usort($keep, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
            $parts = $keep !== [] ? (preg_split('/(' . implode('|', array_map($word, $keep)) . ')/iu', $read, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$read]) : [$read];
            foreach ($parts as $i => $part) {
                if ($i % 2 === 1) { continue; }
                $parts[$i] = (string) preg_replace_callback('/(?<![\p{L}\p{N}])(?:(an?)\s+)?' . preg_quote($this->kind, '/') . '(?![\p{L}\p{N}])/iu',
                    static fn(array $m): string => ($m[1] ?? '') !== '' ? (preg_match('/^[aeiou]/iu', $kind) === 1 ? 'an' : 'a') . ' ' . $kind : $kind, $part);
            }
            $read = implode('', $parts);
        }
        return $this->with(['kind' => Assumptions::shorten($kind, 80), 'kind_plural' => '', 'kind_synonyms' => [], 'criteria' => $read, 'folded' => '']);
    }

    /** True when the reading has an assumption of this id. */
    public function hasAssumption(string $id): bool
    {
        foreach ($this->assumptions as $x) { if ($x['id'] === $id) { return true; } }
        return false;
    }

    /**
     * The reading with assumption $id chosen by the person ($choice: one of its options or their own words), settled so the
     * search plans again with it and no reading again (the plan card's Assumed line).
     */
    public function choosing(string $id, string $choice): self
    {
        $assumptions = array_map(static fn(array $x): array => $x['id'] === $id ? self::chose($x, $choice) : $x, $this->assumptions);
        $unit = null;
        $units = [];
        foreach ($assumptions as $x) { if ($x['id'] === $id) { $unit = Assumptions::unitKind($x); $units = self::units($x); } }
        return $this->with(['assumptions' => $assumptions, 'settled' => true])->ofKind($unit, $units)->folded();
    }

    /** The kinds of row an assumption's options name (Assumptions::unitKind of each). @return list<string> */
    private static function units(array $x): array
    {
        $out = [];
        foreach (Assumptions::options($x) as $o) {
            $u = Assumptions::unitKind(['chose' => $o] + $x);
            if ($u !== null) { $out[] = $u; }
        }
        return $out;
    }

    /** Assumption $x as the person chose it: $choice planned with, what it was before kept among its alternatives. @return array<string, mixed> */
    private static function chose(array $x, string $choice): array
    {
        $alts = array_values(array_filter([(string) $x['chose'], ...array_map('strval', (array) ($x['alternatives'] ?? []))],
            static fn(string $o): bool => mb_strtolower($o) !== mb_strtolower($choice)));
        return ['chose' => $choice, 'by' => 'person', 'ask' => null, 'guess' => ($x['by'] ?? 'guess') === 'person' ? (string) ($x['guess'] ?? '') : (string) $x['chose'],
            'alternatives' => array_slice($alts, 0, Assumptions::maxAlternatives())] + $x;
    }

    /** The reading with its choices about what counts folded into what makes a row count (Assumptions::fold), from its own words. */
    public function folded(): self
    {
        $read = $this->criteriaRead();
        $part = Assumptions::fold($read, $this->assumptions, self::MAX_CRITERIA);
        $base = rtrim($read, '.; ');
        $criteria = $part === '' ? $read : ($base !== '' ? $base . '; ' : '') . $part;
        if ($criteria === $this->criteria && $part === $this->folded) { return $this; }
        return $this->with(['criteria' => $criteria, 'folded' => $part]);
    }

    /** What makes a row count in the reading's own words: $criteria without the choices folded into it. */
    public function criteriaRead(): string
    {
        if ($this->folded === '' || !str_ends_with($this->criteria, $this->folded)) { return $this->criteria; }
        return rtrim(mb_substr($this->criteria, 0, mb_strlen($this->criteria) - mb_strlen($this->folded)), '; ');
    }

    /** The assumptions planned with as the reading's best guess (the plan card's Assumed line). @return list<array<string, mixed>> */
    public function assumed(): array
    {
        return array_values(array_filter($this->assumptions, static fn(array $x): bool => ($x['by'] ?? 'guess') !== 'person' && empty($x['ask'])));
    }

    /** The assumptions the person chose (answers, choices changed on the plan card). @return list<array<string, mixed>> */
    public function chosen(): array
    {
        return array_values(array_filter($this->assumptions, static fn(array $x): bool => ($x['by'] ?? 'guess') === 'person'));
    }

    /** "Looking for: <kind>, <criteria>." with each fact after it, as the plan review and Details show it. */
    public function lookingFor(): string
    {
        return 'Looking for: ' . $this->kind . ($this->criteria !== '' ? ', ' . rtrim($this->criteria, '. ') : '') . '.';
    }

    /** "<relation> of <subject>" for display ("competitors of Name"), '' when the request states none. */
    public function relationPhrase(): string
    {
        if ($this->relation === '' || $this->subject === '') { return ''; }
        return $this->relation . ' of ' . $this->subject;
    }

    /** The own-site hosts the facts came from (a fact read on the subject's own site). @return list<string> */
    public function ownHosts(): array
    {
        $out = [];
        foreach ($this->facts as $f) {
            if (empty($f['own_site'])) { continue; }
            $h = strtolower((string) parse_url((string) $f['url'], PHP_URL_HOST));
            $h = (string) preg_replace('/^www\./', '', $h);
            if ($h !== '' && !in_array($h, $out, true)) { $out[] = $h; }
        }
        return $out;
    }

    public function with(array $patch): self
    {
        $a = array_replace($this->toArray(), $patch);
        return self::fromArray($a) ?? $this;
    }

    /** @return array<string,mixed> as stored on the search (sources.understanding) and the plan */
    public function toArray(): array
    {
        return array_filter([
            'kind' => $this->kind, 'kind_plural' => $this->kindPlural, 'kind_synonyms' => $this->kindSynonyms,
            'criteria' => $this->criteria, 'relation' => $this->relation, 'subject' => $this->subject, 'facts' => $this->facts,
            'confidence' => $this->confidence, 'reason' => $this->reason, 'readings' => $this->readings,
            'question' => $this->question, 'answer' => $this->answer, 'lookups' => $this->lookups, 'cost' => $this->cost,
            'edited' => $this->edited ?: null, 'direction' => $this->direction,
            'assumptions' => $this->assumptions, 'settled' => $this->settled ?: null, 'folded' => $this->folded,
            'row_places' => $this->rowPlaces === [] ? self::ROWS_ANYWHERE : $this->rowPlaces,
            'clear' => $this->clear, 'lookup_after' => $this->lookupAfter, 'language' => $this->language,
        ], static fn($v) => $v !== null && $v !== '' && $v !== []);
    }

    /** A stored or answered reading, cleaned (texts trimmed and capped, lists of strings); null when it says no kind and asks nothing. */
    public static function fromArray(mixed $a): ?self
    {
        if (!is_array($a)) { return null; }
        // Texts kept to their room where a clause or a word ends, never inside a word (Assumptions::shorten); a url as it is.
        $t = static fn($v, int $max = self::MAX_TEXT): string => is_scalar($v) ? Assumptions::shorten((string) preg_replace('/\s+/u', ' ', (string) $v), $max) : '';
        $raw = static fn($v, int $max): string => is_scalar($v) ? mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $max) : '';
        $list = static fn($v, int $n, int $max = 80): array => array_values(array_unique(array_slice(array_filter(array_map(static fn($x) => $t($x, $max), (array) $v), static fn(string $s): bool => $s !== ''), 0, $n)));
        $facts = [];
        foreach ((array) ($a['facts'] ?? []) as $f) {
            if (!is_array($f)) { continue; }
            $name = $t($f['name'] ?? '', 80);
            $fact = $t($f['fact'] ?? '');
            $url = $raw($f['url'] ?? '', 500);
            if ($name === '' || $fact === '' || !preg_match('#^https?://#i', $url)) { continue; }
            $facts[] = ['name' => $name, 'fact' => $fact, 'url' => $url] + (!empty($f['own_site']) ? ['own_site' => true] : []);
        }
        $q = null;
        if (is_array($a['question'] ?? null)) {
            $text = $t($a['question']['text'] ?? '');
            $opts = $list($a['question']['options'] ?? [], self::MAX_OPTIONS + 2, 80);
            if ($text !== '' && $opts !== []) { $q = ['text' => $text, 'options' => array_slice($opts, 0, self::MAX_OPTIONS + 2)]; }
        }
        $confidence = in_array($a['confidence'] ?? null, ['high', 'medium', 'low'], true) ? (string) $a['confidence'] : 'low';
        $answer = isset($a['answer']) && $t($a['answer']) !== '' ? $t($a['answer']) : null;
        $kind = $t($a['kind'] ?? '', 80);
        if ($kind === '' && $q === null) { return null; }
        $cost = [];
        foreach (['ai_calls' => 'int', 'lookups' => 'int', 'reads' => 'int', 'credits' => 'float', 'llm_usd' => 'float'] as $k => $type) {
            if (isset($a['cost'][$k]) && is_numeric($a['cost'][$k])) { $cost[$k] = $type === 'int' ? (int) $a['cost'][$k] : round((float) $a['cost'][$k], 4); }
        }
        $criteria = $t($a['criteria'] ?? '', self::MAX_CRITERIA);
        // The choices folded into what makes a row count, kept while it still ends with them (a person who rewrote it on the
        // plan wrote words of their own).
        $folded = $t($a['folded'] ?? '', self::MAX_CRITERIA);
        $folded = $folded !== '' && str_ends_with($criteria, $folded) ? $folded : '';
        // The reading's own words are kept to MAX_TEXT, as always; the choices folded in and a person's own words to MAX_CRITERIA.
        if ($folded === '' && empty($a['edited'])) { $criteria = Assumptions::shorten($criteria, self::MAX_TEXT); }
        return new self(
            $kind, $t($a['kind_plural'] ?? '', 80), $list($a['kind_synonyms'] ?? [], 3), $criteria,
            $t($a['relation'] ?? '', 60), $t($a['subject'] ?? '', 80), $facts, $confidence, $t($a['reason'] ?? ''),
            $list($a['readings'] ?? [], self::MAX_OPTIONS), $q, $answer, $list($a['lookups'] ?? [], 2), $cost, !empty($a['edited']),
            in_array($a['direction'] ?? null, [self::SAME_KIND, self::OTHER_KIND], true) ? (string) $a['direction'] : '',
            Assumptions::clean($a['assumptions'] ?? []), !empty($a['settled']), $folded,
            match (true) {
                ($a['row_places'] ?? null) === self::ROWS_ANYWHERE => [],
                is_array($a['row_places'] ?? null) => $list($a['row_places'], 10, 80),
                default => null,
            },
            $t($a['clear'] ?? ''), $list($a['lookup_after'] ?? [], Understander::MAX_LOOKUPS),
            is_string($a['language'] ?? null) && preg_match('/^[A-Za-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})?$/', trim($a['language'])) === 1
                ? \App\Lib\Harvester\Language\LanguageGuess::primary($a['language']) : '',
        );
    }

    /**
     * The drafted sources with the assignment applied: what one row is is the kind (entity_type, and
     * entity_terms the kind's plural and other nouns, with the words per language the draft gave),
     * the search terms that do not name the subject come first (a category query is added from the
     * kind's plural when the draft wrote none), the subject's own site is never a source
     * (exclude_hosts), and the reading itself is kept (understanding) for the plan review.
     *
     * @param array<string,mixed> $sources
     * @param list<string> $languageWords the entity words of the draft's other languages (ConfigDatasetSynthesizer::languageEntityWords)
     * @return array<string,mixed>
     */
    public function applyToSources(array $sources, array $languageWords = []): array
    {
        if (!$this->usable()) { return $sources; }
        $sources['entity_type'] = $this->kind;
        $terms = array_values(array_unique(array_filter([$this->kindPlural, ...$this->kindSynonyms, ...$languageWords],
            static fn($w): bool => is_string($w) && trim($w) !== '' && !self::isRelation($w))));
        if ($terms !== []) { $sources['entity_terms'] = $terms; } else { unset($sources['entity_terms']); }
        $sources['search_terms'] = $this->categoryFirst(array_values(array_filter(array_map('strval', (array) ($sources['search_terms'] ?? [])),
            static fn(string $q): bool => trim($q) !== '')), true);
        $exclude = array_values(array_filter(array_map('strval', (array) ($sources['exclude_hosts'] ?? []))));
        foreach ($this->ownHosts() as $h) {
            if (!in_array($h, array_map('strtolower', $exclude), true)) { $exclude[] = $h; }
        }
        if ($exclude !== []) { $sources['exclude_hosts'] = $exclude; }
        $sources['understanding'] = $this->toArray();
        return $sources;
    }

    /**
     * The queries with those that do not name the subject first, each group in its own order (a
     * site: query keeps its place among them). With $addCategory, a list whose every query names
     * the subject starts with the kind's plural (else the kind): a category query.
     *
     * @param list<string> $queries
     * @return list<string>
     */
    public function categoryFirst(array $queries, bool $addCategory = false): array
    {
        if ($this->subject === '') {
            return $queries !== [] || !$addCategory ? $queries : [$this->kindPlural !== '' ? $this->kindPlural : $this->kind];
        }
        $names = static fn(string $q, string $s): bool => preg_match('/(?<![\p{L}\p{N}])' . preg_quote(mb_strtolower($s), '/') . '(?![\p{L}\p{N}])/u', mb_strtolower($q)) === 1;
        $category = []; $named = [];
        foreach ($queries as $q) {
            if ($names($q, $this->subject)) { $named[] = $q; } else { $category[] = $q; }
        }
        if ($category === [] && $addCategory) {
            $category[] = $this->kindPlural !== '' ? $this->kindPlural : $this->kind;
        }
        return [...$category, ...$named];
    }
}
