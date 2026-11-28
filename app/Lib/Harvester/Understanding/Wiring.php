<?php
namespace App\Lib\Harvester\Understanding;

use App\Lib\Harvester\Llm\Llm;

/**
 * The production Understander (RunServiceFactory::fileBacked): the reading on the drafter's model, asked
 * by name (Llm\RoleModels::forReading: the model it names answers it, not the client's configured one),
 * and the lookups through the search's own providers, built for its workspace as a pass builds them
 * (the hosted edition: Ujeebu production with the account's key, paced and metered like every
 * other call). Only used when the understand_first feature is on.
 */
final class Wiring
{
    /** The model the reading runs on by default: the drafter's (ConfigSynthesizer in RunServiceFactory), Llm\Models::strong(). */
    public const MODEL = \App\Lib\Harvester\Llm\Models::STRONG;

    public static function understander(Llm $llm, ?\App\Lib\Harvester\LlmMeter $meter = null): Understander
    {
        return new Understander(new AssignmentReader(\App\Lib\Harvester\Llm\RoleModels::forReading($llm), \App\Lib\Harvester\Llm\Models::strong()), static function (string $workspace): ?NameLookup {
            try {
                return self::lookup($workspace);
            } catch (\Throwable $e) {
                error_log('SJ understanding: no lookup for this search: ' . $e::class);
                return null;
            }
        }, $meter);
    }

    /** A lookup through the providers a pass of this workspace would use. */
    public static function lookup(string $workspace): NameLookup
    {
        $global = \App\Lib\Harvester\Service\RunQueries::loadConfig();
        $catalog = \App\Lib\Harvester\Provider\ProviderCatalog::installed();
        $meter = new \App\Lib\Harvester\CostMeter();
        $providers = (new \App\Lib\Harvester\Provider\ProviderResolver($catalog,
            \App\Lib\Harvester\Http\TransportFactory::forPass($global, $workspace !== '' ? $workspace : null), $meter,
            \App\Lib\Edition\Extensions::keys()->providerEnv($workspace), \App\Lib\Harvester\Knowledge\UjeebuKnowledge::installed()))
            ->resolve(\App\Lib\Edition\Extensions::keys()->providerSelection([]));
        return new WebNameLookup($providers->serp, $providers->pages, $meter);
    }
}
