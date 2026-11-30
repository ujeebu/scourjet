<?php
namespace Taphra\Ai\Wire;

use Taphra\Ai\Message;

/**
 * Converts provider-neutral messages (see Message) to the Anthropic Messages API shape.
 *
 *   - system messages go to the top-level "system" field;
 *   - an assistant turn written by Anthropic is sent back with its own content blocks, unchanged
 *     (thinking blocks and their signatures included, as tool loops require);
 *   - other assistant turns with tool calls become text + tool_use blocks;
 *   - consecutive tool results become one user message of tool_result blocks.
 */
final class AnthropicMessages
{
    /** Block types whose "input" is a JSON object, even when empty. */
    private const INPUT_BLOCKS = ['tool_use', 'server_tool_use', 'mcp_tool_use'];

    /**
     * @param list<array<string, mixed>> $messages
     * @return array{system: string, messages: list<array<string, mixed>>}
     */
    public static function convert(array $messages): array
    {
        $system = [];
        $out    = [];

        foreach ($messages as $m) {
            $role = $m['role'] ?? 'user';

            if ($role === 'system') {
                $text = Message::text($m['content'] ?? '');
                if ($text !== '') {
                    $system[] = $text;
                }
                continue;
            }

            if ($role === 'tool') {
                $block = [
                    'type'        => 'tool_result',
                    'tool_use_id' => (string) ($m['tool_call_id'] ?? ''),
                    'content'     => is_string($m['content'] ?? null) ? $m['content'] : (string) json_encode($m['content'] ?? ''),
                ];
                if (!empty($m['is_error'])) {
                    $block['is_error'] = true;
                }
                $last = count($out) - 1;
                if ($last >= 0 && $out[$last]['role'] === 'user' && self::isToolResultTurn($out[$last])) {
                    $out[$last]['content'][] = $block;
                } else {
                    $out[] = ['role' => 'user', 'content' => [$block]];
                }
                continue;
            }

            if ($role === 'assistant') {
                $out[] = ['role' => 'assistant', 'content' => self::assistantContent($m)];
                continue;
            }

            // User message
            $content = $m['content'] ?? '';
            $content = is_array($content) ? self::contentBlocks($content) : (string) $content;
            $last    = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === 'user' && self::isToolResultTurn($out[$last])) {
                // Text that follows tool results joins their user turn, after the results.
                $blocks = is_array($content) ? $content : [['type' => 'text', 'text' => $content]];
                array_push($out[$last]['content'], ...$blocks);
                continue;
            }
            $out[] = ['role' => 'user', 'content' => $content];
        }

        return ['system' => implode("\n\n", $system), 'messages' => $out];
    }

    /**
     * Content blocks to Anthropic's format. Text and image blocks in Taphra's shape are converted;
     * blocks of any other type (document, tool_result, ...) pass through unchanged.
     *
     * @param array<int, mixed> $blocks
     * @return list<array<string, mixed>>
     */
    public static function contentBlocks(array $blocks): array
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
                $out[] = ['type' => 'text', 'text' => (string) ($block['text'] ?? '')] + array_diff_key($block, ['type' => 1, 'text' => 1]);
            } elseif ($type === 'image' && !isset($block['source'])) {
                if (!empty($block['base64'])) {
                    $out[] = ['type' => 'image', 'source' => [
                        'type'       => 'base64',
                        'media_type' => $block['mime'] ?? 'image/jpeg',
                        'data'       => $block['base64'],
                    ]];
                } elseif (!empty($block['url'])) {
                    $out[] = ['type' => 'image', 'source' => [
                        'type' => 'url',
                        'url'  => $block['url'],
                    ]];
                }
            } else {
                $out[] = self::fixInput($block);
            }
        }
        return $out;
    }

    /**
     * Content blocks Anthropic returned, ready to send back unchanged (an empty tool input
     * is restored to {}).
     *
     * @param array<int, mixed> $blocks
     * @return list<mixed>
     */
    public static function replay(array $blocks): array
    {
        return array_map(fn($b) => is_array($b) ? self::fixInput($b) : $b, array_values($blocks));
    }

    /**
     * @param array<string, mixed> $message
     * @return string|list<array<string, mixed>>
     */
    private static function assistantContent(array $message): string|array
    {
        $native = Message::native($message, Message::NATIVE_ANTHROPIC);
        if ($native !== null && is_array($native['blocks'] ?? null)) {
            return self::replay($native['blocks']);
        }

        $calls   = Message::toolCalls($message);
        $content = $message['content'] ?? '';
        if ($calls === []) {
            return is_array($content) ? self::contentBlocks($content) : (string) $content;
        }

        $blocks = is_array($content) ? self::contentBlocks($content) : [];
        if (is_string($content) && $content !== '') {
            $blocks[] = ['type' => 'text', 'text' => $content];
        }
        foreach ($calls as $call) {
            $blocks[] = [
                'type'  => 'tool_use',
                'id'    => $call['id'],
                'name'  => $call['name'],
                'input' => Message::inputForWire($call['input']),
            ];
        }
        return $blocks;
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function isToolResultTurn(array $message): bool
    {
        $content = $message['content'] ?? null;
        return is_array($content) && $content !== [] && ($content[0]['type'] ?? null) === 'tool_result';
    }

    /**
     * A tool-use block's empty input as {} (PHP decodes {} to an empty array).
     *
     * @param array<string, mixed> $block
     * @return array<string, mixed>
     */
    private static function fixInput(array $block): array
    {
        if (in_array($block['type'] ?? null, self::INPUT_BLOCKS, true) && ($block['input'] ?? null) === []) {
            $block['input'] = new \stdClass();
        }
        return $block;
    }
}
