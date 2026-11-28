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

    public function __construct(int $ttl = 3600)
    {
        $this->ttl = $ttl;
    }

    public function get(string $key): ?array
    {
        $data = Cache::getInstance()->read($key);
        if ($data === null || $data === false) {
            return null;
        }
        $decoded = json_decode($data, true);
        return is_array($decoded) ? $decoded : null;
    }

    public function put(string $key, array $messages): void
    {
        Cache::getInstance()->write($key, json_encode($messages), $this->ttl);
    }
}
