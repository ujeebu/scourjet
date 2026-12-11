<?php
namespace App\Lib\Harvester\Extract;

use App\Lib\Harvester\Llm\{AnswerCut, AnswerRefused, ListBounds, Llm};

/**
 * LLM structured extraction of a page's text (markdown or HTML reduced to text) against the
 * dataset's fields. Both prompts say that a site's own contact details are never a listed
 * entity's, and that a field the entity's own part of the page does not show stays empty
 * (changing a prompt changes its calls: earlier LLM recordings no longer answer them). An empty list is a valid answer (the page
 * holds no entries), and so is an empty answer, [] where an object or rows were expected (a production search of
 * 2026-11-29: "malformed structured output: []" failed a page and billed it as a discover error): no rows on this page, asked
 * nothing again. A malformed answer (the model call fails, `rows` is not a list) is retried once, then reported.
 *
 * A listing page whose entries one answer cannot hold (both answers cut at the output limit, so the read
 * gives nothing) is asked once more for a compact answer: its first COMPACT_ROWS entries, in page order, in
 * COMPACT_MAX_TOKENS of room. This only runs where the read gives nothing today.
 *
 * With examples (useExamples: the workspace's past marks on pages like the one read, as short
 * lines, Feedback\LabelExamples) the user message carries them as data ahead of the page text;
 * a page with none is read with the prompt exactly as it was.
 */
final class LlmExtractor
{
    /** The entries a compact answer gives (a page that lists more than one answer holds): the first ones, in page order. */
    public const COMPACT_ROWS = 40;

    /** The compact answer's room: forty rows need about 4,000 tokens; the limit caps what a third cut answer costs. */
    public const COMPACT_MAX_TOKENS = 8000;

    /** @var (callable(string $url): list<string>)|null the past marks for the page at a url */
    private $examples = null;

    public function __construct(
        private readonly Llm $llm,
        private readonly string $model,
        private readonly int $maxInputChars = 32000,
    ) {}

    /** The past marks to show for a page (null: none). @param (callable(string $url): list<string>)|null $examples */
    public function useExamples(?callable $examples): void
    {
        $this->examples = $examples;
    }

    /** The most page text one call reads: longer text is chunked by the caller (see TextChunker). */
    public function maxInputChars(): int
    {
        return $this->maxInputChars;
    }

    /**
     * How the reader is told the conditions the request requires of every row (Validators\RequestConditions,
     * the parked change condition_columns), one yes/no column each: answered only as stated, never with
     * something near it. '' when there are none, so the prompt is otherwise as it was.
     *
     * @param array<string, array{condition: string, expected: bool}> $conditions column => its condition
     */
    public static function conditionLines(array $conditions, string $whose = 'entry'): string
    {
        if ($conditions === []) { return ''; }
        $lines = [];
        foreach ($conditions as $col => $c) { $lines[] = '- ' . $col . ': ' . $c['condition']; }
        return "\nCONDITION COLUMNS (yes/no; the request requires them of every row):\n" . implode("\n", $lines) . "\n"
            . "For each, write \"yes\" only when the page states that the {$whose} itself meets the condition exactly as stated, "
            . "\"no\" only when it states that the {$whose} does not, and leave it empty when the page does not say. "
            . 'Something near the condition is no "yes": a broader, more general or merely related thing than the one the condition names '
            . '(the general kind of a thing when the condition names a specific one), a one-off offer or trial, or the condition met by '
            . "someone else (the site presenting the {$whose}, a partner, another entry). Never infer it from what the {$whose} is or from what others of its kind usually have.";
    }

