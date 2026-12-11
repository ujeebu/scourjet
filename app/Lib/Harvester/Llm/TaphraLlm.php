<?php
namespace App\Lib\Harvester\Llm;

use App\Lib\Harvester\LlmMeter;
use App\Lib\Harvester\Money\{ActiveSpendGuard, SpendRefused, WorstCost};
use Taphra\Ai\AI;

/**
 * Live implementation. Requires the Taphra AI layer to be configured beforehand
 * (ai.yml or AI::configure([...])). Optionally records usage to an LlmMeter by role.
 *
 * While a tape is active (ActiveLlmTape) every call goes through it, keyed by its role (the
 * purpose), model, messages, schema and options: a recorder (LlmRecorder) lets the model answer
 * and keeps the answer; a replay (LlmReplay) answers from a recording and never reaches the
 * model. The meter records the usage the answer carries, so a replay spends what the run spent.
 *
 * The usage is the API's own count (Usage::fromApi: input, output, cache writes and reads), for a
 * completion and a structured extract alike, priced at the model's rates (ModelPrices). It is
 * estimated from text length only when the provider reports none (a local model). A call whose
 * answer failed after the model gave it (cut at the output limit: AnswerCut; unreadable) is
 * metered too: it was billed. Every call's usage also goes to the open SpendProbes; one that no
 * meter and no probe counted is written to the error log (Unmetered). While a call gate is set
 * (ActiveCallGate: a person's action outside a pass), a call its funds cannot cover at its worst
 * cost is refused before it is made.
 *
 * Each request is shaped for the model it carries (ModelRequest): the provider's configured model for
 * an extract (it sends no model of its own unless $sendsModel), the caller's for a completion that
 * names one. A current Claude model (claude-haiku-5-5, claude-sonnet-5-5) is sent no sampling
 * parameter, an output room for its tokenizer and its thinking, the effort of its kind of call (Effort:
 * harvester.yml ai.effort, by the call's purpose), and, through ScourJet's Anthropic
 * client (AnthropicClient), its structured answer without a forced tool where it refuses one; an
 * answer it declined (stop reason refusal) is an AnswerRefused error, billed. A request to any other
 * model is sent exactly as before. A call's key (LlmCall) is the caller's: none of this changes it.
 * A call is priced at the model that answered it, as the API names it (LlmAnswer::$model, kept in a
 * recording), else at the one the call names; a replay asks the models its recording used.
 */
final class TaphraLlm implements Llm, NamesModels
{
    /**
     * Output room of a structured answer: a page of a hundred entries does not fit the providers'
     * 4096 default, and an answer cut there arrives empty. Within every configured model's output limit.
     */
    public const EXTRACT_MAX_TOKENS = 16000;

    /** The providers' default output room of a completion (Taphra's), counted for a completion's worst cost when the caller sets none. */
    public const COMPLETE_MAX_TOKENS = 4096;

    /** The stop reasons that say the model's output limit cut the answer (Anthropic, OpenAI and Ollama). */
    private const CUT = ['max_tokens', 'length'];

    /**
     * @param bool $sendsModel an extract asks the provider for the call's model by name (the content check's client: the model
     *        pinned in its policy is the one asked, as the eval recorded it). Off for every other client, whose extract asks the
     *        provider's configured model, as it always has (changing that would change every hosted call).
     */
    public function __construct(
        private readonly string $defaultModel = '',   // '' : Models::fast(), the setting's
        private readonly ?LlmMeter $meter = null,
        private readonly string $role = 'llm',
        private readonly ?string $provider = null,
        private readonly bool $sendsModel = false,
    ) {}

    /** Set on a copy by namingModels(): its extracts send the call's model on an Anthropic provider (RoleModels). */
    private bool $namesModels = false;

    /** The provider name a client routed by the install's roles carries (Settings\Routing); null asks the same. */
    public const ROUTED = 'routed';

    /** @var (\Closure(Usage): Usage)|null how the attempt being made prices its usage (a routed connection's rates) */
    private ?\Closure $attemptPricing = null;

