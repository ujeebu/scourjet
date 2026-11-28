<?php
namespace App\Test\Support;

use App\Lib\Harvester\Llm\{Llm, SpendProbe, Usage};

/**
 * An AI for the assistant's tests: it answers a question's call (the schema has answer_kind: Assist\AnswerPrompt) with $answer
 * (an array; a Throwable it throws instead), records each such call's messages and options, and, given a usage, reports it as
 * the AI client does (SpendProbe), so the call is metered. Any other call (a steering note's reading) gets the steering shape
 * with the note's words as its guidance. Nothing leaves the process.
 */
final class FakeAnswerLlm implements Llm
{
    public int $calls = 0;
    /** @var list<array{role: string, content: string}> */
    public array $messages = [];
    /** @var array<string, mixed> */
    public array $opts = [];

    public function __construct(public array|\Throwable $answer = [], public ?Usage $usage = null) {}

    public function complete(array $messages, array $opts = []): string { return ''; }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        if (!isset($schema['properties']['answer_kind'])) {
            $note = preg_match('/BLANKET GUIDANCE: (.*)/', (string) (end($messages)['content'] ?? ''), $m) ? trim($m[1]) : '';
            return ['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
        }
        $this->calls++;
        [$this->messages, $this->opts] = [$messages, $opts];
        if ($this->usage !== null) { SpendProbe::add((string) ($opts['model'] ?? ''), $this->usage); }
        if ($this->answer instanceof \Throwable) { throw $this->answer; }
        return $this->answer;
    }

    /** The question's answer as the model gives it. @param list<array<string, string>> $facts @param list<array<string, string>> $filters */
    public static function answer(string $text, array $facts = [], array $filters = [], string $kind = 'answer'): array
    {
        return ['answer_kind' => $kind, 'text' => $text, 'facts' => $facts, 'filters' => $filters];
    }
}
