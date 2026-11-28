# taphra/ai

AI layer for PHP — provider-agnostic LLM integration with streaming, conversations, embeddings, structured output, tool-use agent loops, and a first-class MCP server. Zero framework dependencies.

---

## Requirements

- PHP 8.2+
- `ext-curl`, `ext-json`

---

## Installation

```bash
composer require taphra/ai
```

---

## Providers

Supported out of the box: **Anthropic**, **OpenAI**, **Ollama**, and any **OpenAI-compatible** endpoint (Together, Fireworks, Groq, local servers, etc.).

Inside the Taphra framework, providers are configured in `app/Config/ai.yml` and resolved via `AI::provider()`. Standalone, instantiate them directly:

```php
use Taphra\Ai\AnthropicProvider;
use Taphra\Ai\OpenAiProvider;
use Taphra\Ai\OllamaProvider;

$claude = new AnthropicProvider([
    'api_key' => $_ENV['ANTHROPIC_API_KEY'],
    'model'   => 'claude-opus-4-6',
]);

$gpt = new OpenAiProvider([
    'api_key' => $_ENV['OPENAI_API_KEY'],
    'model'   => 'gpt-4o',
]);

$local = new OllamaProvider(['model' => 'llama3']);
```

### Provider interface

All providers implement `ProviderInterface`:

```php
$response = $provider->complete([
    ['role' => 'user', 'content' => 'Hello!'],
]);
// ['role' => 'assistant', 'content' => 'Hello! How can I help you?', ...]

foreach ($provider->stream([['role' => 'user', 'content' => 'Tell me a story']]) as $chunk) {
    echo $chunk;   // string chunks as they arrive
}

$vector = $provider->embed('a sentence to embed');
// [0.012, -0.034, ...]
```

---

## Standalone bootstrap

When using `taphra/ai` without the full Taphra framework, call `AI::configure()` once before making any AI calls:

```php
use Taphra\Ai\AI;

AI::configure([
    'default_provider' => 'anthropic',
    'providers' => [
        'anthropic' => [
            'api_key' => $_ENV['ANTHROPIC_API_KEY'],
            'model'   => 'claude-opus-4-6',
        ],
        'openai' => [
            'api_key' => $_ENV['OPENAI_API_KEY'],
            'model'   => 'gpt-4o',
        ],
    ],
]);

$reply = AI::complete([['role' => 'user', 'content' => 'Hello']]);
$gpt   = AI::provider('openai');
```

`${ENV_VAR}` placeholders in values are still resolved against `getenv()` / `$_ENV`. For a custom config source (database, secrets manager, etc.) use the lower-level hook directly:

```php
AiConfig::setConfigResolver(fn() => MySecrets::get('ai'));
```

---

## AI facade (framework mode)

```php
use Taphra\Ai\AI;

// Uses the default provider from ai.yml
$response = AI::complete('Summarise this document: ' . $text);
$stream   = AI::stream('Write a poem about PHP');
$vector   = AI::embed('hello world');

// Named provider
$gpt = AI::provider('openai');
```

---

## Conversations

Multi-turn conversation with in-memory or custom storage backends:

```php
use Taphra\Ai\Conversation;

$conv = new Conversation('session-id-123', 'memory');
$conv->addUserMessage('What is the capital of France?');

$response = $provider->complete($conv->getMessages());
$conv->addAssistantMessage($response['content']);

$conv->estimatedTokens();   // rough token count
$conv->clear();              // wipe history
```

---

## Prompt templates

```php
use Taphra\Ai\Prompt;

class SummarisePrompt extends Prompt
{
    public function system(): string
    {
        return 'You are a concise technical writer. Summarise in {style} style.';
    }

    public function user(): string
    {
        return 'Summarise: {text}';
    }
}

$prompt = new SummarisePrompt();
$prompt->with(['style' => 'bullet-point', 'text' => $document]);

$messages  = $prompt->toMessages();   // [['role'=>'system',...], ['role'=>'user',...]]
$userOnly  = $prompt->render();       // interpolated user() string only
```

---

## Structured output

Extracts a validated JSON object from the model response. Strips markdown fences automatically.

