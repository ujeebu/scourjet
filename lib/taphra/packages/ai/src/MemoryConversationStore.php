<?php
namespace Taphra\Ai;

/**
 * In-process conversation store — messages live only for the duration of the request.
 *
 * This is the built-in fallback backend. It is always available without any
 * external dependencies and is the default when no other backend is registered.
 */
class MemoryConversationStore implements ConversationStoreInterface
{
    /** @var array<string, array> */
    private static $data = [];

    public function get(string $key): ?array
    {
        return self::$data[$key] ?? null;
    }

    public function put(string $key, array $messages): void
    {
        self::$data[$key] = $messages;
    }
}
