<?php
namespace App\Lib\Harvester\Service;

/**
 * The typed replies of POST /datasets/{id}/assist (the command center's contract, spec 6.4), as arrays with a `kind`:
 *
 * | kind         | fields                                                                                   |
 * |--------------|------------------------------------------------------------------------------------------|
 * | answer       | text, facts [{label, value}], links [{label, filter}], sources [{title, url}], credits,  |
 * |              | views [{label, view}] (a view to open, one of VIEWS), resend (offer the words as a change) |
 * | note         | status (saved_for_next_run | applied_to_run), note_id, text (what the reply says), ask   |
 * |              | (offer the words as a question: an assistant answers questions, askable())               |
 * | proposal     | id, summary, changes [{what, from, to, detail []}], effect {rows, credits},              |
 * |              | actions [apply, again, edit, skip], note, apply_label (Apply | Save as a note), fill      |
 * | plan_changed | changed_lines [line keys], text                                                          |
 * | command      | name, result                                                                             |
 * | clarify      | question, options []                                                                     |
 * | refused      | reason (out_of_scope | policy | injection | funds | limit), message, review (url, policy) |
 *
 * clean() keeps a reply to that shape (the engine's assistant may send more; the page reads only these), so what is
 * stored and shown is always the contract. Every text is the person-facing words, already plain.
 */
final class AssistReply
{
    public const KINDS = ['answer', 'note', 'proposal', 'plan_changed', 'command', 'clarify', 'refused', 'ask'];
    public const REFUSALS = ['out_of_scope', 'policy', 'injection', 'funds', 'limit'];
    /**
     * A proposal's answers, in the order its card offers them: Read it again (again: the same words read against the plan as it
     * is now, PlanChange::again), Edit (its words back in the prompt, $fill).
     */
    public const ACTIONS = ['apply', 'again', 'edit', 'skip'];
    /** What a proposal's Apply says: it changes the plan, or (nothing in the plan changes) it saves the words as a note. */
    public const APPLY_LABELS = ['Apply', 'Save as a note'];
    /** The views an answer may open (details.js), and how many it offers. */
    public const VIEWS = ['plan', 'runs', 'sources', 'columns', 'activity'];
    public const VIEWS_MAX = 3;
    /** What an answer with resend offers: the person's words sent again as a change (cc-resend.js). */
    public const RESEND_LABEL = 'Send it as a change';
    /** What a note with ask offers: the person's words sent again as a question (cc-resend.js), for the assistant to answer. */
    public const ASK_LABEL = 'Ask it as a question';
    /** The free reply to a question while no assistant answers (question()). */
    public const QUESTION_FREE = "That reads as a question, so nothing was saved and nothing was charged. I can't answer questions here yet. The plan shows what this search looks for and where, and Runs shows what each run did.";

    /** The most lines of detail under a change, and the longest of them. */
    public const DETAIL_MAX = 60;
    public const DETAIL_CHARS = 200;

    /** The free reply to a question while no assistant answers: nothing saved, nothing charged. */
    public static function question(): array
    {
        return ['kind' => 'answer', 'text' => self::QUESTION_FREE, 'facts' => [], 'links' => [], 'sources' => [], 'credits' => 0.0,
            'views' => [['label' => 'See the plan', 'view' => 'plan'], ['label' => 'See runs', 'view' => 'runs']], 'resend' => true];
    }

    public static function note(string $status, string $noteId, string $text): array
    {
        return ['kind' => 'note', 'status' => $status, 'note_id' => $noteId, 'text' => $text];
    }

    /** $reply with the offer to ask its words as a question when it is a note (an assistant answers questions); else as it is. */
    public static function askable(array $reply): array
    {
        return ($reply['kind'] ?? null) === 'note' ? $reply + ['ask' => true] : $reply;
    }

    /**
     * The questions a change asks before anything is saved or changed (SteerAsk), on the card a new search asks on: its id ("ask_"
     * and 12 hex), each question with its options (the best guess first), the language they are in, and, once answered, the answers
     * by question id. @param list<array{id: string, text: string, options: list<string>}> $questions @param array<string, string> $answers
     */
    public static function ask(string $id, array $questions, string $lang, array $answers = []): array
    {
        return ['kind' => 'ask', 'id' => $id, 'questions' => array_values($questions), 'lang' => $lang] + ($answers !== [] ? ['answers' => $answers] : []);
    }

