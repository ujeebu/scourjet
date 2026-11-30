<?php
namespace Taphra\Ai\Wire;

use Taphra\Ai\Message;

/**
 * Converts provider-neutral messages (see Message) to the OpenAI Chat Completions shape.
 *
 *   - assistant tool calls: {"id", "type": "function", "function": {"name", "arguments"}},
 *     with the arguments as a JSON string;
 *   - tool results: {"role": "tool", "tool_call_id", "content"};
 *   - text and image blocks: {"type": "text"} and {"type": "image_url"} parts.
 */
final class OpenAiChatMessages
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
                    'role'         => 'tool',
                    'tool_call_id' => (string) ($m['tool_call_id'] ?? ''),
                    'content'      => is_string($m['content'] ?? null) ? $m['content'] : (string) json_encode($m['content'] ?? ''),
                ];
                continue;
            }

            if ($role === 'assistant') {
                $calls   = Message::toolCalls($m);
                $content = $m['content'] ?? '';
                $text    = is_array($content) ? Message::text($content) : (string) $content;
                if ($calls === []) {
                    $out[] = ['role' => 'assistant', 'content' => $text];
                    continue;
                }
                $out[] = [
                    'role'       => 'assistant',
                    'content'    => $text === '' ? null : $text,
                    'tool_calls' => array_map(fn(array $c) => [
                        'id'       => $c['id'],
                        'type'     => 'function',
                        'function' => [
                            'name'      => $c['name'],
                            'arguments' => (string) json_encode(Message::inputForWire($c['input'])),
                        ],
                    ], $calls),
                ];
                continue;
            }

            $message = ['role' => $role, 'content' => $m['content'] ?? ''];
            if (is_array($message['content'])) {
                $message['content'] = self::contentParts($message['content']);
            }
            if (isset($m['name']) && is_string($m['name']) && $role === 'user') {
                $message['name'] = $m['name'];
            }
            $out[] = $message;
        }
        return $out;
    }

    /**
     * @param array<int, mixed> $blocks
     * @return list<array<string, mixed>>
     */
    public static function contentParts(array $blocks): array
    {
        $out = [];
        foreach ($blocks as $block) {
            if (is_string($block)) {
                $out[] = ['type' => 'text', 'text' => $block];
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? 'text';
            if ($type === 'text') {
                $out[] = ['type' => 'text', 'text' => (string) ($block['text'] ?? '')];
            } elseif ($type === 'image') {
                if (!empty($block['base64'])) {
                    $mime  = $block['mime'] ?? 'image/jpeg';
                    $out[] = ['type' => 'image_url', 'image_url' => ['url' => "data:{$mime};base64,{$block['base64']}"]];
                } elseif (!empty($block['url'])) {
                    $out[] = ['type' => 'image_url', 'image_url' => ['url' => $block['url']]];
                }
            } else {
                $out[] = $block;
            }
        }
        return $out;
    }
}
