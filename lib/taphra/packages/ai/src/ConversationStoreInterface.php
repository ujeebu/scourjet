<?php
namespace Taphra\Ai;

/**
 * Storage contract for Conversation backends.
 *
 * Implement this to add custom backends (database, Redis, etc.) and register
 * them with Conversation::registerBackend().
 */
interface ConversationStoreInterface
{
    /**
     * Load messages for the given key.
     *
     * @return array|null  Message array, or null if nothing stored yet.
     */
    public function get(string $key): ?array;

    /**
     * Persist the message array for the given key.
     */
    public function put(string $key, array $messages): void;
}