    public static function planChanged(array $lines, string $text): array
    {
        return ['kind' => 'plan_changed', 'changed_lines' => array_values($lines), 'text' => $text];
    }

    public static function command(string $name, string $result): array
    {
        return ['kind' => 'command', 'name' => $name, 'result' => $result];
    }

    public static function refused(string $reason, string $message, string $review = ''): array
    {
        return ['kind' => 'refused', 'reason' => $reason, 'message' => $message, 'review' => $review];
    }

    /**
     * A change proposed for the person to answer (PlanChange): each change a line {what, from, to, detail}, its actions some of
     * ACTIONS, $note what the card says under its title ('' for none), $applyLabel one of APPLY_LABELS, $fill the words Edit
     * puts back in the prompt. @param list<array{what: string, from: string, to: string, detail?: list<string>}> $changes @param list<string> $actions
     */
    public static function proposal(string $id, string $summary, array $changes, array $actions, string $note = '', string $applyLabel = 'Apply', string $fill = ''): array
    {
        return ['kind' => 'proposal', 'id' => $id, 'summary' => $summary, 'changes' => $changes, 'effect' => ['rows' => null, 'credits' => null],
            'actions' => $actions, 'note' => $note, 'apply_label' => $applyLabel, 'fill' => $fill];
    }

    /** The content check refused the words: too long (limit, its length said), else policy with the policy's words and the review's link. */
    public static function policy(\App\Lib\Harvester\Policy\ContentRefused $e): array
    {
        if ($e->tooLong()) { return self::refused('limit', \App\Lib\Harvester\Policy\RefusalCopy::tooLong($e->limit)); }
        return self::refused('policy', \App\Lib\Harvester\Policy\RefusalCopy::panel($e->category()),
            \App\Lib\Harvester\Policy\RefusalCopy::reviewable() && $e->requestId() !== '' ? \App\Lib\Harvester\Policy\RefusalCopy::reviewUrl($e->requestId()) : '');
    }

    /** The budgets or the account cannot fund the AI it needs (AiActionRefused): its words, as plain text. */
    public static function funds(AiActionRefused $e): array
    {
        return self::refused('funds', trim(html_entity_decode(strip_tags($e->html()), ENT_QUOTES)));
    }

    /**
     * An answer's views to open and its offer to send the words as a change, when it has them (an answer without them is as it
     * always was): each view one of VIEWS, at most VIEWS_MAX. @param array<string, mixed> $r @return array<string, mixed>
     */
    private static function offers(array $r, \Closure $s, \Closure $list): array
    {
        $views = array_slice(array_values(array_filter(array_map(static fn(array $v): array => ['label' => $s($v['label'] ?? '', 60), 'view' => $s($v['view'] ?? '', 20)], $list($r['views'] ?? [])),
            static fn(array $v): bool => $v['label'] !== '' && in_array($v['view'], self::VIEWS, true))), 0, self::VIEWS_MAX);
        return ($views !== [] ? ['views' => $views] : []) + (($r['resend'] ?? false) === true ? ['resend' => true] : []);
    }

