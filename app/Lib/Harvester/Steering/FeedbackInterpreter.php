<?php
namespace App\Lib\Harvester\Steering;

use App\Lib\Harvester\Llm\Llm;

final class FeedbackInterpreter
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'guidance' => ['type' => 'string'],
            'exclude_rules' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => ['field' => ['type' => 'string'], 'equals' => ['type' => 'string'], 'contains' => ['type' => 'string']],
                'required' => ['field'],
            ]],
            'positives' => ['type' => 'array', 'items' => ['type' => 'object']],
            'negatives' => ['type' => 'array', 'items' => ['type' => 'object']],
            'reextract_rules' => ['type' => 'array', 'items' => [
                'type' => 'object',
                'properties' => [
                    'field' => ['type' => 'string'],
                    'equals' => ['type' => 'string'],
                    'contains' => ['type' => 'string'],
                    'note' => ['type' => 'string'],
                ],
                'required' => ['field'],
            ]],
        ],
        'required' => ['guidance'],
    ];

    public function __construct(private readonly Llm $llm, private readonly string $model) {}

    /**
     * @param list<array{verdict:string,reason:string,row:array<string,mixed>}> $feedback
     * @param string $blanket Optional blanket (general) feedback text embedded in the review CSV
     *                        via leading `# guidance:` comment lines. Folded into LLM guidance.
     * @param int $maxTokens the answer's output room (0: the client's own); a longer answer is cut and fails
     * @param list<string> $columns the search's column names: a rule may name only these (none given: the prompt as before)
     */
    public function interpret(string $objective, array $feedback, SteeringProfile $prior, string $blanket = '', int $maxTokens = 0, array $columns = []): SteeringProfile
    {
        // Nothing to interpret only when there are neither row verdicts NOR a blanket note.
        // A note-only steer (guidance, no keep/cut marks) must still be folded in — otherwise
        // the operator's note is silently dropped.
        if ($feedback === [] && trim($blanket) === '') {
            return $prior;
        }
        [$messages, $opts] = $this->call($objective, $feedback, $prior, $blanket, $maxTokens, $columns);
        $out = $this->llm->extract(self::SCHEMA, $messages, $opts);

        return SteeringProfile::fromArray($out);
    }

    /**
     * The call interpret() makes: its messages and options (the prompt a gate prices before it is sent: AiActions).
     * @return array{0: list<array{role:string,content:string}>, 1: array<string,mixed>}
     */
    public function call(string $objective, array $feedback, SteeringProfile $prior, string $blanket = '', int $maxTokens = 0, array $columns = []): array
    {
        $system = 'You convert user feedback on harvested rows into durable steering for the next run. '
            . 'Produce: (1) concise natural-language guidance (fold any BLANKET GUIDANCE text in); '
            . '(2) exclude_rules — deterministic field rules (field + equals/contains) for clearly-excludable rows; '
            . '(3) positives/negatives — representative example rows the user wants more of / rejected; '
            . '(4) reextract_rules — for rows with verdict=correct, capture the generalizable mis-extraction '
            . 'pattern as rules (field + contains/equals + note), e.g. "name resembling the site host". '
            . 'Merge with the prior profile; keep rules tight and safe. '
            . 'GUARDRAILS: steering may only refine HOW the existing objective is pursued — sharpening source '
            . 'quality, precision, and coverage. It must NEVER expand or change the objective, introduce unrelated '
            . 'entities, or steer toward non-extractable sources (social media, maps). If the user guidance conflicts '
            . 'with the objective, keep the objective and apply only the on-scope part.';

        // The person's notes and the rules dropped before are the profile's own (SteeringProfile::carrying): the interpreter is not asked to rewrite them.
        $user = "OBJECTIVE: {$objective}\n"
            . 'PRIOR PROFILE: ' . json_encode(array_diff_key($prior->toArray(), ['notes' => 1, 'dropped_rules' => 1]), JSON_UNESCAPED_UNICODE) . "\n"
            . 'NEW FEEDBACK: ' . json_encode($feedback, JSON_UNESCAPED_UNICODE) . "\n"
            . ($columns !== [] ? 'COLUMNS (the only fields an exclude or re-extract rule may name; a rule on any other field checks nothing): '
                . implode(', ', array_map('strval', $columns)) . "\n" : '');

        if ($blanket !== '') {
            $user .= 'BLANKET GUIDANCE: ' . $blanket . "\n";
        }

        return [[
            ['role' => 'system', 'content' => $system],
            ['role' => 'user', 'content' => $user],
        ], ['model' => $this->model] + ($maxTokens > 0 ? ['max_tokens' => $maxTokens] : [])];
    }

    /** The output schema of the call (its worst cost counts it). @return array<string,mixed> */
    public static function schema(): array { return self::SCHEMA; }
}
