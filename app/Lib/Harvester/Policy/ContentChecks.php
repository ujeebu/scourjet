<?php
namespace App\Lib\Harvester\Policy;

/**
 * Which content check the facade calls (ContentCheck). The app's front controller installs ScourJet's
 * content policy (PolicyCheck::forApp) for every request it serves, the UI's, the API's and MCP's alike;
 * anywhere else (the operator's scripts, the workers, tests) it is one that allows everything unless one
 * is installed (tests install a spy, or a PolicyCheck with a fake model).
 */
final class ContentChecks
{
    private static ?ContentCheck $installed = null;

    public static function installed(): ContentCheck
    {
        return self::$installed ??= new class implements ContentCheck {
            public function check(string $surface, array $text, array $context = []): ?Verdict { return null; }
        };
    }

    /** Installs $check (null: the one that allows everything again). */
    public static function install(?ContentCheck $check): void
    {
        self::$installed = $check;
    }
}