    /** Whether the attempt being made is on a connection whose calls hold no dollars (a local or self-priced endpoint). */
    private bool $attemptFree = false;

    /** @var array<string, true> connections whose key an API refused in this process: never asked again here */
    private static array $refusedConnections = [];

    /** The provider this client asks by name (null: the configured default; hosted, ScourJet's Anthropic client). */
    public function providerName(): ?string
    {
        return $this->provider;
    }

    public function namingModels(): Llm
    {
        $copy = clone $this;
        $copy->namesModels = true;
        return $copy;
    }

    /** Whether an extract sends the call's model by name: the client pins it, or it was asked to name models and the provider is Anthropic's. */
    private function sendsNamed(): bool
    {
        return $this->sendsModel || ($this->namesModels
            && ($this->provider ?? (\App\Lib\Account\Edition::isHosted() ? 'anthropic' : \Taphra\Ai\AiConfig::defaultProvider())) === 'anthropic');
    }

    /**
     * What an extract sends the provider: its output room, a caller's sampling setting (the drafting settings: Planner::DRAFTING),
     * and, for a client that sends its model ($sendsModel), the model by name. @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    public static function extractSettings(array $opts, int $max, string $model, bool $sendsModel, ?string $sent = null): array
    {
        // A current Claude model refuses a sampling parameter (ModelRequest): none is sent to it. $sent: the model the
        // request carries (the provider's configured one when the client sends none), $model when not said.
        $sampling = ModelRequest::takesSampling($sent ?? $model) ? array_intersect_key($opts, ['temperature' => true]) : [];
        return ['max_tokens' => $max] + $sampling + ($sendsModel && $model !== '' ? ['model' => $model] : []);
    }

    public function complete(array $messages, array $opts = []): string
    {
        // LLM spend cap (separate from data-provider credits): once the run's LLM
        // budget is hit, stop calling the model and degrade to empty.
        if ($this->meter()?->overBudget()) {
            return '';
        }
        // The pass was stopped or paused: no new call (ActiveHalt); the engine stops at its next check.
        if (ActiveHalt::halted()) { return ''; }
        // Hosted: once the provider refused ScourJet's key, no further call is made (AiRefusal).
        if (($refused = \App\Lib\Account\AiRefusal::tripped()) !== null) { throw $refused; }
        $caller = ActiveLlmTape::get() !== null ? self::caller() : '';
        // The model the call names (its key's) and the one the request carries, and the output room it is given for it (its
        // thinking and tokenizer: ModelRequest). A replay asks the models its recording used (RecordedModels).
        [$model, $sent] = $this->models('complete', $opts, $caller);
        $effort = Effort::of($this->role);   // how much a current model thinks for this kind of call (harvester.yml ai.effort)
        $room = self::roomOf($sent, 'complete', $opts, $this->role);
        $worst = self::dearer($model, $sent);
        // The pass's AI meter holds the call's worst inside what its caps leave before it is made (LlmMeter::hold: hosted the
        // credit limit holds the AI with the pages); one that does not fit is not made, as a call past the cap is not.
        $meter = $this->meter();
        // A local provider's call (Ollama) costs nothing whatever its model: it holds nothing, and no gate or guard is asked.
        $local = $this->onLocal();
        $hold = $meter?->hold($local ? 0.0 : WorstCost::call($worst, self::promptText($messages, null), $room));
        if ($meter !== null && $hold === null) { return ''; }
        try {
            // A person's action outside a pass (Service\AiActions): a call its funds cannot cover at its worst is refused here, unmade.
            if (!$local) { ActiveCallGate::before($worst, self::promptText($messages, null), $room); }
            // Under a spend guard (a search with an allowance): the call's worst cost reserved first; one that does not fit is not made.
            try { $ticket = $local ? null : self::reserve($worst, self::promptText($messages, null), $room); } catch (SpendRefused) { return ''; }
            SpendProbe::attempt();   // a sign of life of the step that makes it, however the call ends (an outage included)
            $reached = new \ArrayObject();   // set once the model itself is asked (not a recording); an object, so the closures share it
            $answer = $this->guarded($ticket, fn(): LlmAnswer => $this->answer(new LlmCall($this->role, $model, 'complete', $messages, null, $opts, $caller),
                fn(): LlmAnswer => $this->routed($model, $sent, $effort, function (\Taphra\Ai\ProviderInterface $client, ?string $asked) use ($messages, $opts, $sent, $room, $reached): LlmAnswer {
                    $reached['model'] = true;
                    // What the provider is given: the caller's options, without a sampling parameter for a model that refuses one,
                    // and a current model's output room (an older model's options are the caller's, exactly). A routed call asks
                    // its connection's model.
                    $given = ModelRequest::options($asked ?? $sent, $opts);
                    if (ModelRequest::isCurrent($asked ?? $sent)) { $given['max_tokens'] = $room; }
                    if ($asked !== null) { $given['model'] = $asked; }
                    try {
                        $reply = $client->complete($messages, $given);
                    } catch (\Throwable $e) {
                        \App\Lib\Account\AiRefusal::note($e);
                        return LlmAnswer::failed($e);
                    }
                    $content = (string) ($reply['content'] ?? '');
                    // The API's own usage (the raw answer's, cache use included); estimated only when the provider reports none.
                    $usage = $this->onProvider(self::usageOf(is_array($reply['raw']['usage'] ?? null) ? $reply['raw']['usage'] : (array) ($reply['usage'] ?? []))
                        ?? Usage::estimated(LlmMeter::estimate($this->messagesText($messages)), LlmMeter::estimate($content)));
                    // The model that answered, as the API names it: the call is priced at its rates.
                    $answered = is_string($reply['raw']['model'] ?? null) ? $reply['raw']['model'] : null;
                    // A declined answer (stop reason refusal) is an error that says so, billed; never a text to read.
                    $refused = AnswerRefused::of(['stop_reason' => $reply['stop_reason'] ?? ''] + (array) ($reply['raw'] ?? []));
                    if ($refused !== null) { return LlmAnswer::failed($refused, $content, $usage, $answered); }
                    return LlmAnswer::of($content, null, $usage, $answered);
                })));
            $this->record($model, $answer, $ticket, isset($reached['model']));
            $answer->rethrow();
            AiProviderFailure::noteServed();   // the provider answered: a pass tells its own failures from a page's (AiProviderFailure)
            \App\Lib\Account\AiModelRefusal::served($sent);   // hosted: a refusal kept for this model is over
            return $answer->content;
        } finally {
            $meter?->release($hold);
        }
    }

    public function extract(array $schema, array $messages, array $opts = []): array
    {
        if ($this->meter()?->overBudget()) {
            return [];
        }
        if (ActiveHalt::halted()) { return []; }
        if (($refused = \App\Lib\Account\AiRefusal::tripped()) !== null) { throw $refused; }
        $caller = ActiveLlmTape::get() !== null ? self::caller() : '';
        // The model the call names (its key's) and the one the request carries (the provider's configured one, unless this
        // client sends its own; a replay's: the recording's, RecordedModels), and the output room it is given:
        // EXTRACT_MAX_TOKENS or the caller's own (a shorter answer asked again: Planner), for its model (a current model's
        // tokenizer and thinking: ModelRequest; an older model's room is the caller's, exactly).
        [$model, $sent] = $this->models('extract', $opts, $caller);
        $effort = Effort::of($this->role);   // how much a current model thinks for this kind of call (harvester.yml ai.effort)
        $room = self::roomOf($sent, 'extract', $opts, $this->role);
        $worst = self::dearer($model, $sent);
        // The pass's AI meter holds the call's worst inside what its caps leave before it is made (LlmMeter::hold: hosted the
        // credit limit holds the AI with the pages); one that does not fit is not made, as a call past the cap is not.
        $meter = $this->meter();
        // A local provider's call (Ollama) costs nothing whatever its model: it holds nothing, and no gate or guard is asked.
        $local = $this->onLocal();
        $hold = $meter?->hold($local ? 0.0 : WorstCost::call($worst, self::promptText($messages, $schema), $room));
        if ($meter !== null && $hold === null) { return []; }
        try {
            if (!$local) { ActiveCallGate::before($worst, self::promptText($messages, $schema), $room); }
            try { $ticket = $local ? null : self::reserve($worst, self::promptText($messages, $schema), $room); } catch (SpendRefused) { return []; }
            SpendProbe::attempt();
            $reached = new \ArrayObject();
            $answer = $this->guarded($ticket, fn(): LlmAnswer => $this->answer(new LlmCall($this->role, $model, 'extract', $messages, $schema, $opts, $caller),
                fn(): LlmAnswer => $this->routed($model, $sent, $effort, function (\Taphra\Ai\ProviderInterface $client, ?string $asked) use ($schema, $messages, $model, $sent, $room, $opts, $reached): LlmAnswer {
                    $reached['model'] = true;
                    // The model's raw text is kept for a recording, as the client gave it.
                    $raw = new \ArrayObject();
                    try {
                        // A caller's sampling setting (the drafting settings: Planner::DRAFTING) goes to the provider, for a model that
                        // takes one; the model too for a client that pins it (the content check's). A routed call asks its connection's.
                        $settings = self::extractSettings($opts, $room, $model, $this->sendsNamed(), $asked ?? $sent);
                        if ($asked !== null) { $settings['model'] = $asked; }
                        // Read as ScourJet reads a structured answer (StructuredAnswers), not against the whole schema.
                        $reply = (new CapturingProvider($client, $raw))->withOutputSchema($schema)->complete($messages, $settings);
                        $out = StructuredAnswers::read($reply, $schema);
                    } catch (\Throwable $e) {
                        \App\Lib\Account\AiRefusal::note($e);
                        // An answer the model gave and the layer could not read was billed: its usage is kept. One it declined, or
                        // that its thinking or the output limit cut before any JSON, says so.
                        $content = (string) ($raw['content'] ?? '');
                        $usage = $this->onProvider(self::usageOf((array) ($raw['usage'] ?? [])));
                        $answered = is_string($raw['model'] ?? null) ? $raw['model'] : null;
                        if (($refused = self::refusalIn($raw)) !== null) { return LlmAnswer::failed($refused, $content, $usage, $answered); }
                        if (in_array((string) ($raw['stop_reason'] ?? ''), self::CUT, true)) { return LlmAnswer::failed(new AnswerCut($room), $content, $usage, $answered); }
                        return LlmAnswer::failed($e, $content, $usage, $answered);
                    }
                    $usage = $this->onProvider(self::usageOf((array) ($raw['usage'] ?? [])));
                    // The model that answered, as the API names it: the call is priced at its rates.
                    $answered = is_string($raw['model'] ?? null) ? $raw['model'] : null;
                    // A declined answer (stop reason refusal) is an error that says so, billed, whatever JSON came with it.
                    if (($refused = self::refusalIn($raw)) !== null) {
                        return LlmAnswer::failed($refused, (string) ($raw['content'] ?? ''), $usage, $answered);
                    }
                    if (in_array((string) ($raw['stop_reason'] ?? ''), self::CUT, true)) {
                        // Cut at the output limit: billed in full, for an answer that cannot be used.
                        return LlmAnswer::failed(new AnswerCut($room), (string) ($raw['content'] ?? ''), $usage, $answered);
                    }
                    $out = is_array($out) ? $out : [];
                    // The API's own usage; estimated only when the provider reports none (a local model).
                    return LlmAnswer::of((string) ($raw['content'] ?? ''), $out,
                        $usage ?? $this->onProvider(Usage::estimated(LlmMeter::estimate($this->messagesText($messages) . json_encode($schema)), LlmMeter::estimate((string) json_encode($out)))), $answered);
                })));
            $this->record($model, $answer, $ticket, isset($reached['model']));
            $answer->rethrow();
            AiProviderFailure::noteServed();
            \App\Lib\Account\AiModelRefusal::served($sent);
            return $answer->parsed ?? [];
        } finally {
            $meter?->release($hold);
        }
    }

    /**
     * The model a call names (its key's: the caller's, else this client's default) and the model its request carries
     * (sentModel). In a replay of a recording that knows its models (RecordedModels), both are the recording's: the call
     * asks what the run asked, and is priced as the run was, whatever the engine's default is now.
     * @param array<string, mixed> $opts @return array{0: string, 1: string}
     */
    private function models(string $kind, array $opts, string $caller): array
    {
        $model = (string) ($opts['model'] ?? ($this->defaultModel !== '' ? $this->defaultModel : Models::fast()));
        // Self-hosted, the install's routing asks its own model for the one a call names (its role's: Models::asked).
        $model = Models::asked($model);
        $tape = ActiveLlmTape::get();
        if ($tape instanceof RecordedModels && ($pin = $tape->recordedModel($this->role, $caller, $model)) !== null) {
            return [$pin['model'], $pin['answered'] ?? $pin['model']];
        }
        return [$model, $this->sentModel($model, $kind, $opts)];
    }

