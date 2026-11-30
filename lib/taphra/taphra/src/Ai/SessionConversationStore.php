<?php
namespace Taphra\Ai;

use Taphra\Session;

/**
 * Conversation backend that persists messages in the PHP session.
 *
 * Registered as the 'session' backend in bootstrap.php. The session is
 * started on first use when it is not active yet; messages are kept under
 * the Taphra session namespace (Session::get() / Session::set()).
 */
class SessionConversationStore implements ConversationStoreInterface
{
    /**
     * The messages stored under $key in the session, or null when there are none. Starts the
     * session when needed.
     */
    public function get(string $key): ?array
    {
        $this->ensureStarted();
        $data = Session::get($key);
        return is_array($data) ? $data : null;
    }

    /**
     * Store the messages under $key in the session, starting it when needed.
     */
    public function put(string $key, array $messages): void
    {
        $this->ensureStarted();
        Session::set($key, $messages);
    }

    /**
     * Start the PHP session when it is not active yet.
     */
    private function ensureStarted(): void
    {
        if (!Session::isActive()) {
            Session::start();
        }
    }
}
