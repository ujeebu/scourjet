<?php
namespace Taphra\Ai\Wire;

use Taphra\Ai\Message;

/**
 * Converts provider-neutral messages (see Message) to OpenAI Responses API input items.
 *
 *   - system messages become the top-level "instructions";
 *   - an assistant turn written by the Responses API is sent back as its own output items,
 *     unchanged (reasoning items included, as tool loops on reasoning models require);
 *   - other assistant tool calls become {"type": "function_call", "call_id", "name", "arguments"};
 *   - tool results become {"type": "function_call_output", "call_id", "output"}.
 */
final class OpenAiResponsesInput
{
    /**
     * @param list<array<string, mixed>> $messages
     * @return array{instructions: string, input: list<array<string, mixed>>}
     */
    public static function convert(array $messages): array
    {
        $instructions = [];
        $input        = [];

        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';

            if ($role === 'system' || $role === 'developer') {
                $text = Message::text($m['content'] ?? '');
                if ($text !== '') {
                    $instructions[] = $text;
                }
                continue;
            }

            if ($role === 'tool') {
                $input[] = [
                    'type'    => 'function_call_output',
                    'call_id' => (string) ($m['tool_call_id'] ?? ''),
                    'output'  => is_string($m['content'] ?? null) ? $m['content'] : (string) json_encode($m['content'] ?? ''),
                ];
                continue;
            }

            if ($role === 'assistant') {
                $native = Message::native($m, Message::NATIVE_OPENAI_RESPONSES);
                if ($native !== null && is_array($native['items'] ?? null)) {
                    array_push($input, ...array_values($native['items']));
                    continue;
                }
                $content = $m['content'] ?? '';
                $text    = is_array($content) ? Message::text($content) : (string) $content;
                if ($text !== '') {
                    $input[] = ['role' => 'assistant', 'content' => $text];
                }
                foreach (Message::toolCalls($m) as $call) {
                    $input[] = [
                        'type'      => 'function_call',
                        'call_id'   => $call['id'],
                        'name'      => $call['name'],
                        'arguments' => (string) json_encode(Message::inputForWire($call['input'])),
                    ];
                }
                continue;
            }

            $content = $m['content'] ?? '';
            $input[] = [
                'role'    => 'user',
                'content' => is_array($content) ? self::contentParts($content) : (string) $content,
            ];
        }

        return ['instructions' => implode("\n\n", $instructions), 'input' => $input];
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
                $out[] = ['type' => 'input_text', 'text' => $block];
                continue;
            }
            if (!is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? 'text';
            if ($type === 'text') {
                $out[] = ['type' => 'input_text', 'text' => (string) ($block['text'] ?? '')];
            } elseif ($type === 'image') {
                if (!empty($block['base64'])) {
                    $mime  = $block['mime'] ?? 'image/jpeg';
                    $out[] = ['type' => 'input_image', 'image_url' => "data:{$mime};base64,{$block['base64']}"];
                } elseif (!empty($block['url'])) {
                    $out[] = ['type' => 'input_image', 'image_url' => $block['url']];
                }
            } else {
                $out[] = $block;
            }
        }
        return $out;
    }
}
