<?php
namespace Taphra\Ai;

use Taphra\Cache\Cache;

/**
 * Conversation backend that persists messages in the configured cache (Redis/file).
 *
 * Registered as the 'cache' backend in bootstrap.php.
 */
class CacheConversationStore implements ConversationStoreInterface
{
    /** @var int TTL in seconds */
    private $ttl;

    /**
     * Keep conversations in the framework cache.
     *
     * @param int $ttl Seconds a conversation is kept after its last write
     */
    public function __construct(int $ttl = 3600)
    {
        $this->ttl = $ttl;
    }

    /**
     * The messages stored under $key, or null when the cache has none or holds something that
     * is not a JSON array.
     */
    public function get(string $key): ?array
    {
        $data = Cache::getInstance()->read($key);
        if ($data === null || $data === false) {
            return null;
        }
        $decoded = json_decode($data, true);
        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Store the messages as JSON for $ttl seconds. Every write starts the TTL again.
     */
    public function put(string $key, array $messages): void
    {
        Cache::getInstance()->write($key, json_encode($messages), $this->ttl);
    }
}
