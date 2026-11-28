<?php
namespace Taphra\Ai;

/**
 * Multi-turn conversation history with context window management.
 *
 * Backends are pluggable via registerBackend(). The built-in 'memory' backend
 * is always available. The Taphra framework registers 'session' and 'cache'.
 *
 * Usage:
 *   $conv = new Conversation('chat-abc123');            // uses 'session' if registered
 *   $conv->addUserMessage('Hi!');
 *   $reply = AI::provider()->complete($conv->getMessages());
 *   $conv->addAssistantMessage($reply['content']);
 *
 * Standalone (no framework):
 *   $conv = new Conversation('chat-abc123', 'memory');  // in-process only
 *
 * Context window management:
 *   When token count would exceed max_context_tokens, the oldest non-system
 *   messages are dropped first. A system message is always preserved.
 */
class Conversation
{
    private const DEFAULT_MAX_TOKENS = 100000;

    /** @var string */
    private $key;

    /** @var array */
    private $messages = [];

    /** @var int */
    private $maxTokens;

    /** @var ConversationStoreInterface */
    private $store;

    /**
     * Registered backend factories. key → callable(): ConversationStoreInterface
     * @var array<string, callable>
     */
    private static $backends = [];

    public function __construct(string $key, string $backend = 'session', int $maxTokens = self::DEFAULT_MAX_TOKENS)
    {
        if (empty(self::$backends)) {
            \Taphra\PackageWiring::applyTo(self::class);
        }
        $this->key       = 'ai_conv_' . $key;
        $this->maxTokens = $maxTokens;
        $this->store     = $this->resolveStore($backend);
        $this->load();
    }

    /**
     * Register a named backend factory.
     *
     * The factory is called once per Conversation instance to create the store.
     * Signature: function(): ConversationStoreInterface
     *
     *   Conversation::registerBackend('redis', function() { return new RedisStore(); });
     */
    public static function registerBackend(string $name, callable $factory): void
    {
        self::$backends[$name] = $factory;
    }

    public function addSystemMessage(string $content): self
    {
        // System message always goes first; replace any existing one
        $this->messages = array_values(array_filter(
            $this->messages,
            function ($m) { return ($m['role'] ?? '') !== 'system'; }
        ));
        array_unshift($this->messages, ['role' => 'system', 'content' => $content]);
        $this->save();
        return $this;
    }

    public function addUserMessage(string $content): self
    {
        $this->messages[] = ['role' => 'user', 'content' => $content];
        $this->truncate();
        $this->save();
        return $this;
    }

    public function addAssistantMessage(string $content): self
    {
        $this->messages[] = ['role' => 'assistant', 'content' => $content];
        $this->save();
        return $this;
    }

    public function addMessage(string $role, string $content): self
    {
        $this->messages[] = ['role' => $role, 'content' => $content];
        $this->truncate();
        $this->save();
        return $this;
    }

    /**
     * Add a user message that includes one or more images (vision/multimodal).
     *
     * Each image is a URL string or an array:
     *   ['base64' => '<base64-data>', 'mime' => 'image/png']
     *   ['url'    => 'https://example.com/image.png']
     *
     * Providers (Anthropic, OpenAI) detect the structured content array and
     * serialize it to their own format in buildPayload().
     *
     * Example:
     *   $conv->addImageMessage('What is in this image?', 'https://example.com/photo.jpg');
     *   $conv->addImageMessage('Compare these two', [
     *       ['url' => 'https://example.com/a.png'],
     *       ['base64' => base64_encode(file_get_contents('/tmp/b.png')), 'mime' => 'image/png'],
     *   ]);
     *
     * @param  string          $text    The text part of the message
     * @param  string|array    $images  A single image URL string, a single image array,
     *                                  or a list of image arrays/URLs
     */
    public function addImageMessage(string $text, string|array $images): self
    {
        // Normalise to a list of image descriptors
        if (is_string($images)) {
            $images = [['url' => $images]];
        } elseif (is_array($images) && isset($images['url'], $images['base64']) === false && !isset($images[0])) {
            // Single associative image array (not a list)
            $images = [$images];
        }

        $content = [['type' => 'text', 'text' => $text]];
        foreach ((array) $images as $img) {
            if (is_string($img)) {
                $content[] = ['type' => 'image', 'url' => $img];
            } else {
                $content[] = array_merge(['type' => 'image'], $img);
            }
        }

        $this->messages[] = ['role' => 'user', 'content' => $content];
        $this->truncate();
        $this->save();
        return $this;
    }

    public function getMessages(): array
    {
        return array_values($this->messages);
    }

    public function clear(): self
    {
        $this->messages = [];
        $this->save();
        return $this;
    }

    public function count(): int
    {
        return count($this->messages);
    }

    // ── Context window management ─────────────────────────────────────────────

    /**
     * Rough token estimate: ~4 chars per token.
     * Handles both plain string content and multimodal content arrays.
     */
    public function estimatedTokens(): int
    {
        $chars = 0;
        foreach ($this->messages as $m) {
            $c = $m['content'] ?? '';
            if (is_string($c)) {
                $chars += strlen($c);
            } elseif (is_array($c)) {
                foreach ($c as $block) {
                    if (($block['type'] ?? '') === 'text') {
                        $chars += strlen($block['text'] ?? '');
                    } elseif (($block['type'] ?? '') === 'image') {
                        $chars += 1000; // rough token cost for an image
                    }
                }
            }
        }
        return (int) ceil($chars / 4);
    }

    /**
     * Drop oldest non-system messages until within budget.
     */
    private function truncate(): void
    {
        while ($this->estimatedTokens() > $this->maxTokens && count($this->messages) > 1) {
            foreach ($this->messages as $i => $m) {
                if ($m['role'] !== 'system') {
                    array_splice($this->messages, $i, 1);
                    break;
                }
            }
        }
    }

    // ── Persistence ───────────────────────────────────────────────────────────

    private function resolveStore(string $name): ConversationStoreInterface
    {
        if ($name === 'memory') {
            return new MemoryConversationStore();
        }
        if (isset(self::$backends[$name])) {
            return (self::$backends[$name])();
        }
        // Backend not registered (e.g. 'session' without the framework wired) — degrade to memory
        return new MemoryConversationStore();
    }

    private function load(): void
    {
        try {
            $data           = $this->store->get($this->key);
            $this->messages = $data ?? [];
        } catch (\Throwable $e) {
            $this->messages = [];
        }
    }

    private function save(): void
    {
        try {
            $this->store->put($this->key, $this->messages);
        } catch (\Throwable $e) {
            // silently skip — conversation held in memory for this request
        }
    }
}