    /**
     * The model a request carries: the caller's for a client that sends its model ($sendsModel) and for a completion that
     * names one; else the model the provider is configured with (an extract sends none of its own), $model when it has none.
     * @param array<string, mixed> $opts
     */
    private function sentModel(string $model, string $kind, array $opts): string
    {
        if ($this->sendsNamed() || ($kind === 'complete' && is_string($opts['model'] ?? null) && $opts['model'] !== '')) { return $model; }
        $name = $this->provider ?? (\App\Lib\Account\Edition::isHosted() ? 'anthropic' : \Taphra\Ai\AiConfig::defaultProvider());
        $configured = \Taphra\Ai\AiConfig::provider($name)['model'] ?? null;
        return is_string($configured) && trim($configured) !== '' ? trim($configured) : $model;
    }

    /** Of the model a call names and the one it is sent to, the one whose output costs more: a call's worst cost is never under counted. */
    private static function dearer(string $named, string $sent): string
    {
        return ModelPrices::rates($sent)[1] > ModelPrices::rates($named)[1] ? $sent : $named;
    }

    /** The refusal a captured answer ended on (CapturingProvider's), or null. */
    private static function refusalIn(\ArrayObject $raw): ?AnswerRefused
    {
        return AnswerRefused::of(['stop_reason' => $raw['stop_reason'] ?? '', 'stop_details' => $raw['stop_details'] ?? null]);
    }

