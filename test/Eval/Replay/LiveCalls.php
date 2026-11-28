<?php
namespace App\Test\Eval\Replay;

use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Llm\{LlmAnswer, LlmCall, LlmReplay, RecordedModels, RunTape, SearchCall, TimeMarks};

/**
 * An offline replay in which the calls of some purposes are asked live, for a change that only
 * adds calls of its own at a point of the pass (a parked change's `records` purposes: the kind
 * net's kind_check at each pass end). Everything else is the replay's (LlmReplay): every other
 * LLM call, every search and page read, the time marks. A call of a live purpose is asked live
 * only when the recording holds no call of that purpose (it was made with the change off); a
 * recording that holds some answers them itself.
 *
 * Each live call is kept with the pass it was asked in (calls()), as a recorder would keep it, so
 * bin/replay-record.php can add it to that pass's recording: the replay of the recording then
 * runs with the change on and answers its calls exactly. The asking is the caller's ($ask: a
 * process that may reach the model; the replay's own process reaches nothing). Its spend is capped:
 * a call that could take the spend past the cap is not asked, and the replay is marked so (capped()):
 * a capped replay must not be written into any recording.
 */
final class LiveCalls implements RunTape, TimeMarks, RecordedModels
{
    private ?LlmReplay $replay = null;
    /** The replayed pass running (its start state asked for): -1 before the first. */
    private int $pass = -1;
    /** @var list<array{pass: int, call: LlmCall, answer: LlmAnswer, usd: float, usage: array}> */
    private array $calls = [];
    private float $spent = 0.0;
    private bool $capped = false;
    /** @var list<string> */
    private array $failed = [];

    /**
     * @param list<string> $purposes the purposes asked live (when the recording holds none of them)
     * @param callable(LlmCall): array{answer: LlmAnswer, usd: float, usage?: array} $ask asks the model, with what the call cost (its real usage)
     * @param float $capUsd the most the live calls may spend in all
     * @param float $reserveUsd what one call may cost at most beyond its prompt (its answer), counted before it is asked
     */
    public function __construct(private readonly array $purposes, private $ask, private readonly float $capUsd, private readonly float $reserveUsd = 0.02) {}

    /** This tape over a replay. */
    public function over(LlmReplay $replay): self
    {
        $this->replay = $replay;
        return $this;
    }

    public function play(LlmCall $call, callable $live): LlmAnswer
    {
        $replay = $this->replay ?? throw new \LogicException('LiveCalls over no replay');
        if (!in_array($call->purpose, $this->purposes, true) || in_array($call->purpose, $replay->purposes(), true)) {
            return $replay->play($call, $live);
        }
        // Its prompt's tokens (about 4 characters each) and its answer's reserve, before it is asked.
        $before = \App\Lib\Harvester\LlmMeter::usd($call->model, \App\Lib\Harvester\LlmMeter::estimate($call->text()), 0) + $this->reserveUsd;
        if ($this->spent + $before > $this->capUsd + 1e-9) {
            $this->capped = true;
            return LlmAnswer::failed(new \RuntimeException(sprintf('live calls capped at $%.2f ($%.4f spent)', $this->capUsd, $this->spent)));
        }
        try {
            $got = ($this->ask)($call);
        } catch (\Throwable $e) {
            $this->failed[] = $call->purpose . ': ' . $e->getMessage();
            return LlmAnswer::failed($e);
        }
        $this->spent += (float) $got['usd'];
        if ($got['answer']->error !== null) { $this->failed[] = $call->purpose . ': ' . (string) ($got['answer']->error['message'] ?? ''); }
        $this->calls[] = ['pass' => max(0, $this->pass), 'call' => $call, 'answer' => $got['answer'], 'usd' => (float) $got['usd'], 'usage' => (array) ($got['usage'] ?? [])];
        return $got['answer'];
    }

    /** The replay's recorded models (a purpose asked live has none: the engine's model is asked). */
    public function recordedModel(string $purpose, string $caller, ?string $named = null): ?array
    {
        return $this->replay?->recordedModel($purpose, $caller, $named);
    }

    public function search(SearchCall $call, callable $live): HttpResponse
    {
        return ($this->replay ?? throw new \LogicException('LiveCalls over no replay'))->search($call, $live);
    }

    public function page(SearchCall $call, callable $live): HttpResponse
    {
        return ($this->replay ?? throw new \LogicException('LiveCalls over no replay'))->page($call, $live);
    }

    public function state(array $state): void
    {
        $this->pass++;
        ($this->replay ?? throw new \LogicException('LiveCalls over no replay'))->state($state);
    }

    public function passed(string $mark, bool $onClock): bool
    {
        return ($this->replay ?? throw new \LogicException('LiveCalls over no replay'))->passed($mark, $onClock);
    }

    /** The recording's purposes and the live ones: a change whose calls are asked live is not turned off (Parked::unrecorded). @return list<string> */
    public function purposes(): array
    {
        $out = array_values(array_unique([...($this->replay?->purposes() ?? []), ...$this->purposes]));
        sort($out);
        return $out;
    }

    /** @return list<array{pass: int, call: LlmCall, answer: LlmAnswer, usd: float, usage: array}> the live calls, in order, each with the replayed pass it was asked in (0 first) */
    public function calls(): array
    {
        return $this->calls;
    }

    public function spent(): float
    {
        return $this->spent;
    }

    /** True when a call was not asked for the cap: the replay is not the change's. */
    public function capped(): bool
    {
        return $this->capped;
    }

    /** @return list<string> the live calls that failed */
    public function failed(): array
    {
        return $this->failed;
    }

    /**
     * What was asked, per pass (the passes' run ids, in order), for the replay's result.
     *
     * @param list<string> $passes
     * @return array<string, mixed>
     */
    public function report(array $passes): array
    {
        $byPass = [];
        foreach ($this->calls as $c) {
            $run = $passes[$c['pass']] ?? (string) $c['pass'];
            $byPass[$run] = ($byPass[$run] ?? 0) + 1;
        }
        return ['purposes' => $this->purposes, 'calls' => count($this->calls), 'by_pass' => $byPass, 'usd' => round($this->spent, 6),
            'capped' => $this->capped, 'failed' => $this->failed];
    }
}
