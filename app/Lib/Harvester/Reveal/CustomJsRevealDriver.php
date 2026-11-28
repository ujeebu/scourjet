<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Clock;
use App\Lib\Harvester\Provider\ScriptedScrape;

/**
 * A reveal through today's scrape API: a rendered scrape (js) whose custom_js is the reviewed
 * reveal script with the recipe and the phrase lists as its one JSON value (RevealScript), sent
 * as a JSON body (a script is longer than a query string holds).
 *
 * The script waits for the page itself, writes its progress into the page as it goes, and marks
 * the page done (#sj-reveal-<nonce>[data-state="done"], the nonce fresh for each reveal so a page
 * cannot forge it); wait_for names that marker. Measured on /scrape (2026-11-25), the API
 * evaluates wait_for before custom_js runs, so this wait never sees the marker (it waits its
 * whole timeout) and nothing the script does after its first synchronous pass is awaited: only
 * a reveal whose control changes the page at once comes back revealed. Kept selectable
 * (reveal.driver custom_js) for an API that waits after the script; the default awaits it
 * (AwaitFallbackRevealDriver). A page that comes back without this reveal's marker at all was left by a click
 * (`left`): it is not the row's page and is never read; one whose marker is there but not done
 * is read (`complete` false).
 */
final class CustomJsRevealDriver implements RevealDriver
{
    /** The selector the scrape waits for: the script marks the page with it once done. */
    public static function doneSelector(string $nonce): string
    {
        return '#' . RevealScript::markerId($nonce) . '[data-state="done"]';
    }

    public function __construct(
        private readonly ScriptedScrape $scrape,
        private readonly RevealVocabulary $vocabulary,
        /** The script (null: app/Config/reveal/reveal.js). */
        private readonly ?string $script = null,
    ) {}

    public function name(): string
    {
        return 'custom_js';
    }

    /** The scrape parameters of a reveal (but the url), for the reveal of $nonce. @return array<string,mixed> */
    public function params(?RevealRecipe $recipe, RevealOptions $options, ?string $nonce = null): array
    {
        $nonce ??= RevealScript::nonce();
        $script = RevealScript::build($options->recipe($recipe), $this->vocabulary, $options->limits, $this->script, $nonce);
        $limits = $options->limits + RevealScript::LIMITS;
        // The scrape waits for the done marker a little longer than the script's whole phase.
        $wait = (int) ceil($limits['total_ms'] / 1000) + 10;
        return array_merge($options->settings, [
            'js' => 1,
            'response_type' => 'html',
            'custom_js' => base64_encode($script),
            'wait_for' => self::doneSelector($nonce),
            'wait_for_timeout' => $wait,
            'timeout' => max($options->timeout, $wait + 30),
        ]);
    }

    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
    {
        $start = Clock::micro();
        $nonce = RevealScript::nonce();
        $got = $this->scrape->scrapeScripted($url, $this->params($recipe, $options, $nonce));
        return RevealResult::ofScript($got['body'], $nonce, (int) $got['credits'], Clock::micro() - $start, $this->name());
    }
}
