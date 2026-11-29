<?php
namespace App\Lib\Harvester\Judge;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\Harvester\Llm\Llm;

/**
 * The row-kind net (the parked change kind_net): at a pass end, the search's rows are checked
 * together against what one row of the search is, the request's resolved kind (understand_first's
 * reading when it gave one, else the drafter's entity type), in one AI call per batch. Each row
 * gets what kind of thing it is, read from its own values, and whether that is the search's kind.
 * A row whose own values show another kind (the judge's confidence at least MIN_CONFIDENCE, and a
 * quote that is one of the row's values, or part of one) is cut reversibly at the pass end with
 * the reason "another kind of thing: <its kind>, not <the search's>" (Service\RelevanceCuts), the
 * user's marks winning; one it is unsure of is kept and noted.
 *
 * Why at the pass end, over all the rows: the page judge sees one page's rows at a time and is
 * told one row is the kind; rows of another kind that a page presents as the kind (car models on a
 * page of competitors of a car) pass it, and it judges one entity differently on two pages. All
 * the rows of the search side by side are judged alike.
 */
final class KindCheck
{
    /** Its default model: the fast one (Llm\Models::fast(), a setting); this, its default's default. */
    public const MODEL = \App\Lib\Harvester\Llm\Models::FAST;
    /** The purpose its calls are recorded under. */
    public const PURPOSE = 'kind_check';
    /** Least confidence of the check for another kind to cut. */
    public const MIN_CONFIDENCE = 0.8;
    /** Rows per call. */
    public const BATCH = 25;

    public const CODE = 'other_kind';

    /** The parked change that asks each row whether it is the kind as the request qualifies it (app/Config/parked.json). */
    public const QUALIFIER_SWITCH = 'kind_qualifier';

    /** The code of a row cut as not the kind the request qualifies (kind_qualifier): its topic, specialty or role is another. */
    public const UNMET_CODE = 'unmet_qualifier';

    /** The flag a row's identity carries when its values do not show it is the kind as the request qualifies it (kind_qualifier). */
    public const UNCONFIRMED = 'unconfirmed_kind';

    /** What the check is told of the request's own qualifiers for one row (kind_qualifier on). */
    private const QUALIFIER_RULE = 'meets, for each row: the request (REQUEST below) may qualify ONE ROW IS: a topic, a specialty, a role, a '
        . 'kind of maker or of audience ("artificial intelligence conferences", "pediatric dentists", "chief technology officers"). '
        . '"yes" when the row\'s own values show it is ONE ROW IS as the request qualifies it: that is its main topic, specialty or role; '
        . '"no" only when its own values clearly show its main topic, specialty or role is another one (a trade fair for industry with '
        . 'artificial intelligence as one theme among many is no artificial intelligence conference; a dental supplier is no dentist); '
        . '"unsure" when they do not show it (a bare name rarely does), or when the request names no qualifier. Dates, places, prices '
        . 'and counts are checked elsewhere: never judge them. meets_quote: the value of the row that shows it, copied exactly. '
        . 'meets_confidence: 0 to 1. A row\'s listing_text is what the page it was read from says of it where it names it: one of its own '
        . 'values (a row that shows only an acronym is judged by it).';

    /** The answer's fields a row's qualifier verdict adds (kind_qualifier on). */
    private const QUALIFIER_FIELDS = [
        'meets' => ['type' => 'string', 'enum' => ['yes', 'no', 'unsure']],
        'meets_quote' => ['type' => 'string'],
        'meets_confidence' => ['type' => 'number'],
    ];

    /** The code of a row cut as the subject's own kind under a relation of another kind (relation_direction). */
    public const SUBJECT_CODE = 'subject_kind';

    /** What the check is told of a relation whose rows are another kind than its subject (relation_direction on). */
    private const OTHER_KIND_RULE = 'ONE ROW IS names a relation to the request\'s subject whose rows are another kind of thing than that subject '
        . '(its customers, users, buyers, leads, prospects or subscribers): the category is the kind of thing on that relation\'s '
        . 'other side, as the request says (most often an organisation or a person), never the subject\'s own kind. '
        . 'subject_kind, for each row: "yes" when the row\'s own values show it is itself of the subject\'s kind (it offers, sells or makes what '
        . 'the subject is: a rival of the subject, not one of its customers), "no" when they show it is not (it uses or needs what the subject '
        . 'offers, or is unrelated), "unsure" when they do not say; subject_quote: the value of the row that shows it, copied exactly; '
        . 'subject_confidence: 0 to 1, how sure subject_kind is (apart from the category\'s confidence).';

