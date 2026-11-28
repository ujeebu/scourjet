<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Engine\Review\ReviewDataset;

/**
 * Whose work a planning log line records, which decides what it may hold (EventFields):
 * - own: a search of a workspace whose person may open the admin area (AdminAccess: hosted.json `admins` on hosted; the
 *   install's person on a self-hosted install, which logs only when switched on), and the plan review's requests;
 * - customer: any other. A workspace that cannot be told is a customer's (the strict one).
 */
final class LogSource
{
    /** @var ?\Closure(?string): bool a test's admins (null: the installed AdminAccess) */
    private static ?\Closure $admins = null;

    public static function of(?string $workspaceId, ?string $datasetId = null): string
    {
        if ($datasetId !== null && str_starts_with($datasetId, ReviewDataset::ID_PREFIX)) { return EventFields::OWN; }
        try {
            $admin = self::$admins !== null ? (self::$admins)($workspaceId) : \App\Lib\Edition\Extensions::accounts()->isAdmin($workspaceId);
            return $admin ? EventFields::OWN : EventFields::CUSTOMER;
        } catch (\Throwable) {
            return EventFields::CUSTOMER;
        }
    }

    /** Tests: whose workspaces are an admin's (null: the installed list again). @param ?\Closure(?string): bool $admins */
    public static function useAdmins(?\Closure $admins): void
    {
        self::$admins = $admins;
    }
}
