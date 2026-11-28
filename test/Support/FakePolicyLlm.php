<?php
namespace App\Test\Support;

use App\Lib\Harvester\Llm\{Llm, SpendProbe, Usage};

/**
 * The content check's classifier, made up for the tests: it refuses a text that holds one of $refuse's
 * words (as category => words), allows any other, and meters each call as the API would report it
 * ($usage, priced by ModelPrices through the open spend probes). $fail makes every call fail, as an
 * outage or a timeout does. Its calls (the person's text block) are kept.
 */
final class FakePolicyLlm implements Llm
{
    public const MODEL = 'claude-haiku-4-5-20251001';

    /** @var list<string> the person's text of each call */
    public array $calls = [];
    public bool $fail = false;
    /** @var list<\Throwable> failures thrown by the next calls, in order, before any answer (a 429, a 529, a timeout) */
    public array $failNext = [];
    public float $confidence = 0.95;
    public string $severity = 'normal';

    /** @param array<string, list<string>> $refuse category => words */
    public function __construct(private readonly array $refuse = [], private readonly Usage $usage = new Usage(1500, 40)) {}

    /** The dollars one call costs ($usage at the model's rates). */
    public function usdPerCall(): float
    {
        return \App\Lib\Harvester\Llm\ModelPrices::usd(self::MODEL, $this->usage);
    }

    public function complete(array $messages, array $opts = []): string
    {
        throw new \LogicException('the content check asks for a structured answer');
    }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        $user = (string) ($messages[1]['content'] ?? '');
        $text = preg_match('~<person_text>\n(.*?)\n</person_text>~s', $user, $m) === 1 ? $m[1] : $user;
        $this->calls[] = $text;
        if ($this->failNext !== []) { throw array_shift($this->failNext); }
        if ($this->fail) { throw new \RuntimeException('cURL error 28: Operation timed out after 5000 milliseconds'); }
        SpendProbe::add((string) ($opts['model'] ?? self::MODEL), $this->usage);
        $lower = mb_strtolower($text);
        foreach ($this->refuse as $category => $words) {
            foreach ($words as $w) {
                if (str_contains($lower, mb_strtolower($w))) {
                    return ['decision' => 'refuse', 'category' => $category, 'severity' => $this->severity, 'confidence' => $this->confidence];
                }
            }
        }
        return ['decision' => 'allow', 'category' => 'none', 'severity' => 'normal', 'confidence' => 0.97];
    }
}
