<?php
namespace Taphra\Ai;

/**
 * The provider-neutral message format.
 *
 * Every provider accepts a list of these messages and converts it to its own wire format, so a
 * history built against one provider can be sent to another.
 *
 *   ['role' => 'system',    'content' => 'You are ...']
 *   ['role' => 'user',      'content' => 'Hi' | [content blocks]]
 *   ['role' => 'assistant', 'content' => 'text',
 *       'tool_calls' => [['id' => 'call_1', 'name' => 'get_weather', 'input' => ['city' => 'Paris']]],
 *       'native'     => ['format' => 'anthropic', 'blocks' => [...]]]     (optional)
 *   ['role' => 'tool', 'tool_call_id' => 'call_1', 'name' => 'get_weather',
 *       'content' => '{"temp":18}', 'is_error' => false]
 *
 * Content blocks (user messages): ['type' => 'text', 'text' => '...'],
 * ['type' => 'image', 'url' => '...'] or ['type' => 'image', 'base64' => '...', 'mime' => 'image/png'].
 * Blocks of any other type are passed to the provider unchanged.
 *
 * "native" holds the provider's own copy of an assistant turn (Anthropic content blocks with
 * thinking signatures, OpenAI Responses output items with reasoning). The provider that wrote
 * it sends it back verbatim, which those APIs require in a tool loop; other providers ignore it
 * and use content and tool_calls.
 */
final class Message
{
    public const NATIVE_ANTHROPIC        = 'anthropic';
    public const NATIVE_OPENAI_RESPONSES = 'openai.responses';

    /**
     * The assistant message for a normalized provider response, ready to append to a history.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    public static function assistantFrom(array $response): array
    {
        $message = ['role' => 'assistant', 'content' => (string) ($response['content'] ?? '')];
        if (!empty($response['tool_calls'])) {
            $message['tool_calls'] = array_values($response['tool_calls']);
        }
        if (!empty($response['native']) && is_array($response['native'])) {
            $message['native'] = $response['native'];
        }
        return $message;
    }

    /**
     * A tool result message.
     *
     * @return array<string, mixed>
     */
    public static function toolResult(string $toolCallId, string $name, string $content, bool $isError = false): array
    {
        $message = [
            'role'         => 'tool',
            'tool_call_id' => $toolCallId,
            'name'         => $name,
            'content'      => $content,
        ];
        if ($isError) {
            $message['is_error'] = true;
        }
        return $message;
    }

    /**
     * The native copy of an assistant message when it was written in $format, else null.
     *
     * @param array<string, mixed> $message
     * @return array<string, mixed>|null
     */
    public static function native(array $message, string $format): ?array
    {
        $native = $message['native'] ?? null;
        return is_array($native) && ($native['format'] ?? null) === $format ? $native : null;
    }

    /**
     * The text of a message's content, whether it is a string or a list of blocks.
     *
     * @param mixed $content
     */
    public static function text($content): string
    {
        if (is_string($content)) {
            return $content;
        }
        if (!is_array($content)) {
            return '';
        }
        $parts = [];
        foreach ($content as $block) {
            if (is_array($block) && ($block['type'] ?? 'text') === 'text' && isset($block['text'])) {
                $parts[] = (string) $block['text'];
            }
        }
        return implode("\n", $parts);
    }

    /**
     * The tool calls of an assistant message, each as ['id', 'name', 'input'].
     * Also reads tool calls stored in OpenAI's shape (function.name, function.arguments).
     *
     * @param array<string, mixed> $message
     * @return list<array{id: string, name: string, input: array<mixed>}>
     */
    public static function toolCalls(array $message): array
    {
        $calls = [];
        foreach ((array) ($message['tool_calls'] ?? []) as $i => $call) {
            if (!is_array($call)) {
                continue;
            }
            $name  = $call['name'] ?? ($call['function']['name'] ?? '');
            $input = $call['input'] ?? ($call['function']['arguments'] ?? []);
            if (is_string($input)) {
                $input = json_decode($input, true);
            }
            $calls[] = [
                'id'    => (string) ($call['id'] ?? ('call_' . $i)),
                'name'  => (string) $name,
                'input' => is_array($input) ? $input : [],
            ];
        }
        return $calls;
    }

    /**
     * A tool input ready to encode: an empty input encodes as {} and not [].
     *
     * @param array<mixed> $input
     * @return array<mixed>|\stdClass
     */
    public static function inputForWire(array $input): array|\stdClass
    {
        return $input === [] ? new \stdClass() : $input;
    }
}
