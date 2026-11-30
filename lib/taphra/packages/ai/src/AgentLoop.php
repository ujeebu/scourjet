<?php
namespace Taphra\Ai;

/**
 * Runs an agentic tool-use loop until the model stops calling tools
 * or max_iterations is reached.
 *
 * Usage:
 *   $agent = new AgentLoop(AI::provider('anthropic'));
 *   $agent->registerTool(new WeatherTool());
 *   $agent->registerTool(new SearchTool());
 *   $agent->addProviderTool(['type' => 'web_search_20260209', 'name' => 'web_search']);
 *
 *   $result = $agent->run('What is the weather in Paris right now?');
 *   echo $result['content'];  // final text response after all tool calls
 *
 * The history is kept in the provider-neutral format (see Message), so each provider turns it
 * into its own wire format, and the assistant turns keep the provider's native copy (thinking
 * blocks, reasoning items) that the provider must get back verbatim.
 */
class AgentLoop
{
    /** @var ProviderInterface */
    private $provider;

    /** @var AiTool[] */
    private $tools = [];

    /** @var list<array<string, mixed>> Raw provider tool definitions (server tools) */
    private array $providerTools = [];

    /** @var int */
    private $maxIterations;

    /** @var callable|null */
    private $onToolCall = null;

    /** @var array */
    private $history = [];

    /**
     * Run on $provider. $maxIterations caps the model calls of one run; null takes
     * agent.max_iterations from ai.yml (default 10).
     */
    public function __construct(ProviderInterface $provider, ?int $maxIterations = null)
    {
        $this->provider      = $provider;
        $this->maxIterations = $maxIterations ?? (int) AiConfig::get('agent.max_iterations', 10);
    }

    /**
     * Add a tool the model may call during run(). The loop runs its execute() and sends the
     * result back; an exception it throws is reported to the model as a tool error.
     */
    public function registerTool(AiTool $tool): self
    {
        $this->tools[] = $tool;
        return $this;
    }

    /**
     * Add a raw provider tool definition, sent to the provider unchanged. Use it for server
     * tools the provider runs itself, e.g. Anthropic web search:
     *   ['type' => 'web_search_20260209', 'name' => 'web_search', 'max_uses' => 5]
     *
     * @param array<string, mixed> $definition
     */
    public function addProviderTool(array $definition): self
    {
        $this->providerTools[] = $definition;
        return $this;
    }

    /**
     * Register all tools from the ToolRegistry (auto-discovered from app/AiTools/).
     */
    public function useRegisteredTools(): self
    {
        foreach (ToolRegistry::getInstance()->all() as $tool) {
            $this->tools[] = $tool;
        }
        return $this;
    }

    /**
     * Set how many model calls one run may make before it gives up.
     */
    public function maxIterations(int $maxIterations): self
    {
        $this->maxIterations = max(1, $maxIterations);
        return $this;
    }

    /**
     * Callback invoked each time a tool is called:
     *   $agent->onToolCall(function(string $toolName, array $params, $result) { ... });
     */
    public function onToolCall(callable $cb): self
    {
        $this->onToolCall = $cb;
        return $this;
    }

    /**
     * Run the agent loop with an initial user message or message array.
     *
     * @param  string|array  $input  User message string or full messages array
     * @param  array         $options  Provider options (model, temperature, …)
     * @return array  Final normalized provider response
     */
    public function run($input, array $options = []): array
    {
        $messages = is_string($input)
            ? [['role' => 'user', 'content' => $input]]
            : $input;

        $messages = array_merge($this->history, $messages);

        $provider = $this->provider->withTools(array_merge($this->tools, $this->providerTools));

        for ($i = 0; $i < $this->maxIterations; $i++) {
            $response = $provider->complete($messages, $options);

            if (empty($response['tool_calls'])) {
                // Model is done: no more tool calls
                $this->history   = $messages;
                $this->history[] = Message::assistantFrom($response);
                return $response;
            }

            // The assistant turn as the model wrote it, then one result per tool call
            $messages[] = Message::assistantFrom($response);

            foreach ($response['tool_calls'] as $call) {
                [$result, $isError] = $this->executeToolCall($call);
                $messages[] = Message::toolResult((string) ($call['id'] ?? ''), (string) ($call['name'] ?? ''), $result, $isError);
            }
        }

        throw new AiMaxIterationsException(
            "AgentLoop reached max_iterations ($this->maxIterations) without stopping."
        );
    }

    /**
     * The conversation so far, in the provider-neutral format.
     *
     * @return list<array<string, mixed>>
     */
    public function history(): array
    {
        return array_values($this->history);
    }

    /**
     * Clear conversation history between runs.
     */
    public function reset(): self
    {
        $this->history = [];
        return $this;
    }

    /**
     * @return array{0: string, 1: bool} The result text and whether it reports an error
     */
    private function executeToolCall(array $call): array
    {
        $name   = (string) ($call['name'] ?? '');
        $params = is_array($call['input'] ?? null) ? $call['input'] : [];

        $tool = null;
        foreach ($this->tools as $t) {
            if ($t->name() === $name) {
                $tool = $t;
                break;
            }
        }

        $isError = false;
        if ($tool === null) {
            $result  = (string) json_encode(['error' => "Tool '$name' not found"]);
            $isError = true;
        } else {
            try {
                $raw    = $tool->execute($params);
                $result = $tool->serializeResult($raw);
            } catch (\Throwable $e) {
                $result  = (string) json_encode(['error' => $e->getMessage()]);
                $isError = true;
            }
        }

        if ($this->onToolCall !== null) {
            ($this->onToolCall)($name, $params, $result);
        }

        return [(string) $result, $isError];
    }
}