    /** The meter a call is counted in and capped by: its own, else the pass's while one is set (ActiveLlmMeter). */
    private function meter(): ?LlmMeter
    {
        return $this->meter ?? ActiveLlmMeter::get();
    }

    /**
     * The call's usage to the meter and the open spend probes, failed or not (a failed answer the model gave was billed);
     * under a spend guard it replaces the call's reservation, in credits at the guard's rate. $reached: the model itself
     * answered (a recording's answer was paid when it was recorded: one counted nowhere now is no new spend).
     */
    private function record(mixed $model, LlmAnswer $answer, ?string $ticket = null, bool $reached = true): void
    {
        if ($answer->error !== null && $answer->usage->isZero()) {   // a failure that reached no model cost nothing
            ActiveSpendGuard::release($ticket);
            return;
        }
        // Priced at the model that answered (the API names it), else the one the call names.
        $model = $answer->pricedAt((string) $model);
        $meter = $this->meter();
        $meter?->recordUsage($this->role, $model, $answer->usage);
        if (!SpendProbe::add($model, $answer->usage) && $meter === null && $reached) {
            // Counted nowhere: billed to nobody and in no budget. Said in the log, so a new call site is never silent.
            Unmetered::note($this->role, $model, ModelPrices::usd($model, $answer->usage), self::caller());
        }
        if ($ticket !== null) {
            $rate = ActiveSpendGuard::get()?->rate();
            $usd = ModelPrices::usd($model, $answer->usage);
            $credits = $rate?->credits($usd);
            // An action's call (Service\AiActions): its ticket waits for the action's outcome (ActiveCallGate::hold).
            if (!ActiveCallGate::hold($ticket, $credits, $usd)) {
                $credits !== null ? ActiveSpendGuard::after($ticket, $credits, $usd) : ActiveSpendGuard::afterUnknown($ticket);
            }
        }
    }