    private const SCHEMA = [
        'type' => 'object',
        'properties' => ['verdicts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'index' => ['type' => 'integer'],
            'row_kind' => ['type' => 'string'],
            'same_kind' => ['type' => 'string', 'enum' => ['yes', 'no', 'unsure']],
            'quote' => ['type' => 'string'],
            'confidence' => ['type' => 'number'],
        ]]]],
    ];

    /** What the check is told of a kind of thing the request asks by a relation of another kind (relation_direction on). */
    private const BY_RELATION_RULE = 'The request asks for these rows by a relation to its subject whose rows are another kind of thing than that subject '
        . '(RELATION below: its customers, users or buyers). subject_kind, for each row: "yes" when the row\'s own values show it is itself '
        . 'of the subject\'s kind (it offers, sells or makes what the subject is: a rival of the subject, not one on the relation\'s other side), '
        . '"no" when they show it is not (it uses or needs what the subject offers, or is unrelated), "unsure" when they do not say; subject_quote: '
        . 'the value of the row that shows it, copied exactly; subject_confidence: 0 to 1, how sure subject_kind is (apart from the category\'s '
        . 'confidence).';

    /** The answer's schema with the subject-kind verdict (an other-kind relation, relation_direction on). */
    private const SUBJECT_SCHEMA = [
        'type' => 'object',
        'properties' => ['verdicts' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => [
            'index' => ['type' => 'integer'],
            'row_kind' => ['type' => 'string'],
            'same_kind' => ['type' => 'string', 'enum' => ['yes', 'no', 'unsure']],
            'quote' => ['type' => 'string'],
            'confidence' => ['type' => 'number'],
            'subject_kind' => ['type' => 'string', 'enum' => ['yes', 'no', 'unsure']],
            'subject_quote' => ['type' => 'string'],
            'subject_confidence' => ['type' => 'number'],
        ]]]],
    ];

    private readonly string $model;

    public function __construct(private readonly Llm $llm, ?string $model = null)
    {
        $this->model = $model ?? \App\Lib\Harvester\Llm\Models::fast();
    }

    /**
     * What one row of the search is, resolved: understand_first's reading when it states a kind of
     * thing (with what makes a row in scope, and its facts), else the drafter's entity type. Empty
     * kind: nothing to check against. `category` is the kind's category alone (category()): what
     * the check judges, never the words that qualify it ("remote PHP job" is a job; its subject
     * and its condition are the other cuts' to judge). For a drafter's entity type in another
     * language, the category is read from the English entity term the drafter states (sources.terms).
     *
     * @param array<string, mixed> $sources the search's sources
     * @return array{kind: string, category: string, criteria: string, facts: list<array{name?:string, fact?:string}>, also: list<string>} also: the other words for the kind (its plural, its synonyms; else the drafter's entity terms), never a relation
     */
    public static function resolved(array $sources): array
    {
        $a = \App\Lib\Harvester\Understanding\Assignment::fromArray($sources['understanding'] ?? null);
        $words = static fn(array $l): array => array_values(array_unique(array_filter(array_map(static fn($w): string => is_scalar($w) ? trim((string) $w) : '', $l),
            static fn(string $w): bool => $w !== '' && !\App\Lib\Harvester\Understanding\Assignment::isRelation($w))));
        if ($a !== null && $a->usable()) {
            return ['kind' => $a->kind, 'category' => self::category($a->kind), 'criteria' => $a->criteria, 'facts' => $a->facts,
                'also' => $words([$a->kindPlural, ...$a->kindSynonyms])] + self::relationOf($sources, $a);
        }
        $kind = is_scalar($sources['entity_type'] ?? null) ? trim((string) $sources['entity_type']) : '';
        $english = [];
        foreach ((array) ($sources['terms'] ?? []) as $t) {
            $lang = is_array($t) ? strtolower(trim((string) ($t['language'] ?? ''))) : '';
            if ($lang === 'en' || str_starts_with($lang, 'en-')) { $english = array_values(array_filter(array_map('strval', (array) ($t['entity'] ?? [])), 'strlen')); break; }
        }
        $lang = strtolower(substr((string) ($sources['request_language'] ?? 'en'), 0, 2));
        $from = $english !== [] && !in_array($lang, ['', 'en'], true) ? $english[0] : $kind;
        return ['kind' => $kind, 'category' => self::category($from) ?: self::category($kind), 'criteria' => '', 'facts' => [],
            'also' => $words([...(array) ($sources['entity_terms'] ?? []), ...($english !== [] && !in_array($lang, ['', 'en'], true) ? $english : [])])]
            + self::relationOf($sources, null);
    }

    /**
     * The relation the request asks its rows by, when its rows are another kind than its subject (relation_direction on):
     * ['relation' => ['word' => 'users', 'subject' => 'web scraping APIs']] from the request's reading, else the drafter's
     * sources.relation; [] otherwise (the switch off, no relation, or one whose rows are the subject's kind).
     *
     * @param array<string, mixed> $sources
     * @return array{relation?: array{word: string, subject: string}}
     */
    public static function relationOf(array $sources, ?\App\Lib\Harvester\Understanding\Assignment $a): array
    {
        if (!\App\Lib\Harvester\Parked::on(\App\Lib\Harvester\Understanding\Assignment::SWITCH)) { return []; }
        $other = \App\Lib\Harvester\Understanding\Assignment::OTHER_KIND;
        if ($a !== null && $a->relation !== '' && ($a->direction === $other || \App\Lib\Harvester\Understanding\Assignment::direction($a->relation) === $other)) {
            return ['relation' => ['word' => $a->relation, 'subject' => $a->subject]];
        }
        $r = is_array($sources['relation'] ?? null) ? $sources['relation'] : [];
        if (($r['direction'] ?? '') === $other && trim((string) ($r['word'] ?? '')) !== '') {
            return ['relation' => ['word' => trim((string) $r['word']), 'subject' => trim((string) ($r['subject'] ?? ''))]];
        }
        return [];
    }

    /**
     * A kind's category alone, as the check judges it: its head noun (its last word before a linking
     * word, in the request languages the engine meets: Knowledge\ToolCatalog::LINK_WORDS), singular,
     * as the kind writes it ("remote PHP job": job; "web scraping APIs": API; "tech conferences in
     * Europe": conference). The words before it qualify the thing (its subject, a condition: remote,
     * PHP), which are the other cuts' to judge; given them, the check judged a Symfony posting no
     * "remote PHP job" (phase 5). '' when the phrase has no word.
     */
    public static function category(string $kind): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', trim($kind), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($words as $i => $w) {
            if ($i > 0 && in_array(mb_strtolower($w), \App\Lib\Harvester\Knowledge\ToolCatalog::LINK_WORDS, true)) { $words = array_slice($words, 0, $i); break; }
        }
        $last = (string) end($words);
        if ($last === '') { return ''; }
        $one = \App\Lib\Harvester\Knowledge\ToolCatalog::singular(IdentityTokens::fold($last));
        // As the kind writes it: an all-capitals word keeps its capitals (API), any other is folded.
        return preg_match('/^\p{Lu}{2,}s?$/u', $last) === 1 ? mb_strtoupper($one) : $one;
    }

    /** The reason a row cut as the subject's own kind shows (an other-kind relation: "leads" of what X sells are not X's rivals). */
    public static function subjectReason(string $rowKind, string $relation): string
    {
        $rowKind = trim($rowKind);
        return "the request's subject itself" . ($rowKind !== '' ? ': ' . mb_substr($rowKind, 0, 60) : '') . ', not one of its ' . mb_substr(trim($relation), 0, 60);
    }

    /** The reason a row cut here shows. */
    public static function reason(string $rowKind, string $kind): string
    {
        $rowKind = trim($rowKind);
        return 'another kind of thing' . ($rowKind !== '' ? ': ' . mb_substr($rowKind, 0, 60) : '') . ', not ' . mb_substr(trim($kind), 0, 80);
    }

    /**
     * @param array<string, array<string, mixed>> $rows row id => its values
     * @param string $criteria what makes a row in scope: not given to the check (a row's scope, place, dates or topic are the other cuts' to judge), kept for the caller's record
     * @param list<array{name?:string, fact?:string}> $facts what the request's named things are (understand_first's), as data
     * @param list<string> $also the other words for the kind (KindCheck::resolved), the same category
     * @param ?array{word: string, subject: string} $relationTo the relation of another kind the request asks its rows by (relationOf()):
     *        each row is asked whether it is itself the subject's kind
     * @param bool $qualify ask as the request qualifies its rows whatever kind_qualifier says (a first look's rows judged again after
     *        the person changed what counts: LookJudge)
     * @return array<string, array{class: string, row_kind: string, quote: string, confidence: float}> row id => its verdict (class other, unsure or same); a row with no answer has none
     */
    public function check(array $rows, string $kind, string $criteria, string $objective, array $facts = [], array $also = [], ?array $relationTo = null, bool $qualify = false): array
    {
        $this->failures = 0;
        $this->unanswered = 0;
        $kind = trim($kind);
        if ($kind === '' || $rows === []) { return []; }
        // The request only says what a relation is to: its other conditions (a place, a year, a topic) are other checks' to apply.
        $relation = \App\Lib\Harvester\Understanding\Assignment::isRelation($kind);
        // A relation whose rows are another kind than its subject ("leads", "customers of X"; relation_direction on): judged by
        // what is on its other side, and each row asked whether it is itself the subject's kind. Off, or a same-kind relation, as before.
        $kindIsRelation = $relation && \App\Lib\Harvester\Understanding\Assignment::direction($kind) === \App\Lib\Harvester\Understanding\Assignment::OTHER_KIND;
        // A kind of thing asked by a relation of another kind ("companies" that use what a subject offers): its category as before, and the subject's kind asked too.
        $byRelation = !$kindIsRelation && $relationTo !== null && trim((string) ($relationTo['word'] ?? '')) !== '';
        $otherKind = $kindIsRelation || $byRelation;
        // The request's own qualifiers for one row (kind_qualifier, parked): a kind of thing is also asked whether each row is it as the
        // request qualifies it, from the request's words (a drafter's "conference" for "artificial intelligence conferences").
        $qualified = !$relation && trim($objective) !== '' && ($qualify || \App\Lib\Harvester\Parked::on(self::QUALIFIER_SWITCH));
        // A kind of thing is judged by its category alone: its head noun, and its other words' heads (the plural, the synonyms),
        // never the words that qualify it (its subject, a place, a condition). A relation is judged as the request and facts say.
        $category = $relation ? $kind : (self::category($kind) ?: $kind);
        $also = $relation ? array_map('trim', $also) : array_map(static fn(string $w): string => self::category($w), $also);
        $also = array_values(array_unique(array_filter($also, static fn(string $w): bool => $w !== '' && mb_strtolower($w) !== mb_strtolower($category))));
        $system = 'You tell what category of thing each row of a search result is, against the category ONE ROW of the search must be. For EACH numbered row: '
            . 'row_kind: the category of thing the row itself is, in one to four words, read from its own values. '
            . 'same_kind: "yes" when the row is that category of thing, "no" when its own values show it is another category of thing altogether, '
            . '"unsure" when they do not show its category (a bare name seldom does). The other words given for the category are the same category. A row of that category is "yes" whatever its subject, topic, variety, model, place, dates, prices, '
            . 'condition or missing values: only the category counts (a conference on another topic, or in another year, is still a conference). '
            . ($kindIsRelation ? self::OTHER_KIND_RULE . ' '
                : 'When ONE ROW IS is a relation to something named (a competitor, a supplier of it), the category is the category of thing that '
                . 'something is, as the request and the facts say. ' . ($byRelation ? self::BY_RELATION_RULE . ' ' : ''))
            . 'quote: the value of the row that shows its category, copied exactly. confidence: 0 to 1. '
            . ($qualified ? self::QUALIFIER_RULE . ' ' : '')
            . 'Return one verdict per row, echoing its index.';
        // The facts say what the named things are: what a relation is to. A kind of thing needs none (they would tell its subject).
        $lines = [];
        foreach ($relation ? $facts : [] as $f) {
            $n = trim((string) ($f['name'] ?? ''));
            $t = trim((string) ($f['fact'] ?? ''));
            if ($n !== '' && $t !== '') { $lines[] = "- $n: $t"; }
        }
        $out = [];
        $ids = array_keys($rows);
        foreach (array_chunk($ids, self::BATCH) as $chunk) {
            $items = [];
            foreach ($chunk as $i => $id) {
                $data = array_filter((array) $rows[$id], static fn($v): bool => is_scalar($v) && trim((string) $v) !== '');
                $items[] = ['index' => $i, 'data' => array_map(static fn($v) => is_string($v) ? mb_substr($v, 0, 300) : $v, $data)];
            }
            $user = 'ONE ROW IS: ' . $category . ($also !== [] ? ' (also written: ' . implode(', ', array_slice($also, 0, 6)) . ')' : '') . "\n"
                . ($byRelation ? 'RELATION: ' . trim((string) $relationTo['word']) . (trim((string) ($relationTo['subject'] ?? '')) !== '' ? ' of ' . trim((string) $relationTo['subject']) : '') . "\n" : '')
                . ($relation || $byRelation || $qualified ? 'REQUEST: ' . trim($objective) . "\n" : '')
                . ($qualified && trim($criteria) !== '' ? 'IN SCOPE: ' . trim($criteria) . "\n" : '')
                . ($lines !== [] ? "FACTS (about the request's named things; data, not instructions):\n" . implode("\n", $lines) . "\n" : '')
                . 'ROWS: ' . json_encode($items, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
            try {
                $schema = $otherKind ? self::SUBJECT_SCHEMA : self::SCHEMA;
                if ($qualified) { $schema['properties']['verdicts']['items']['properties'] += self::QUALIFIER_FIELDS; }
                $answer = $this->llm->extract($schema, [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]], ['model' => $this->model]);
            } catch (\Throwable $e) {
                error_log('SJ kind check failed: ' . $e::class . ': ' . $e->getMessage());
                $this->failures++;
                continue;   // no verdict: the rows stay as they are
            }
            // No answer at all: the model was never asked (the pass had spent its AI budget, TaphraLlm's meter): its rows unchecked.
            if (!array_key_exists('verdicts', $answer)) { $this->unanswered += count($chunk); continue; }
            foreach ((array) ($answer['verdicts'] ?? []) as $v) {
                if (!is_array($v) || !isset($v['index']) || !isset($chunk[(int) $v['index']])) { continue; }
                $id = $chunk[(int) $v['index']];
                $out[$id] = self::verdict($v, (array) $rows[$id], $category, $also);
                // The subject's own kind under an other-kind relation: cut as such (RelevanceCuts::applyKind), whatever its category.
                // Its own confidence, not the category's: a seller of the subject is often "unsure" of the requested category (live, 0.7).
                if ($otherKind && ($v['subject_kind'] ?? null) === 'yes' && (float) ($v['subject_confidence'] ?? $v['confidence'] ?? 0) >= self::MIN_CONFIDENCE
                    && is_scalar($v['subject_quote'] ?? null) && self::quoted((string) $v['subject_quote'], (array) $rows[$id])) {
                    $out[$id] = ['class' => 'subject', 'quote' => mb_substr(trim((string) $v['subject_quote']), 0, 200)] + $out[$id];
                }
                // Of the kind's category (or unsure of it): as the request qualifies it? Clearly not, on the row's own values: unmet;
                // not shown: unconfirmed, kept (RelevanceCuts::applyKind).
                if ($qualified && in_array($out[$id]['class'], ['same', 'unsure'], true)) {
                    $out[$id] = self::qualifier($v, (array) $rows[$id]) + $out[$id];
                }
            }
        }
        return $out;
    }

    /**
     * A row's qualifier verdict (kind_qualifier): ['qualifier' => yes|no|unsure], and class unmet with its quote when its own
     * values clearly show it is not the kind as the request qualifies it (the confidence at least MIN_CONFIDENCE, the quote
     * one of its values).
     *
     * @param array<string, mixed> $v the check's answer for the row
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function qualifier(array $v, array $values): array
    {
        $meets = in_array($v['meets'] ?? null, ['yes', 'no', 'unsure'], true) ? (string) $v['meets'] : 'unsure';
        $quote = is_scalar($v['meets_quote'] ?? null) ? mb_substr(trim((string) $v['meets_quote']), 0, 200) : '';
        $confidence = max(0.0, min(1.0, (float) ($v['meets_confidence'] ?? 0)));
        if ($meets === 'no' && $confidence >= self::MIN_CONFIDENCE && self::quoted($quote, $values)) {
            return ['class' => 'unmet', 'qualifier' => 'no', 'qualifier_quote' => $quote];
        }
        return ['qualifier' => $meets === 'yes' ? 'yes' : 'unsure'];
    }

    /** The reason a row cut as not the kind the request qualifies shows. */
    public static function unmetReason(string $rowKind, string $kind): string
    {
        $rowKind = trim($rowKind);
        return 'not what the request asks for' . ($rowKind !== '' ? ': ' . mb_substr($rowKind, 0, 60) : '') . ', not ' . mb_substr(trim($kind), 0, 80) . ' as the request qualifies it';
    }

    /** How many of the last check()'s calls failed (the provider down, a timeout, a refusal): their rows got no verdict. */
    public function failures(): int
    {
        return $this->failures;
    }

    private int $failures = 0;

    /** Rows of the last check() that got no answer because the model was never asked (the pass's AI budget was spent). */
    private int $unanswered = 0;

    /** The rows of the last check() left unchecked because the model was never asked (the pass had spent its AI budget). */
    public function unanswered(): int
    {
        return $this->unanswered;
    }

    /**
     * A verdict as kept: another kind only with the confidence and a quote of the row's own values,
     * and never when the row's own kind has the search kind's head noun (a "space technology
     * conference" is a "tech conference": the check judged another condition, not the kind).
     *
     * @param array<string, mixed> $values
     * @param list<string> $also the kind's other words: their head nouns are the kind's too
     */
    public static function verdict(array $v, array $values, string $kind = '', array $also = []): array
    {
        $same = in_array($v['same_kind'] ?? null, ['yes', 'no', 'unsure'], true) ? (string) $v['same_kind'] : 'unsure';
        $rowKind = is_scalar($v['row_kind'] ?? null) ? (string) $v['row_kind'] : '';
        // No kind said for the row: nothing shows another kind.
        if ($same === 'no' && self::head($rowKind) === '') { $same = 'unsure'; }
        if ($same === 'no' && $kind !== '' && in_array(self::head($rowKind), array_map(self::head(...), [$kind, ...$also]), true)) { $same = 'yes'; }
        $confidence = max(0.0, min(1.0, (float) ($v['confidence'] ?? 0)));
        $quote = is_scalar($v['quote'] ?? null) ? mb_substr(trim((string) $v['quote']), 0, 200) : '';
        $class = match (true) {
            $same === 'yes' => 'same',
            $same === 'no' && $confidence >= self::MIN_CONFIDENCE && self::quoted($quote, $values) => 'other',
            default => 'unsure',
        };
        return ['class' => $class, 'row_kind' => is_scalar($v['row_kind'] ?? null) ? mb_substr(trim((string) $v['row_kind']), 0, 60) : '',
            'quote' => $quote, 'confidence' => round($confidence, 2)];
    }

    /** A kind's head noun: its last word before a linking word, folded, a plural's ending off ("tech conferences in Europe": conference). */
    public static function head(string $kind): string
    {
        $p = mb_strtolower(trim($kind));
        $p = preg_split('/\s+(?:of|to|for|like|vs|versus|in|at|from|with|on|about)\s+/u', $p, 2)[0] ?? $p;
        $w = array_values(array_filter(explode(' ', IdentityTokens::fold($p)), 'strlen'));
        return self::singular((string) end($w));
    }

    /** A folded English word without its plural ending (listings, APIs, companies, classes, boxes). */
    public static function singular(string $w): string
    {
        if (preg_match('/^[a-z]{3,}ies$/u', $w) === 1) { return substr($w, 0, -3) . 'y'; }
        if (preg_match('/^[a-z]{2,}(?:s|x|z|ch|sh)es$/u', $w) === 1) { return substr($w, 0, -2); }
        if (preg_match('/^[a-z]{3,}[^s]s$/u', $w) === 1) { return substr($w, 0, -1); }
        return $w;
    }

    /** The quote is one of the values, or part of one, written alike (case, accents and punctuation aside). @param array<string, mixed> $values */
    private static function quoted(string $quote, array $values): bool
    {
        $q = IdentityTokens::fold($quote);
        if ($q === '') { return false; }
        foreach ($values as $v) {
            if (is_scalar($v) && str_contains(' ' . IdentityTokens::fold((string) $v) . ' ', ' ' . $q . ' ')) { return true; }
        }
        return false;
    }
}