```php
use Taphra\Ai\StructuredOutput;

$result = StructuredOutput::from($provider)
    ->schema([
        'required'   => ['name', 'age'],
        'properties' => ['name' => ['type' => 'string'], 'age' => ['type' => 'integer']],
    ])
    ->extract([['role' => 'user', 'content' => 'Extract: Alice, aged 30']]);

// ['name' => 'Alice', 'age' => 30]
```

---

## Tool-use agent loop

```php
use Taphra\Ai\AgentLoop;
use Taphra\Ai\AiTool;

class WeatherTool extends AiTool
{
    public function name(): string        { return 'get_weather'; }
    public function description(): string { return 'Get current weather for a city.'; }
    public function inputSchema(): array  {
        return [
            'city' => ['type' => 'string', 'description' => 'City name'],
        ];
    }
    public function execute(array $params): string
    {
        return json_encode(['city' => $params['city'], 'temp' => '18°C', 'condition' => 'Cloudy']);
    }
}

$agent = new AgentLoop($provider);
$agent->registerTool(new WeatherTool());
$agent->onToolCall(function (string $name, array $params, string $result): void {
    echo "Tool called: $name\n";
});
$agent->maxIterations(10);

$response = $agent->run('What is the weather in Paris and London?');
echo $response['content'];
```

---

## Provider modifiers

```php
// Clone with tools attached (does not mutate original)
$toolProvider = $provider->withTools([$myTool]);

// Clone targeting structured output
$jsonProvider = $provider->withOutputSchema($schema);
```

---

## FallbackProvider

Try providers in order, falling back on error:

```php
use Taphra\Ai\FallbackProvider;

$provider = new FallbackProvider([$primary, $secondary, $tertiary]);
```

---

## CachedProvider

Cache `complete()` responses keyed on the message hash. Useful for development and prompt testing:

```php
use Taphra\Ai\CachedProvider;

$provider = new CachedProvider($base, $cacheDriver);
```

---

## MCP server

Expose tools, resources, and prompts to Claude Desktop and AI agents over stdio or HTTP/SSE using PHP 8 attributes:

```php
use Taphra\Ai\Mcp\McpTool;
use Taphra\Ai\Mcp\McpResource;
use Taphra\Ai\Mcp\McpPrompt;

#[McpTool(description: 'List recent orders')]
class ListOrdersTool extends AiTool { ... }

#[McpResource(uri: 'orders://recent', description: 'Recent orders')]
class OrdersResource { ... }

#[McpPrompt(description: 'Summarise an order')]
class SummariseOrderPrompt extends Prompt { ... }
```

Start the server:

```bash
php taphra mcp:serve     # stdio (Claude Desktop)
# or
php taphra mcp:serve --transport=http --port=8080
```

Scaffold from an existing DataStore:

```bash
php taphra make:mcp Orders --from-datastore=OrderDataStore
# → OrdersMcpController with list_orders, get_order, create_order, update_order, delete_order
```

---

## Exceptions

| Class | Thrown when |
|---|---|
| `AiException` | Base class for all AI errors |
| `AiRateLimitException` | Provider rate limit hit |
| `AiToolNotFoundException` | Agent references a tool that is not registered |
| `AiMaxIterationsException` | Agent loop exceeds `maxIterations()` |

---

## Package layout

```
packages/ai/
  composer.json
  src/
    AI.php                     # Static facade
    AbstractProvider.php       # Base provider with clone helpers
    ProviderInterface.php
    AnthropicProvider.php
    OpenAiProvider.php
    OllamaProvider.php
    FallbackProvider.php
    CachedProvider.php
    AgentLoop.php
    AiTool.php
    ToolRegistry.php
    Conversation.php
    ConversationStoreInterface.php
    MemoryConversationStore.php
    Prompt.php
    StructuredOutput.php
    AiConfig.php
    AiException.php            # + AiRateLimitException, AiToolNotFoundException, AiMaxIterationsException
    Mcp/
      McpAttributes.php        # #[McpTool], #[McpResource], #[McpPrompt] attribute classes
      McpAnnotation.php
      McpDiscovery.php
      McpTool.php
      McpResource.php
      McpPrompt.php
      McpStdioServer.php
```
