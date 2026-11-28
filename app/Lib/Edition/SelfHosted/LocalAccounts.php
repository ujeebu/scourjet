<?php
namespace App\Lib\Edition\SelfHosted;

use App\Lib\Edition\AccountsProvider;

/**
 * Self-hosted accounts: one local person, the one default workspace (WorkspaceContext::default), behind the install's
 * own gate (App\Lib\Local\LocalGate: the admin's password and signed session; off in dev mode unless asked for). That
 * person is the install's admin (its planning log reads as their own); no hosted account or session exists.
 */
final class LocalAccounts implements AccountsProvider
{
    /** The install's own gate (Host, Origin and CSRF on every write, the admin's signed session, setup until it is done). */
    public function middleware(): array { return [new \App\Lib\Local\LocalGate()]; }
    public function workspaceId(): ?string { return null; }
    public function accountId(): ?string { return null; }
    public function csrf(): string { return ''; }
    public function sessionCookie(): ?string { return null; }
    public function viewerEmail(): string { return ''; }
    public function redactions(): array { return []; }
    public function isAdmin(?string $workspaceId): bool { return true; }
}