    /**
     * Under the process's spend guard, the call's worst cost in credits (WorstCost::ai at the guard's
     * rate) reserved before it is made: its ticket, or null with no guard.
     * @throws SpendRefused when it does not fit, or the guard has no rate to convert at
     */
    private static function reserve(string $model, string $promptText, int $outputRoom): ?string
    {
        $guard = ActiveSpendGuard::get();
        if ($guard === null) { return null; }
        $rate = $guard->rate();
        if ($rate === null) { throw ActiveSpendGuard::refuse('no rate to convert an AI call at', ActiveSpendGuard::NO_RATE); }
        return ActiveSpendGuard::before('ai', $rate->credits(WorstCost::installed()->ai($model, $promptText, $outputRoom)));
    }

    /** $call's answer; when it throws before an answer exists (the outcome is unknown) a reservation counts in full. @param callable(): LlmAnswer $call */
    private function guarded(?string $ticket, callable $call): LlmAnswer
    {
        try {
            return $call();
        } catch (\Throwable $e) {
            ActiveSpendGuard::afterUnknown($ticket);
            throw $e;
        }
    }

    /** The text a call's input is counted from for its worst cost: its messages, and the output schema of an extract. @param list<array{role?:string,content?:mixed}> $messages */
    public static function promptText(array $messages, ?array $schema): string
    {
        $text = implode("\n", array_map(static fn($m) => is_scalar($m['content'] ?? null) ? (string) $m['content'] : (string) json_encode($m['content'] ?? ''), $messages));
        return $schema !== null ? $text . (string) json_encode($schema) : $text;
    }

