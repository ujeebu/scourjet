<?php

declare(strict_types=1);

namespace App\Lib\Engine;

use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Llm\Models;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\LlmMeter;

/**
 * Engine v2's deciding model (source-selection 6.5): the strongest model, asked at decision points only (the source plan
 * and the reconsiderations between batches), never per page. Hosted: harvester.yml engine.deciding_model; self-hosted:
 * the install's strong model (its Settings, or the one local model).
 */
final class DecidingModel
{
    /** @var ?string the hosted setting, as read */
    private static ?string $hosted = null;

    /** A harness's choice of deciding model (a local comparison run with the hosted one), over the edition's. */
    public const ENV = 'SCOURJET_DECIDING_MODEL';

    public static function name(): string
    {
        $forced = getenv(self::ENV);
        if (is_string($forced) && trim($forced) !== '') {
            return trim($forced);
        }
        if (!\App\Lib\Account\Edition::isHosted()) {
            return Models::strong();
        }
        return self::hosted() !== '' ? self::hosted() : Models::strong();
    }

    /** The hosted edition's deciding model, harvester.yml engine.deciding_model ('' when it names none). */
    public static function hosted(): string
    {
        if (self::$hosted === null) {
            $file = dirname(__DIR__, 2) . '/Config/harvester.yml';
            $yml = is_file($file) ? (array) (\Symfony\Component\Yaml\Yaml::parseFile($file) ?? []) : [];
            self::$hosted = trim((string) ($yml['engine']['deciding_model'] ?? ''));
        }
        return self::$hosted;
    }

    /**
     * The client a deciding call is made with: ScourJet's own AI client, asking the provider for the deciding model by name
     * (a client that sends no model is answered by the provider's configured one: source-selection bug 2), on $meter when
     * given (a pass's: its AI billed and capped with the pass), through the provider $base asks (self-hosted, the AI
     * planner role's connections: Settings\Routing). A test's own client is used as it is.
     */
    public static function client(Llm $base, string $purpose, ?LlmMeter $meter = null): Llm
    {
        return $base instanceof TaphraLlm ? new TaphraLlm(self::name(), $meter, $purpose, $base->providerName(), true) : $base;
    }
}
