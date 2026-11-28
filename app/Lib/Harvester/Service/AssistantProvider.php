<?php
namespace App\Lib\Harvester\Service;

/** Where the command center finds the assistant (Assistant): none until the engine's is installed; tests install a stand-in. */
final class AssistantProvider
{
    private static ?Assistant $assistant = null;

    public static function set(?Assistant $assistant): void { self::$assistant = $assistant; }

    public static function get(): ?Assistant { return self::$assistant; }
}
