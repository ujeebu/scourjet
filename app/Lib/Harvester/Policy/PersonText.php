<?php
namespace App\Lib\Harvester\Policy;

/**
 * Text a person wrote, as the content check reads it (spec 4.3): the fields the facade passes (the
 * request, its columns, a steering note, an answer...) by name, each a string or a list of strings, in
 * a fixed order and with a plain label, plus the search's request as context when a change is checked
 * ("search_request": a harmless search given a harmful column or note is judged as a whole). Blank
 * fields are left out. The rendered text is what the cache, the log's digest and the classifier read.
 */
final class PersonText
{
    /** Field name => its label, in the order the text is written. Fields not listed come after, labelled by their name. */
    private const LABELS = [
        'search_request' => 'the search\'s request (context)',
        'search_columns' => 'the search\'s columns (context)',
        'prompt' => 'request',
        'request' => 'request',
        'columns' => 'columns',
        'column_descriptions' => 'column descriptions',
        'location' => 'location',
        'template_hint' => 'example template',
        'answer' => 'answer to the search\'s question',
        'note' => 'steering note',
        'guidance' => 'steering note',
        'reason' => 'reason given with a keep or cut mark',
        'reasons' => 'reasons given with keep, cut or cell marks',
        'kind' => 'one row is',
        'criteria' => 'a row counts when it',
        'keywords' => 'search keywords',
        'seeds' => 'seed URLs',
        'hints' => 'hints for the plan',
        'skipped_sites' => 'sites to skip',
        'message' => 'message',
    ];

    /** @var array<string, string|list<string>> */
    private readonly array $fields;

    /** @param array<string, mixed> $fields */
    public function __construct(array $fields)
    {
        $clean = [];
        // Line ends as one (a browser's form sends CRLF): the same words are the same text, to the cache and the model alike.
        $text = static fn($x): string => is_scalar($x) ? trim(str_replace(["\r\n", "\r"], "\n", (string) $x)) : '';
        foreach ($fields as $k => $v) {
            if (is_array($v)) {
                $list = array_values(array_filter(array_map($text, $v), static fn(string $x): bool => $x !== ''));
                if ($list !== []) { $clean[(string) $k] = $list; }
            } elseif (($t = $text($v)) !== '') {
                $clean[(string) $k] = $t;
            }
        }
        $order = array_flip(array_keys(self::LABELS));
        uksort($clean, static fn(string $a, string $b): int => ($order[$a] ?? 999) <=> ($order[$b] ?? 999) ?: strcmp($a, $b));
        $this->fields = $clean;
    }

    /** True when nothing is left to check (every field blank). */
    public function isEmpty(): bool { return $this->fields === []; }

    /** @return array<string, string|list<string>> */
    public function fields(): array { return $this->fields; }

    /** The text as the classifier reads it: one "label: value" line per field (a list joined with "; "). */
    public function render(): string
    {
        $lines = [];
        foreach ($this->fields as $k => $v) {
            $label = self::LABELS[$k] ?? str_replace('_', ' ', $k);
            $lines[] = $label . ': ' . (is_array($v) ? implode('; ', $v) : $v);
        }
        return implode("\n", $lines);
    }

    /** Only what the person wrote (no context field), for the rules: a hint is never about the context alone. */
    public function ownText(): string
    {
        $parts = [];
        foreach ($this->fields as $k => $v) {
            if (str_starts_with($k, 'search_')) { continue; }
            $parts[] = is_array($v) ? implode('; ', $v) : $v;
        }
        return implode("\n", $parts);
    }
}
