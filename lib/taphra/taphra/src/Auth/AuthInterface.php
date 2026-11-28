<?php
namespace Taphra\Auth;

/**
 * Contract for Taphra authentication drivers.
 *
 * Implement this interface to create a custom auth driver
 * (e.g. token-based, LDAP, OAuth callback, SAML assertion):
 *
 *   class MyAuth implements AuthInterface {
 *       public function login(array $user): void { ... }
 *       public function logout(): void { ... }
 *       public function check(): bool { ... }
 *       public function user(string $field = null) { ... }
 *   }
 *
 *   Auth::setDriver(new MyAuth());
 */
interface AuthInterface
{
    /**
     * Persist an authenticated user for the current request/session.
     *
     * @param  array $user Associative array with at least an 'id' key.
     * @return void
     */
    public function login(array $user): void;

    /**
     * Terminate the current authentication session.
     *
     * @return void
     */
    public function logout(): void;

    /**
     * Determine whether a user is currently authenticated.
     *
     * @return bool
     */
    public function check(): bool;

    /**
     * Return the authenticated user's data, or null if not logged in.
     *
     * When $field is provided return only that field's value (or null).
     *
     * @param  string|null $field Specific field to retrieve, e.g. 'id', 'role'.
     * @return mixed
     */
    public function user(?string $field = null);
}
