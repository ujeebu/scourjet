<?php
namespace Taphra\Ai;

use Taphra\Session;

/**
 * Conversation backend that persists messages in the PHP session.
 *
 * Registered as the 'session' backend in bootstrap.php.
 */
class SessionConversationStore implements ConversationStoreInterface
{
    public function get(string $key): ?array
    {
        $data = Session::read($key);
        return is_array($data) ? $data : null;
    }

    public function put(string $key, array $messages): void
    {
        Session::write($key, $messages);
    }
}
