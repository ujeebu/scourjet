<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\AnthropicProvider;

/**
 * ScourJet's Anthropic client: Taphra's AnthropicProvider, each Messages request shaped for the model
 * it is sent to before it goes (ModelRequest::anthropic): unchanged for an older model; for a current
 * one, no sampling parameter, the effort its caller named (withEffort), no tools beta header, and a
 * structured answer offered as a tool rather than forced where the model refuses a forced tool_choice.
 * Such an answer is checked: one without the tool's call whose text is no JSON is asked once more, and
 * the usage of both answers is kept (each was billed). The answer is read by block type, as Taphra
 * reads it: a thinking block is never taken for the answer.
 *
 * Llm\TaphraLlm uses it in place of Taphra's own client (ProviderClients); hosted, its subclass
 * Account\HostedAnthropicProvider sends the same requests its own way (send()).
 */
class AnthropicClient extends AnthropicProvider implements TakesEffort
{
    use ReadsStructuredAnswers;

    /** The effort the requests name (output_config.effort), null for none. */
    private ?string $effort = null;

    /**
     * Taphra's client with a structured answer asked through its forced __json_output__ tool, the request ModelRequest
     * shapes for each model (Taphra 1.0 asks a model from Claude 4.1 on through output_config.format instead), unless the
     * configuration names a way (structured_output).
     * @param array<string, mixed> $config
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config + ['structured_output' => 'tool']);
    }

    /** This client, its requests naming $effort (low, medium, high, xhigh, max; null: none). */
    public function withEffort(?string $effort): static
    {
        $c = clone $this;
        $c->effort = ModelRequest::level($effort);
        return $c;
    }

    /** The effort the requests name, null for none. */
    public function effort(): ?string
    {
        return $this->effort;
    }

    protected function httpPost(string $url, array $payload, array $headers = []): array
    {
        // Only a Messages request is shaped (an embedding goes to another API).
        if (!str_ends_with(rtrim($url, '/'), '/messages')) { return $this->send($url, $payload, $headers); }
        [$payload, $headers] = ModelRequest::anthropic($payload, $headers, $this->effort);
        $raw = $this->send($url, $payload, $headers);
        if (!ModelRequest::offersOutput($payload)) { return $raw; }
        $read = ModelRequest::outputAnswer($raw);
        if ($read !== null) { return $read; }
        // The model answered in text, not through the tool: asked once more, both answers' usage kept.
        $again = $this->send($url, ModelRequest::insisting($payload), $headers);
        return ModelRequest::merged($raw, ModelRequest::outputAnswer($again) ?? $again);
    }

    /**
     * One request sent: through ScourJet's own transport (AiTransport: bounded retries honouring Retry-After, errors by kind
     * for the routing) on a connection of the install's routing; else as Taphra's client sends it (its retry on a rate
     * limit included). The decoded answer. The hosted subclass sends its own way.
     */
    protected function send(string $url, array $payload, array $headers): array
    {
        return $this->routed ? AiTransport::post($url, $payload, $headers) : parent::httpPost($url, $payload, $headers);
    }

    /** Whether this client is a connection's of the install's routing (ProviderClients::forConnection). */
    private bool $routed = false;

    /** This client, sending through AiTransport (a connection of the install's routing). */
    public function routed(): static
    {
        $c = clone $this;
        $c->routed = true;
        return $c;
    }
}