    /**
     * The output room a call of $kind with $opts, of $purpose, asks of $model, the model its request carries: the caller's
     * (outputRoom), raised on a current model for its tokenizer and, where it may think, for its thinking at the effort
     * of its purpose (ModelRequest::outputRoom, Effort). What the call reserves, and what WorstCost::readingCall counts.
     * @param array<string,mixed> $opts
     */
    public static function roomOf(string $model, string $kind, array $opts, string $purpose): int
    {
        return ModelRequest::outputRoom($model, $kind, self::outputRoom($kind, $opts), Effort::of($purpose));
    }

    /** A call's output room: the caller's max_tokens, else 4096 for a completion and EXTRACT_MAX_TOKENS for an extract. @param array<string,mixed> $opts */
    public static function outputRoom(string $kind, array $opts): int
    {
        $max = $opts['max_tokens'] ?? null;
        if ($kind === 'extract') { return is_int($max) && $max > 0 ? $max : self::EXTRACT_MAX_TOKENS; }   // as extract() sends it
        return is_numeric($max) && $max > 0 ? (int) ceil((float) $max) : self::COMPLETE_MAX_TOKENS;     // as the providers read it
    }

    /**
     * $u as the provider this client asks bills it: a local provider's call (Ollama, on the person's own hardware:
     * ModelPrices::isLocalProvider) is counted and costs nothing. Hosted asks no local provider.
     */
    private function onProvider(?Usage $u): ?Usage
    {
        if ($u === null) { return null; }
        if ($this->attemptPricing !== null) { return ($this->attemptPricing)($u); }
        return $this->onLocal() ? $u->onLocalModel() : $u;
    }

    /**
     * Whether this client's calls hold no dollars: a local provider (Ollama, self-hosted only), or, routed, a first connection
     * priced only at the person's rates (an OpenAI-compatible endpoint: its tokens are capped instead, LlmMeter::setTokenCap).
     */
    private function onLocal(): bool
    {
        if (\App\Lib\Account\Edition::isHosted()) { return false; }
        $first = $this->attemptsFor(Models::fast())[0][0] ?? null;
        if ($first !== null) { return $first->adapter === 'compatible'; }
        return ModelPrices::isLocalProvider($this->provider ?? \Taphra\Ai\AiConfig::defaultProvider());
    }

