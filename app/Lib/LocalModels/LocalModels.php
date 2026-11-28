<?php

declare(strict_types=1);

namespace App\Lib\LocalModels;

/**
 * Which models client this process uses (deploy/models/README.md):
 * - the one a test set (use());
 * - none under the test suite's network guard: a sidecar left running on the machine is local, so the guard would let a
 *   test reach it; the suite never depends on one (a test that wants the models sets a fake);
 * - the sidecar SCOURJET_MODELS_URL names (for instance http://127.0.0.1:8097, in the install's environment file);
 * - none without it.
 *
 * A use that asked and got no answer says so once a process (notice()): what it did instead is what ScourJet does without
 * the models, by rules alone.
 */
final class LocalModels
{
    public const URL_ENV = 'SCOURJET_MODELS_URL';

    private static ?ModelsClient $override = null;
    private static ?ModelsClient $client = null;
    /** @var array<string, true> the uses already told the sidecar did not answer (this process) */
    private static array $told = [];

    public static function client(): ModelsClient
    {
        if (self::$override !== null) { return self::$override; }
        if (\App\Lib\Net\NoNetwork::active()) { return new NoModels('the test suite uses no models sidecar'); }
        if (self::$client === null) {
            $url = trim((string) getenv(self::URL_ENV));
            self::$client = $url === '' ? new NoModels() : new HttpModelsClient($url);
        }
        return self::$client;
    }

    /**
     * True when this process has models to ask: a test's client, or the sidecar SCOURJET_MODELS_URL names. A use that is
     * switched on (model_dedupe, model_entity_check) does nothing without one, and says nothing: an install with no
     * sidecar runs as one with the uses off.
     */
    public static function configured(): bool
    {
        return !(self::client() instanceof NoModels);
    }

    /** A test's client (null: back to the environment's). */
    public static function use(?ModelsClient $client): void
    {
        self::$override = $client;
        self::$client = null;
        self::$told = [];
    }

    /**
     * The one line a use says when the models did not answer it: once a process for each use, '' after. $use names it
     * ("Duplicates"), $fallback what ran instead ("were found by rules alone").
     */
    public static function notice(ModelsClient $client, string $use, string $fallback): string
    {
        if (isset(self::$told[$use])) { return ''; }
        self::$told[$use] = true;
        $why = $client->lastFailure();
        return 'The local models did not answer' . ($why !== '' ? ' (' . $why . ')' : '') . ': ' . $use . ' ' . $fallback . ', as without them';
    }
}
