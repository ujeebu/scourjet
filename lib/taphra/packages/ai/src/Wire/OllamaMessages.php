<?php
namespace Taphra\Ai\Wire;

use Taphra\Ai\AiException;
use Taphra\Ai\Message;

/**
 * Converts provider-neutral messages (see Message) to the Ollama /api/chat shape.
 *
 *   - content is always a string; images travel as base64 strings in "images";
 *   - assistant tool calls: {"type": "function", "function": {"index", "name", "arguments"}},
 *     with the arguments as a JSON object;
 *   - tool results: {"role": "tool", "tool_name", "content"}.
 */
final class OllamaMessages
{
    /**
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    public static function convert(array $messages): array
    {
        $out = [];
        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';

            if ($role === 'tool') {
                $out[] = [
                    'role'      => 'tool',
                    'tool_name' => (string) ($m['name'] ?? ''),
                    'content'   => is_string($m['content'] ?? null) ? $m['content'] : (string) json_encode($m['content'] ?? ''),
                ];
                continue;
            }

            $message = ['role' => $role, 'content' => Message::text($m['content'] ?? '')];

            $images = is_array($m['content'] ?? null) ? self::images($m['content']) : [];
            if ($images !== []) {
                $message['images'] = $images;
            }

            if ($role === 'assistant') {
                $calls = Message::toolCalls($m);
                if ($calls !== []) {
                    $message['tool_calls'] = array_map(fn(array $c, int $i) => [
                        'type'     => 'function',
                        'function' => [
                            'index'     => $i,
                            'name'      => $c['name'],
                            'arguments' => Message::inputForWire($c['input']),
                        ],
                    ], $calls, array_keys($calls));
                }
            }

            $out[] = $message;
        }
        return $out;
    }

    /**
     * @param array<int, mixed> $blocks
     * @return list<string>
     */
    private static function images(array $blocks): array
    {
        $images = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || ($block['type'] ?? '') !== 'image') {
                continue;
            }
            if (!empty($block['base64'])) {
                $images[] = (string) $block['base64'];
            } elseif (!empty($block['url'])) {
                throw new AiException('Ollama takes images as base64 data only; pass [\'base64\' => ..., \'mime\' => ...] instead of a URL.');
            }
        }
        return $images;
    }
}