    /**
     * The connections and models a call that sends $sent is tried on, in order (Settings\Routing: its role's list; a client
     * that names an adapter, the content check's Anthropic, that adapter's first connection), or null when no routing is in
     * force (hosted, a test's own provider): the call goes to the AI layer's provider, as it always did.
     * @return list<array{0: \App\Lib\Settings\Connection, 1: string}>|null
     */
    private function attemptsFor(string $sent): ?array
    {
        $routing = Models::setup();
        if ($routing === null) { return null; }
        if ($this->provider !== null && $this->provider !== self::ROUTED) {
            $c = $routing->firstOf($this->provider);
            return $c === null ? null : [[$c, $sent]];
        }
        return $routing->attempts($routing->roleOf($sent));
    }

    /**
     * The call made: on the AI layer's provider when no routing is in force ($ask with no model of its own), else on its role's
     * connections in order until one answers: a key refused (auth) leaves that connection out for the rest of the process and
     * asks the next; a request the API calls invalid, a declined answer and one cut at its limit are final (another provider
     * would answer the same request no better); a rate limit past its retries, a server error, no connection, a time-out or
     * an answer that is no JSON of the schema asks the next. A local connection never hands a call to a cloud one. A billed
     * attempt that did not answer (an unreadable answer) is counted where it was made, before the next is asked; after a
     * time-out the run log says the first may have charged the call too.
     * @param callable(\Taphra\Ai\ProviderInterface, ?string): LlmAnswer $ask
     */
    private function routed(string $model, string $sent, ?string $effort, callable $ask): LlmAnswer
    {
        $attempts = $this->attemptsFor($sent);
        if ($attempts === null) { return $ask($this->provider($model, $effort), null); }
        $answer = null;
        foreach ($attempts as $i => [$conn, $asked]) {
            if (isset(self::$refusedConnections[$conn->id])) { continue; }
            $own = $conn->adapter === 'compatible';
            $rates = $conn->rates();
            $this->attemptPricing = static fn(Usage $u): Usage => $u->pricedBy($rates, $own);
            try {
                $client = ProviderClients::forConnection($conn, $asked);
                $answer = $ask($client instanceof TakesEffort ? $client->withEffort($effort) : $client, $asked);
            } finally {
                $this->attemptPricing = null;
            }
            if ($answer->usage->unpriced) {
                \App\Lib\Harvester\Provider\ProviderNotices::add('AI calls on ' . $conn->label . ' (' . $conn->id . ') are at rates not set: their tokens are counted, '
                    . 'their dollars are unknown, and each run is capped by tokens. Set its rates in Settings, Providers.');
            }
            if ($answer->error === null) { return $answer; }
            $thrown = $answer->thrown ?? new \RuntimeException((string) ($answer->error['message'] ?? ''));
            $kind = AiCallError::of($thrown);
            if ($kind === AiCallError::AUTH) {
                self::$refusedConnections[$conn->id] = true;
                error_log('SJ AI connection ' . $conn->id . ' (' . $conn->label . ') refused its key: it is not asked again until ScourJet restarts');
            }
            $final = $thrown instanceof AnswerRefused || $thrown instanceof AnswerCut || $kind === AiCallError::INVALID
                || ($kind === null && $answer->usage->isZero() && !str_contains($thrown->getMessage(), 'JSON') && !str_contains($thrown->getMessage(), 'Structured output'));
            $next = null;
            foreach (array_slice($attempts, $i + 1) as $n) { if (!isset(self::$refusedConnections[$n[0]->id])) { $next = $n; break; } }
            if ($final || $next === null || ($conn->isLocal() && !$next[0]->isLocal())) { return $answer; }
            if (!$answer->usage->isZero()) { $this->recordAttempt($asked, $answer); }
            error_log('SJ AI connection ' . $conn->id . ' did not answer (' . ($kind ?? 'unreadable answer') . '); ' . $next[0]->id . ' is asked'
                . ($kind === AiCallError::TIMEOUT ? ': ' . $conn->id . ' may have charged the call too' : ''));
        }
        return $answer ?? LlmAnswer::failed(new AiCallError(AiCallError::AUTH, 'No AI connection of this install can take this call: every one was refused its key, or none serves this role. Check Settings, Providers.'));
    }