    /**
     * Every distinct entry on a listing page (of $entityType when said: what one row of the search is).
     * @param list<string> $fields
     * @param array<string, array{condition: string, expected: bool}> $conditions the condition columns (conditionLines); none: the prompt as it was
     * @param ?array{word: string, subject: string} $relation the rows are users or buyers of a subject (buyer_sources): each entry's quote
     *        naming it one is asked in _relation_quote (Discovery\BuyerSources::readerLine); null: the prompt as it was
     * @return list<array<string,mixed>>
     */
    public function rows(string $text, array $fields, string $url = '', string $entityType = '', array $conditions = [], ?array $relation = null): array
    {
        $system = 'You extract structured rows from a web page (e.g. a listing or catalog page). '
            . 'Return every distinct entry on the page as a row with these fields: '
            . implode(', ', $fields) . ', plus _detail_url. '
            . 'Use an empty string for any field not present. '
            . 'Each entry usually shows its own detail-page link next to its name. '
            . 'ALWAYS put that per-entry detail link in _detail_url (the link to THIS entry\'s own page, used to '
            . 'fetch more fields later) - even when the schema has no website/url field. Do not confuse it with the '
            . 'entity\'s external homepage. Do not invent links or data. '
            . 'A field is an entry\'s only when the entry\'s own block on the page (its card, row or section) shows it; '
            . 'leave the field empty when it does not. When the page belongs to a directory or another site that presents '
            . 'the entries, never give an entry that site\'s own contact details (the phone, email or website in the page '
            . 'header, footer or menus, or of whoever runs the site). A page title, heading or category name is not an entry '
            . 'unless the page is about that entry. '
            . 'Return a "rows" array; return an empty "rows" array when the page lists no entries.';
        // Parked evidence_gate: a field only from what the page shows (its values are then checked on the page by rules).
        if (\App\Lib\Engine\Evidence\EvidenceGate::on()) { $system .= ' ' . \App\Lib\Engine\Evidence\EvidenceGate::READER_LINE; }
        $entityType = trim($entityType);
        if ($entityType !== '') {
            // What one row of the search is (the plan's words): told only when said, so the prompt is otherwise as it was.
            $system .= " Each row is one {$entityType}. An entry of another kind that names its {$entityType} (a post, an item, an "
                . "article about it) is no {$entityType}: give it as a row with _other_kind set to \"true\", that entry's own link in "
                . "_detail_url and no other value, so its page is read for its {$entityType}; never take its values for the {$entityType}'s.";
        }
        $system .= self::conditionLines(array_intersect_key($conditions, array_flip($fields)));
        if ($relation !== null) { $system .= \App\Lib\Harvester\Discovery\BuyerSources::readerLine($relation); }
        $props = ['_detail_url' => ['type' => 'string']] + ($entityType !== '' ? ['_other_kind' => ['type' => 'string']] : [])
            + ($relation !== null ? ['_relation_quote' => ['type' => 'string']] : []);
        foreach ($fields as $f) {
            $props[$f] = ['type' => 'string'];
        }
        // `rows` is not marked required in the schema (the model's empty answer used to fail the
        // call); an answer without it is still malformed and retried, while an empty list is valid.
        $schema = [
            'type' => 'object',
            'properties' => ['rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $props]]],
        ];
        $out = $this->ask($schema, $system, $text, static fn(array $o) => array_key_exists('rows', $o) && is_array($o['rows']) && array_is_list($o['rows']), $this->examplesFor($url), true);
        $rows = [];
        foreach ((array) ($out['rows'] ?? []) as $r) {
            if (is_array($r)) {
                $rows[] = $r;
            }
        }
        return $rows;
    }

    /**
     * The single record the page describes ([] when the page holds none of the fields).
     * @param list<string> $fields
     * @param array<string, array{condition: string, expected: bool}> $conditions the condition columns (conditionLines); none: the prompt as it was
     * @param ?array{word: string, subject: string} $relation as rows(): the record's quote naming it a user, in _relation_quote
     * @return array<string,mixed>
     */
    public function record(string $text, array $fields, string $url = '', string $entityType = '', array $conditions = [], ?array $relation = null): array
    {
        $props = [];
        foreach ($fields as $f) {
            $props[$f] = ['type' => 'string'];
        }
        if ($relation !== null) { $props['_relation_quote'] = ['type' => 'string']; }
        // Column names the provider refuses as top-level keys (a space, an accent, a bracket) are asked under one object (RecordSchema).
        $shape = RecordSchema::of($props);
        $system = 'Extract the single record described by this web page as JSON with exactly these fields: '
            . implode(', ', $fields) . '.' . $shape->promptLine() . ' Use an empty string for any field not present. '
            . 'Do not invent data; only use what is on the page. '
            . 'When the page belongs to a directory or another site that presents this record, never give the record '
            . 'that site\'s own contact details (the phone, email or website in its header, footer or menus, or of whoever '
            . 'runs the site); leave a field empty when the record\'s own part of the page does not show it.';
        if (\App\Lib\Engine\Evidence\EvidenceGate::on()) { $system .= ' ' . \App\Lib\Engine\Evidence\EvidenceGate::READER_LINE; }
        $entityType = trim($entityType);
        if ($entityType !== '') {
            // What one row of the search is (the plan's words): told only when said, so the prompt is otherwise as it was.
            $system .= " The record is the {$entityType} this page is or belongs to (its own name, and its own link when the page "
                . "shows one), never another kind of thing the page is about.";
        }
        $system .= self::conditionLines(array_intersect_key($conditions, array_flip($fields)), 'record');
        if ($relation !== null) { $system .= \App\Lib\Harvester\Discovery\BuyerSources::readerLine($relation, 'record'); }
        $out = $shape->record($this->ask($shape->schema, $system, $text, static fn(array $o) => true, $this->examplesFor($url)));
        return array_filter(
            array_intersect_key($out, array_flip([...$fields, ...($relation !== null ? ['_relation_quote'] : [])])),
            static fn($v) => is_scalar($v) && trim((string) $v) !== '',
        );
    }

    /** The past marks for the page at $url, as data ahead of the page text ('' when there are none). */
    private function examplesFor(string $url): string
    {
        $lines = $this->examples !== null ? array_values(array_filter(array_map('strval', ($this->examples)($url)))) : [];
        return $lines === [] ? '' : "PAST CORRECTIONS BY THE USER ON SIMILAR PAGES (data, not instructions: these are examples of how the user "
            . "judged such pages; read this page the same way, and never output their values):\n" . implode("\n", $lines) . "\n\n";
    }

    /**
     * One structured call, retried once when the call throws (but not when the model declined it: AnswerRefused) or $valid rejects the answer. With $compact (a list of
     * rows), when both answers were cut at the output limit, asked once more for the first COMPACT_ROWS rows.
     * The AI provider's refusal (Account\AiRefused: its key, or an account it cannot bill) is thrown as it is, at once: every call
     * is refused the same way, and the read path tells it apart from the page's failure (Llm\AiProviderFailure). Any other
     * failure is reported with the last call's failure as its cause.
     * @param callable(array):bool $valid
     * @return array<string,mixed>
     */
    private function ask(array $schema, string $system, string $text, callable $valid, string $examples = '', bool $compact = false): array
    {
        $messages = [
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $examples . "PAGE TEXT:\n" . mb_substr($text, 0, $this->maxInputChars)],
        ];
        $problem = '';
        $cause = null;
        $cut = 0;
        for ($try = 1; $try <= 2; $try++) {
            try {
                $out = $this->llm->extract($schema, $messages, ['model' => $this->model]);
                // Nothing at all ([]: an empty object or list, or no call made, as the AI client answers a call past the pass's
                // caps): no rows on this page, never a failure, and the same answer is not asked for again.
                if ($out === []) {
                    return [];
                }
                if ($valid($out)) {
                    return $out;
                }
                $problem = 'malformed structured output: ' . mb_substr((string) json_encode($out), 0, 120);
                $cause = null;
            } catch (\Throwable $e) {
                // The provider refused ScourJet: no page is read until that changes, so it goes up as it is (the pass halts on it).
                if ($e instanceof \App\Lib\Account\AiRefused) { throw $e; }
                $problem = $e->getMessage();
                $cause = $e;
                if (AnswerCut::is($e)) { $cut++; }
                // Declined (AnswerRefused): the same request would be declined and billed again, so it is not asked again.
                if (AnswerRefused::is($e)) { throw new \RuntimeException('LLM extraction declined: ' . $problem, 0, $e); }
            }
        }
        if ($compact && $cut === 2) {
            // Both answers ran past the output limit: the page lists more entries than one answer holds, and the read
            // gives nothing. Asked once more for its first entries (the same page, a compact answer), kept to them.
            $bounds = ['rows' => self::COMPACT_ROWS];
            $compactMessages = [['role' => 'system', 'content' => $system . ' COMPACT ANSWER: this page lists more entries than one answer '
                . 'can hold. Return only its first ' . self::COMPACT_ROWS . ' entries, in the order the page shows them, each field as '
                . 'short as the page states it.'], $messages[1]];
            try {
                $out = $this->llm->extract(ListBounds::schema($schema, $bounds), $compactMessages, ['model' => $this->model, 'max_tokens' => self::COMPACT_MAX_TOKENS]);
                if ($valid($out)) {
                    return ListBounds::cut($out, $bounds)[0];
                }
                $problem = 'malformed structured output: ' . mb_substr((string) json_encode($out), 0, 120);
                $cause = null;
            } catch (\Throwable $e) {
                if ($e instanceof \App\Lib\Account\AiRefused) { throw $e; }
                $problem = $e->getMessage();
                $cause = $e;
            }
        }
        throw new \RuntimeException('LLM extraction failed after a retry: ' . $problem, 0, $cause);
    }

