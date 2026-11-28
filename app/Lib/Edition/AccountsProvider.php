<?php
namespace App\Lib\Edition;

use Psr\Http\Server\MiddlewareInterface;

/**
 * Accounts and sign-in: who the request is, and the front door that decides it. Self-hosted (LocalAccounts) there is one
 * local person and no sign-in: every page is theirs, the one default workspace holds every search, and they are the
 * install's admin. The hosted overlay signs people in with Ujeebu, keeps their sessions, and checks every
 * id against the signed-in workspace.
 */
interface AccountsProvider
{
    /**
     * The edition's own front door, run after the route guard and before the dispatcher (hosted: the session, the form
     * token, the sign-in, each id's owner). None self-hosted. @return list<MiddlewareInterface>
     */
    public function middleware(): array;

    /** The signed-in session's workspace; null when no one is signed in (always, self-hosted: the default workspace is used). */
    public function workspaceId(): ?string;

    /** The signed-in session's account; null when no one is signed in (always, self-hosted). */
    public function accountId(): ?string;

    /** The session's form token; '' without a session (always, self-hosted). */
    public function csrf(): string;

    /** The session cookie's name, which tells a signed-in visitor from a signed-out one; null without sign-in. */
    public function sessionCookie(): ?string;

    /** The signed-in person's own email, the one a page they read may show; '' self-hosted. */
    public function viewerEmail(): string;

    /** The session's own secret values (its id, its form token), hidden from what the person reads; [] without a session. @return list<string> */
    public function redactions(): array;

    /** Whether the person of $workspaceId is an admin (hosted: the accounts the settings list; self-hosted: the install's one person). */
    public function isAdmin(?string $workspaceId): bool;
}