    /** A routed attempt that was billed and did not answer, counted in the meter and the open probes before the next is asked. */
    private function recordAttempt(string $model, LlmAnswer $answer): void
    {
        $priced = $answer->pricedAt($model);
        $meter = $this->meter();
        $meter?->recordUsage($this->role, $priced, $answer->usage);
        if (!SpendProbe::add($priced, $answer->usage) && $meter === null) {
            Unmetered::note($this->role, $priced, ModelPrices::usd($priced, $answer->usage), self::caller());
        }
    }

    /** The usage an answer reports (Usage::fromApi), null when none. @param array<string,mixed> $u */
    private static function usageOf(array $u): ?Usage
    {
        return Usage::fromApi($u);
    }

    /**
     * The call's answer: through the active tape, else from the model. An answer the model gave is also kept in the offline
     * corpus when one is configured (Corpus::active(); a replay's tape never asks the model, and keeps nothing).
     * @param callable(): LlmAnswer $live
     */
    private function answer(LlmCall $call, callable $live): LlmAnswer
    {
        $tape = ActiveLlmTape::get();
        $kept = static function () use ($call, $live): LlmAnswer {
            $answer = $live();
            \App\Lib\Harvester\Corpus\Corpus::active()?->keepAnswer($call, $answer);
            return $answer;
        };
        return $tape !== null ? $tape->play($call, $kept) : $kept();
    }

    /** The provider a call of $model goes to; ScourJet's Anthropic client names $effort in what it sends a model that takes one. */
    private function provider(string $model, ?string $effort = null): \Taphra\Ai\ProviderInterface
    {
        // Taphra declares AiRateLimitException in AiException.php, which its autoloader finds only by that name: loaded here, so
        // a provider's 429 is the exception it throws and not "class not found".
        \class_exists(\Taphra\Ai\AiException::class);
        // Tests (SJ_NO_NETWORK=1): the AI clients' calls ask the network guard from here on (NoNetwork::install).
        \App\Lib\Net\NoNetwork::active();
        // Hosted: ScourJet's own Anthropic client (the workspace header, a refused key told apart).
        $provider = (\App\Lib\Account\Edition::isHosted() && in_array($this->provider, [null, 'anthropic'], true)
            ? \App\Lib\Edition\Extensions::keys()->anthropicProvider(\Taphra\Ai\AiConfig::provider('anthropic')) : null)
            ?? AI::provider($this->provider);
        // Taphra's own client: ScourJet's in its place, with the same configuration (ProviderClients: AnthropicClient, each request
        // shaped for its model; self-hosted, OpenAiClient and OllamaClient too, each answer's schema sent as its API takes it). A
        // client of another kind (a test's, a subclass) is used as it is.
        $provider = (new ProviderClients(\App\Lib\Account\Edition::isHosted()))->for($provider);
        if ($provider instanceof TakesEffort) { $provider = $provider->withEffort($effort); }
        if (method_exists($provider, 'withModel')) {
            $provider = $provider->withModel($model);
        }
        return $provider;
    }

    /** The class that asked (outside this layer), for a recording's reports. */
    private static function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 8) as $f) {
            $class = (string) ($f['class'] ?? '');
            if ($class !== '' && !str_starts_with($class, __NAMESPACE__ . '\\')) {
                if (str_contains($class, '@anonymous')) { return 'anonymous'; }
                return substr((string) strrchr('\\' . $class, '\\'), 1);
            }
        }
        return '';
    }

    /** @param list<array{role:string,content:string}> $messages */
    private function messagesText(array $messages): string
    {
        return implode("\n", array_map(static fn($m) => (string) ($m['content'] ?? ''), $messages));
    }
}