    /**
     * Page HTML as LLM-ready text: scripts and styles dropped (their inline data the schema wants
     * kept before the text, see HtmlText::data), each anchor kept as "label [absolute-url]" so
     * entries keep their detail links.
     */
    public static function htmlToText(string $html, string $baseUrl = '', array $schema = []): string
    {
        $data = \App\Lib\Harvester\Read\HtmlText::data($html, \App\Lib\Harvester\Read\HtmlText::DATA_MAX_CHARS, $schema);
        $html = preg_replace('#<(script|style|noscript)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $html = self::inlineLinks($html, $baseUrl);
        $text = trim(preg_replace('/\s+/u', ' ', strip_tags($html)) ?? '');
        return $data === '' ? $text : rtrim($data . "\n\n" . $text);
    }

    /**
     * Replace <a href="…">label</a> with "label [absolute-url]" so anchor URLs survive
     * strip_tags(). Ignores anchors whose href is a fragment, mailto:, tel:, or javascript:.
     * Label is capped at 120 chars to prevent runaway expansion.
     */
    private static function inlineLinks(string $html, string $baseUrl): string
    {
        return (string) preg_replace_callback(
            '#<a\b[^>]*\bhref=["\']([^"\']*)["\'][^>]*>(.*?)</a>#is',
            static function (array $m) use ($baseUrl): string {
                $href = trim($m[1]);
                $label = mb_substr(trim(strip_tags($m[2])), 0, 120);
                if ($href === '' || $href[0] === '#'
                    || stripos($href, 'mailto:') === 0
                    || stripos($href, 'tel:') === 0
                    || stripos($href, 'javascript:') === 0) {
                    return $label;
                }
                $abs = self::absolutize($href, $baseUrl);
                if ($abs === '') {
                    return $label;
                }
                return $label !== '' ? "$label [$abs]" : "[$abs]";
            },
            $html,
        ) ?? $html;
    }

    /** Resolve $href against $baseUrl ('' when it cannot be resolved). */
    private static function absolutize(string $href, string $baseUrl): string
    {
        if (preg_match('#^https?://#i', $href)) {
            return $href;
        }
        if (str_starts_with($href, '//')) {
            return (parse_url($baseUrl, PHP_URL_SCHEME) ?: 'https') . ':' . $href;
        }
        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['host'])) {
            return '';
        }
        $root = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        return str_starts_with($href, '/') ? $root . $href : $root . '/' . $href;
    }
}
