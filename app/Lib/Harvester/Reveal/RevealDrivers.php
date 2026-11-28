<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Provider\ScriptedScrape;

/**
 * Which reveal driver a run uses (harvester.yml reveal.driver): `custom_js_await` (the default:
 * the reviewed reveal script awaited, the page back once it is done; a host whose pages come back
 * without the script having run is revealed with the scroll wait instead: AwaitFallbackRevealDriver),
 * `custom_js_scroll` (the same script given its time by a scroll wait after it, on every page),
 * `custom_js` (the script waited for with wait_for, which today's API evaluates before the
 * script), `actions` (the scrape API's own page actions: by explicit config only, once an
 * operator-approved contract test passed), or `auto` (page actions when the synced API
 * description lists ActionsRevealDriver::FIELDS, else the default). The engine sees only the
 * RevealDriver.
 */
final class RevealDrivers
{
    public const MODES = ['custom_js_await', 'custom_js_scroll', 'custom_js', 'actions', 'auto'];
    public const DEFAULT = 'custom_js_await';

    /** @param ?HostKnowledge $hosts where the hosts await does not work on are kept (null: for the driver's life only) */
    public static function for(ScriptedScrape $scrape, RevealVocabulary $vocabulary, string $mode = self::DEFAULT, ?HostKnowledge $hosts = null): RevealDriver
    {
        $actions = $mode === 'actions' || ($mode === 'auto' && $scrape->accepts(ActionsRevealDriver::FIELDS));
        return match (true) {
            $actions => new ActionsRevealDriver($scrape, $vocabulary),
            $mode === 'custom_js' => new CustomJsRevealDriver($scrape, $vocabulary),
            $mode === 'custom_js_scroll' => new CustomJsScrollRevealDriver($scrape, $vocabulary),
            default => new AwaitFallbackRevealDriver(new CustomJsAwaitRevealDriver($scrape, $vocabulary), new CustomJsScrollRevealDriver($scrape, $vocabulary), $hosts),
        };
    }

    /**
     * The name of the driver $mode picks where the API's description is not at hand (an estimate
     * of which saved reveals a pass reads again): `auto` as today's API answers it.
     */
    public static function nameOf(string $mode): string
    {
        return match ($mode) {
            'actions', 'custom_js', 'custom_js_scroll' => $mode,
            default => 'custom_js_await',
        };
    }
}
