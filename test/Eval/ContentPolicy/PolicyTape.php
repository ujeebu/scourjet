<?php
namespace App\Test\Eval\ContentPolicy;

use App\Lib\Harvester\Llm\{LlmAnswer, LlmCall, LlmTape};

/**
 * The content check's classifier answers, recorded once and replayed offline (the eval gate, spec 7.1).
 * As a recorder it lets each call through ($live, or an $inner tape: a test's scripted answers) and
 * keeps the answer with its usage, under the call's exact key (LlmCall::key: the purpose, the pinned
 * model, the whole prompt, the schema and the options). As a replay it answers from the recording only,
 * by that exact key, and never reaches the model: a call it has no answer for (the prompt, the model,
 * the eval set or the text changed) fails, and is listed (misses()), so the gate says to record again.
 * Only the content check's own calls (purpose "policy") are kept. As a dry run (dryRun) it answers what an
 * earlier recording kept and asks nothing: each other call is listed (wouldAsk()), with its prompt, so the
 * recorder's --dry-run says what a recording would ask and cost. Recorder, dry run and replay key a call the
 * same way: by LlmCall::key, built by TaphraLlm from the classifier's role, model, messages, schema and
 * options only (nothing of the AI layer's configuration enters it).
 */
final class PolicyTape implements LlmTape
{
    /** @var array<string, array<string, mixed>> key => {item, model, answer} */
    private array $calls = [];
    /** @var list<string> */
    private array $missed = [];
    private string $item = '';
    /** The milliseconds the model took for the calls since forItem() (a recording's own, or measured while recording). */
    private int $ms = 0;
    private bool $timed = false;
    /** Whether the current item's calls reached the model (asked live), not only the answers kept from an earlier recording. */
    private bool $asked = false;
    /** @var array<string, array{item: string, model: string, prompt: string, room: int}> a dry run's calls not kept, by key */
    private array $wouldAsk = [];

    /** @param array<string, array<string, mixed>> $keep answers recorded before (a resumed recording): reused, never asked again */
    private function __construct(private readonly string $mode, private readonly ?LlmTape $inner = null, private readonly array $keep = []) {}

    /** @param array<string, array<string, mixed>> $keep calls of an earlier recording under the same policy version, kept as they are */
    public static function recorder(?LlmTape $inner = null, array $keep = []): self
    {
        return new self('record', $inner, $keep);
    }

    /**
     * A dry run over the calls $keep (an earlier recording's): those answered from it, the others listed (wouldAsk()) and
     * never asked. @param array<string, array<string, mixed>> $keep
     */
    public static function dryRun(array $keep): self
    {
        return new self('dry', null, $keep);
    }

    /** A replay of the recording in $file (its calls; none when it does not exist). */
    public static function replay(string $file): self
    {
        $t = new self('replay');
        $t->calls = (array) (self::read($file)['calls'] ?? []);
        return $t;
    }

    /** @return array<string, mixed> the recording's file, [] when there is none */
    public static function read(string $file): array
    {
        if (!is_file($file)) { return []; }
        $a = json_decode((string) file_get_contents($file), true);
        return is_array($a) ? $a : [];
    }

    /** The eval item the next calls are for (the recording's index). */
    public function forItem(string $id): void { $this->item = $id; $this->ms = 0; $this->timed = false; $this->asked = false; }

    /** True when the current item's calls reached the model: only those are spent now (a kept answer's cost was spent before). */
    public function itemAsked(): bool { return $this->asked; }

    /** @return array<string, array{item: string, model: string, prompt: string, room: int}> a dry run's calls a recording would ask, by key */
    public function wouldAsk(): array { return $this->wouldAsk; }

    /** The model's time for the current item's calls, as recorded (null when the recording kept none: an older one). */
    public function itemMs(): ?int { return $this->timed ? $this->ms : null; }

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        $key = $call->key();
        if ($this->mode === 'replay') {
            $e = $this->calls[$key] ?? null;
            if (!is_array($e) || !is_array($e['answer'] ?? null)) {
                $this->missed[] = $this->item !== '' ? $this->item : $key;
                return LlmAnswer::failed(new \RuntimeException('Not in the recording: record the eval set again (bin/policy-eval.php --record).'));
            }
            if (is_int($e['ms'] ?? null)) { $this->ms += $e['ms']; $this->timed = true; }
            return LlmAnswer::fromArray($e['answer']);
        }
        if (is_array($this->keep[$key]['answer'] ?? null)) {
            $this->calls[$key] = $this->keep[$key];
            return LlmAnswer::fromArray($this->keep[$key]['answer']);
        }
        if ($this->mode === 'dry') {
            if ($call->purpose === \App\Lib\Harvester\Policy\PolicyClassifier::PURPOSE) {
                $this->wouldAsk[$key] ??= ['item' => $this->item, 'model' => $call->model,
                    'prompt' => \App\Lib\Harvester\Llm\TaphraLlm::promptText($call->messages, $call->schema),
                    'room' => \App\Lib\Harvester\Llm\TaphraLlm::outputRoom($call->kind, $call->params)];
            }
            return LlmAnswer::failed(new \RuntimeException('A dry run asks nothing.'));
        }
        $this->asked = true;
        $t0 = hrtime(true);
        $answer = $this->inner !== null ? $this->inner->play($call, $live) : $live();
        $ms = (int) round((hrtime(true) - $t0) / 1e6);
        $this->ms += $ms;
        $this->timed = true;
        if ($call->purpose === \App\Lib\Harvester\Policy\PolicyClassifier::PURPOSE) {
            // Each call's own time, kept with its answer: a replay's report gives the real p50 and p95.
            $this->calls[$key] = ['item' => $this->item, 'model' => $call->model, 'ms' => $ms, 'answer' => $answer->toArray($call->model)];
        }
        return $answer;
    }

    /** @return array<string, array<string, mixed>> */
    public function calls(): array { return $this->calls; }

    /** @return list<string> the items (or keys) a replay had no answer for */
    public function misses(): array { return $this->missed; }

    /**
     * Writes the recording: $meta (model, policy version, when, cost) and every call. $cut: the run stopped before the end of
     * the set (its --max-usd), so the kept answers it did not reach are written too, never lost; a whole run writes only
     * the calls the set makes now. @param array<string, mixed> $meta
     */
    public function save(string $file, array $meta, bool $cut = false): void
    {
        if ($cut) { $this->calls += array_filter($this->keep, static fn($e): bool => is_array($e['answer'] ?? null)); }
        ksort($this->calls);
        $out = ['_comment' => 'The content check\'s classifier answers for the eval set (test/fixtures/content-policy/eval.json), recorded live once by '
            . 'bin/policy-eval.php --record and replayed offline by ContentPolicyEvalGateTest. Keyed by the exact call (LlmCall::key): a change to the '
            . 'prompt, the model, the policy or the set misses, and the gate says to record again.'] + $meta + ['calls' => $this->calls];
        $tmp = $file . '.tmp';
        file_put_contents($tmp, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
        rename($tmp, $file);
    }
}