    /** $r reduced to its kind's fields, each of its type; null when it is no reply of the contract. */
    public static function clean(mixed $r): ?array
    {
        if (!is_array($r) || !in_array($r['kind'] ?? null, self::KINDS, true)) { return null; }
        $s = static fn($v, int $max = 2000): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $list = static fn($v): array => is_array($v) ? array_values(array_filter($v, 'is_array')) : [];
        return match ($r['kind']) {
            'answer' => ['kind' => 'answer', 'text' => $s($r['text'] ?? ''),
                'facts' => array_map(static fn(array $f): array => ['label' => $s($f['label'] ?? '', 120), 'value' => $s($f['value'] ?? '', 300)], $list($r['facts'] ?? [])),
                'links' => array_map(static fn(array $l): array => ['label' => $s($l['label'] ?? '', 120), 'filter' => is_array($l['filter'] ?? null) ? $l['filter'] : []], $list($r['links'] ?? [])),
                'sources' => array_values(array_filter(array_map(static fn(array $x): array => ['title' => $s($x['title'] ?? '', 200), 'url' => $s($x['url'] ?? '', 2000)], $list($r['sources'] ?? [])),
                    static fn(array $x): bool => preg_match('#^https?://#i', $x['url']) === 1)),
                'credits' => is_numeric($r['credits'] ?? null) ? (float) $r['credits'] : 0.0] + self::offers($r, $s, $list),
            'note' => ['kind' => 'note', 'status' => in_array($r['status'] ?? '', ['saved_for_next_run', 'applied_to_run'], true) ? $r['status'] : 'saved_for_next_run',
                'note_id' => $s($r['note_id'] ?? '', 64), 'text' => $s($r['text'] ?? '')] + (($r['ask'] ?? false) === true ? ['ask' => true] : []),
            'proposal' => ['kind' => 'proposal', 'id' => $s($r['id'] ?? '', 64), 'summary' => $s($r['summary'] ?? ''),
                'changes' => array_map(static fn(array $c): array => ['what' => $s($c['what'] ?? '', 200), 'from' => $s($c['from'] ?? '', 300), 'to' => $s($c['to'] ?? '', 300),
                    'detail' => array_slice(array_values(array_filter(array_map(static fn($d): string => $s($d, self::DETAIL_CHARS), is_array($c['detail'] ?? null) ? $c['detail'] : []),
                        static fn(string $d): bool => $d !== '')), 0, self::DETAIL_MAX)], $list($r['changes'] ?? [])),
                'effect' => ['rows' => is_numeric(($r['effect'] ?? [])['rows'] ?? null) ? (int) $r['effect']['rows'] : null,
                    'credits' => is_numeric(($r['effect'] ?? [])['credits'] ?? null) ? (float) $r['effect']['credits'] : null],
                'actions' => array_values(array_intersect(self::ACTIONS, is_array($r['actions'] ?? null) ? $r['actions'] : ['apply', 'skip'])),
                'note' => $s($r['note'] ?? ''), 'apply_label' => in_array($r['apply_label'] ?? null, self::APPLY_LABELS, true) ? $r['apply_label'] : 'Apply',
                'fill' => $s($r['fill'] ?? '')],
            'plan_changed' => ['kind' => 'plan_changed', 'changed_lines' => array_values(array_map(static fn($x): string => $s($x, 40), is_array($r['changed_lines'] ?? null) ? $r['changed_lines'] : [])),
                'text' => $s($r['text'] ?? '')],
            'command' => ['kind' => 'command', 'name' => $s($r['name'] ?? '', 40), 'result' => $s($r['result'] ?? '')],
            'clarify' => ['kind' => 'clarify', 'question' => $s($r['question'] ?? ''),
                'options' => array_slice(array_values(array_filter(array_map(static fn($o): string => $s($o, 120), is_array($r['options'] ?? null) ? $r['options'] : []), static fn(string $o): bool => $o !== '')), 0, 4)],
            'refused' => ['kind' => 'refused', 'reason' => in_array($r['reason'] ?? '', self::REFUSALS, true) ? $r['reason'] : 'policy',
                'message' => $s($r['message'] ?? ''), 'review' => $s($r['review'] ?? '', 500)],
            'ask' => self::askOf($r, $s, $list),
        };
    }

    /** An ask's fields (ask()), each of its type: questions with an id, a text and 2 to 4 options; answers to those questions only. */
    private static function askOf(array $r, \Closure $s, \Closure $list): array
    {
        $questions = [];
        foreach (array_slice($list($r['questions'] ?? []), 0, 3) as $q) {
            $options = array_slice(array_values(array_filter(array_map(static fn($o): string => $s($o, 160), is_array($q['options'] ?? null) ? $q['options'] : []),
                static fn(string $o): bool => $o !== '')), 0, 4);
            $qid = $s($q['id'] ?? '', 16);
            if ($qid === '' || $s($q['text'] ?? '') === '' || count($options) < 2) { continue; }
            $questions[] = ['id' => $qid, 'text' => $s($q['text'] ?? '', 200), 'options' => $options];
        }
        $answers = [];
        foreach ($questions as $q) {
            $a = $s(is_array($r['answers'] ?? null) ? ($r['answers'][$q['id']] ?? '') : '', 200);
            if ($a !== '') { $answers[$q['id']] = $a; }
        }
        $lang = $s($r['lang'] ?? '', 8);
        return ['kind' => 'ask', 'id' => $s($r['id'] ?? '', 64), 'questions' => $questions, 'lang' => preg_match('/^[a-z]{2}$/', $lang) === 1 ? $lang : '']
            + ($answers !== [] ? ['answers' => $answers] : []);
    }
}
