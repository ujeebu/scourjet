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
 *
 *   $result = $agent->run('What is the weather in Paris right now?');
 *   echo $result['content'];  // final text response after all tool calls
 */
class AgentLoop
{
    /** @var ProviderInterface */
    private $provider;

    /** @var AiTool[] */
    private $tools = [];

    /** @var int */
    private $maxIterations;

    /** @var callable|null */
    private $onToolCall = null;

    /** @var array */
    private $history = [];

    public function __construct(ProviderInterface $provider, ?int $maxIterations = null)
    {
        $this->provider      = $provider;
        $this->maxIterations = $maxIterations ?? (int) AiConfig::get('agent.max_iterations', 10);
    }

    public function registerTool(AiTool $tool): self
    {
        $this->tools[] = $tool;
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

        $provider = $this->provider->withTools($this->tools);

        for ($i = 0; $i < $this->maxIterations; $i++) {
            $response = $provider->complete($messages, $options);

            if (empty($response['tool_calls'])) {
                // Model is done — no more tool calls
                $this->history = $messages;
                $this->history[] = ['role' => 'assistant', 'content' => $response['content']];
                return $response;
            }

            // Append assistant turn with tool calls
            $messages[] = [
                'role'       => 'assistant',
                'content'    => $response['content'],
                'tool_calls' => $response['tool_calls'],
            ];

            // Execute each tool call and append results
            foreach ($response['tool_calls'] as $call) {
                $toolResult = $this->executeToolCall($call);
                $messages[] = [
                    'role'       => 'tool',
                    'tool_call_id' => $call['id'],
                    'name'       => $call['name'],
                    'content'    => $toolResult,
                ];
            }
        }

        throw new AiMaxIterationsException(
            "AgentLoop reached max_iterations ($this->maxIterations) without stopping."
        );
    }

    /**
     * Clear conversation history between runs.
     */
    public function reset(): self
    {
        $this->history = [];
        return $this;
    }

    private function executeToolCall(array $call): string
    {
        $name   = $call['name'];
        $params = $call['input'] ?? [];

        // Find in registered tools
        $tool = null;
        foreach ($this->tools as $t) {
            if ($t->name() === $name) {
                $tool = $t;
                break;
            }
        }

        if ($tool === null) {
            $result = json_encode(['error' => "Tool '$name' not found"]);
        } else {
            try {
                $raw    = $tool->execute($params);
                $result = $tool->serializeResult($raw);
            } catch (\Throwable $e) {
                $result = json_encode(['error' => $e->getMessage()]);
            }
        }

        if ($this->onToolCall !== null) {
            ($this->onToolCall)($name, $params, $result);
        }

        return $result;
    }
}
