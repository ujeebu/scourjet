<?php

namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\HarvesterFactory;
use App\Lib\Harvester\Llm\TaphraLlm;

/**
 * Singleton seam for RunService.
 *
 * Production: resolve() auto-builds a file-backed instance, wiring a real TaphraLlm: hosted when ANTHROPIC_API_KEY is
 *             present in the process environment; self-hosted on the install's routing (Settings\Routing: the AI planner's
 *             and reader's connections, in order), its keys put in this process's environment (Settings\SelfHostedBoot).
 *             With an AI, it installs the plan-and-data assistant over that service (Assist\PlanDataAssistant: the
 *             command center's questions get answers, spec item 17) unless one is installed already.
 * Tests: set() injects a fresh isolated instance; reset() clears it between tests.
 *        When a service was set() via the test seam, the env-wiring path does NOT run, and no assistant is installed;
 *        both take back the assistant resolve() installed.
 */
final class RunServiceProvider
{
    private static ?RunService $instance = null;

    /** The AI resolve() built the service with (null: none configured, or a service set() by a test). */
    private static ?\App\Lib\Harvester\Llm\Llm $llm = null;

    /** The assistant resolve() installed, so that set() and reset() take back that one only. */
    private static ?Assistant $installed = null;

    private function __construct() {}

    public static function set(RunService $service): void
    {
        self::forgetAssistant();
        self::$instance = $service;
        self::$llm = null;
        if (self::$booted) { \App\Lib\Settings\SelfHostedBoot::use(null); }
        self::$booted = false;
    }

    public static function reset(): void
    {
        self::forgetAssistant();
        self::$instance = null;
        self::$llm = null;
        // The routing resolve() put in force (self-hosted: SelfHostedBoot) goes with it.
        if (self::$booted) { \App\Lib\Settings\SelfHostedBoot::use(null); }
        self::$booted = false;
    }

    /** Whether resolve() put the install's AI in force (SelfHostedBoot), so that reset() takes it back. */
    private static bool $booted = false;

    private static function forgetAssistant(): void
    {
        if (self::$installed !== null && AssistantProvider::get() === self::$installed) { AssistantProvider::set(null); }
        self::$installed = null;
    }

    /** The AI the resolved service was built with, null when none (the content check asks it: Policy\PolicyCheck::forApp). */
    public static function llm(): ?\App\Lib\Harvester\Llm\Llm
    {
        return self::$instance !== null ? self::$llm : null;
    }

    /**
     * Hosted: no workspace's own keys here: every search gets its account's key where its pass starts (HostedEnvironment),
     * and the AI is ScourJet's own (the server environment's Anthropic key), on the fast model.
     */
    private static function hostedLlm(HarvesterConfig $global): ?\App\Lib\Harvester\Llm\Llm
    {
        if ((string) getenv('ANTHROPIC_API_KEY') === '') { return null; }
        HarvesterFactory::configureAi($global);
        return new TaphraLlm(\App\Lib\Harvester\Llm\Models::fast());
    }

    /**
     * Self-hosted, bring-your-own-keys: the install's routing (Settings\Routing: Settings, the environment as the fallback)
     * put in force (SelfHostedBoot), its data connections' keys in this process's environment, where the providers and the
     * workers it starts read them. The AI client routes each call to its role's connections in order (TaphraLlm::routed: the
     * planner's or the reader's), so a fallback is the role's next connection. Provider resolution is lazy (only on
     * complete()/extract()), so configuring here never connects or throws. Null when the install has no AI.
     */
    private static function selfHostedLlm(string $storageDir, HarvesterConfig $global): ?\App\Lib\Harvester\Llm\Llm
    {
        $setup = \App\Lib\Settings\SelfHostedBoot::apply($storageDir);
        self::$booted = true;
        if (isset($setup->missing()['ai'])) { return null; }
        HarvesterFactory::configureAi($global);
        return new TaphraLlm($setup->routing()->readerModel());
    }

    public static function resolve(): RunService
    {
        if (self::$instance === null) {
            $storageDir = getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet';
            if (!is_dir($storageDir)) {
                mkdir($storageDir, 0777, true);
            }

            self::$llm = null;
            $global = HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml');
            $llm = \App\Lib\Account\Edition::isHosted() ? self::hostedLlm($global) : self::selfHostedLlm($storageDir, $global);
            self::$llm = $llm;
            self::$instance = RunServiceFactory::fileBacked($storageDir, $llm);
            // The command center's questions answered where there is an AI (spec item 17): its answers' service, else none.
            if (AssistantProvider::get() === null && ($assistant = \App\Lib\Harvester\Assist\PlanDataAssistant::of(self::$instance)) !== null) {
                AssistantProvider::set(self::$installed = $assistant);
            }
        }
        return self::$instance;
    }
}
