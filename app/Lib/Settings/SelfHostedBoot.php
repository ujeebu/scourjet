<?php
namespace App\Lib\Settings;

/**
 * A self-hosted process's start (the web app, a worker, the scheduler): the install's routing (Routing, read by
 * ProviderSetup from what Settings saved with the environment as the fallback) put in force for this process, the
 * models following it (Llm\Models: the reader's and the planner's), the data APIs Settings > Data sources turned on
 * (Engine\DataApi\InstallSources), and the data connections' and data APIs' keys put in this process's environment,
 * where a pass's providers and the processes it starts read them. A value an earlier boot took from Settings (the
 * parent's, inherited) is taken from Settings again, never read as the environment's. Called where a process starts,
 * never when hosted (a hosted process holds no workspace's key).
 */
final class SelfHostedBoot
{
    /** The install's state under $storageDir, now in force. */
    public static function apply(string $storageDir): ProviderSetup
    {
        $state = ProviderSetup::forInstall($storageDir);
        foreach ($state->exports() as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        self::use($state->routing(), $state->dataSources());
        return $state;
    }

    /**
     * Run this process on $routing (null: none): the routing in force, and the models that follow it; and on $sources, the data
     * APIs Settings > Data sources turned on (null: none in force, each at its default).
     */
    public static function use(?Routing $routing, ?\App\Lib\Engine\DataApi\InstallSources $sources = null): void
    {
        Routing::use($routing);
        \App\Lib\Harvester\Llm\Models::follow($routing);
        \App\Lib\Engine\DataApi\InstallSources::use($sources);
    }
}
