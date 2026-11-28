<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Clock;
use App\Lib\Harvester\Http\TransportFactory;
use App\Lib\Harvester\Provider\ScriptedScrape;

/**
 * A reveal through today's scrape API that works on every host (the default's fallback:
 * AwaitFallbackRevealDriver): the reviewed reveal script as custom_js, as CustomJsRevealDriver
 * sends it, then a scroll whose wait gives the script's clicks the time to land (scroll_down,
 * scroll_wait, scroll_callback).
 *
 * Measured on /scrape (2026-11-25): wait_for is evaluated before custom_js runs, so a wait on the
 * script's own done marker only ever waits its whole timeout; work the script leaves running (a
 * timer, a click's answer arriving by XHR) is not waited for, with js_timeout or
 * progressive_scroll either; the scroll runs after the script and its scroll_wait is waited out
 * in the page, so the script's clicks and their answers are in the HTML that comes back. The wait
 * is the script's whole phase (its total_ms) and MARGIN_MS, at most SCROLL_WAIT_MAX_MS: a single
 * wait of 60 s came back (5 credits, as a 5 s one), 90 s and 120 s never did (the render was
 * closed; not billed). The API scrolls on until scroll_callback returns false or the page height
 * has not changed after two scrolls (two waits on any real page: 50 s for a 23 s wait); the
 * callback ends it after the first wait once this reveal is done or gone (26 s). A phase longer
 * than the cap leaves is shortened to fit inside the one wait.
 *
 * There is no early return: every reveal takes the whole wait (CustomJsAwaitRevealDriver has
 * one). The result is read as CustomJsRevealDriver reads it, from this reveal's marker: done
 * (complete), there but not done (read, not complete: the wait ended first), or gone (`left`: a
 * click left the page).
 */
final class CustomJsScrollRevealDriver implements RevealDriver
{
    /** The scrape fields this driver needs the API to take. */
    public const FIELDS = ['custom_js', 'scroll_down', 'scroll_wait', 'scroll_callback'];
    /** Milliseconds the scroll waits beyond the script's whole phase (the script starts, the page settles after the last click). */
    public const MARGIN_MS = 3000;
    /** The longest scroll wait sent: twice it (a page whose script outlives a wait) and a page load stay inside the minute a render was measured to finish in. */
    public const SCROLL_WAIT_MAX_MS = 30000;

    public function __construct(
        private readonly ScriptedScrape $scrape,
        private readonly RevealVocabulary $vocabulary,
        /** The script (null: app/Config/reveal/reveal.js). */
        private readonly ?string $script = null,
    ) {}

    public function name(): string
    {
        return 'custom_js_scroll';
    }

    /** The scrape parameters of a reveal (but the url), for the reveal of $nonce. @return array<string,mixed> */
    public function params(?RevealRecipe $recipe, RevealOptions $options, ?string $nonce = null): array
    {
        $nonce ??= RevealScript::nonce();
        $limits = $options->limits + RevealScript::LIMITS;
        $limits['total_ms'] = max(1000, min((int) $limits['total_ms'], self::SCROLL_WAIT_MAX_MS - self::MARGIN_MS));
        $wait = $limits['total_ms'] + self::MARGIN_MS;
        $script = RevealScript::build($options->recipe($recipe), $this->vocabulary, $limits, $this->script, $nonce);
        // No wait_for of its own: one runs before the script. A host's (its page's app loading) is kept with its settings.
        return array_merge($options->settings, [
            'js' => 1,
            'response_type' => 'html',
            'custom_js' => base64_encode($script),
            'scroll_down' => 1,
            'scroll_wait' => $wait,
            'scroll_callback' => base64_encode(self::stillRunning($nonce)),
            // Room for the page's load and a second wait (the page grew), under the client's own timeout.
            'timeout' => min(TransportFactory::REVEAL_TIMEOUT - 5, max($options->timeout, (int) ceil(2 * $wait / 1000) + 30)),
        ]);
    }

    /**
     * The scroll's callback: the API scrolls on while it returns true, so the scroll stops once this
     * reveal's marker says done or is gone (the page was left), instead of waiting once more.
     */
    public static function stillRunning(string $nonce): string
    {
        return '() => { var m = document.getElementById("' . RevealScript::markerId($nonce) . '"); return !!m && m.getAttribute("data-state") !== "done"; }';
    }

    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
    {
        $start = Clock::micro();
        $nonce = RevealScript::nonce();
        $got = $this->scrape->scrapeScripted($url, $this->params($recipe, $options, $nonce));
        return RevealResult::ofScript($got['body'], $nonce, (int) $got['credits'], Clock::micro() - $start, $this->name());
    }
}
