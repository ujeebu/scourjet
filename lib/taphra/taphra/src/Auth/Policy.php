<?php
namespace Taphra\Auth;

/**
 * Base class for resource authorization policies (Pundit-style).
 *
 * Create a subclass in app/Policies/ for each resource type you want to protect.
 * Method names map to abilities:  view, create, update, delete, etc.
 *
 * Methods that operate on an existing resource receive ($user, $resource).
 * Methods that do not require a resource (e.g. create) receive ($user) only.
 *
 * The $user value is whatever PolicyGate::resolveUser() returns — by default
 * Auth::user() (the session user, or the verified JWT user with JwtAuth).
 *
 * Example:
 *
 *   class PostPolicy extends Policy {
 *
 *     public function view($user, array $post): bool {
 *       return true; // public
 *     }
 *
 *     public function create($user): bool {
 *       return $user !== null;
 *     }
 *
 *     public function update($user, array $post): bool {
 *       return isset($user['id']) && $user['id'] === $post['author_id'];
 *     }
 *
 *     public function delete($user, array $post): bool {
 *       return isset($user['role']) && $user['role'] === 'admin';
 *     }
 *   }
 */
abstract class Policy
{
    /**
     * Called before any ability check.
     * Return true to allow all abilities, false to deny all, or null to continue
     * to the specific ability method.
     *
     * Override in a subclass to implement role-based super-user access.
     *
     * @param  mixed $user
     * @return bool|null
     */
    public function before(mixed $user): bool|null
    {
        return null;
    }
}
