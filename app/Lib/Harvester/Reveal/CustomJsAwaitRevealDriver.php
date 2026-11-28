<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Clock;
use App\Lib\Harvester\Http\TransportFactory;
use App\Lib\Harvester\Provider\ScriptedScrape;

/**
 * A reveal through today's scrape API with the reviewed reveal script awaited: custom_js is
 * `await <the script>`, so the page comes back once the script is done, with no fixed wait.
 *
 * Measured on /scrape (2026-11-25): the API runs custom_js as the body of an async function and
 * waits for it, so a top-level await holds the response (a 4 s await came back at 6.8 s, the
 * marker written after it in the HTML). A timer the script does not await is not waited for,
 * which is why a script's own asynchronous work looked lost. The reveal script returns a Promise
 * of its results; awaiting it waits for its clicks and their answers within its own limits
 * (RevealScript::LIMITS: 5 s a click, 20 s in all). The Ujeebu docs show the same top-level
 * await in their SDK examples, but do not promise it: a scrape that ran custom_js as a classic
 * script would refuse the await (a syntax error) and every reveal would come back without its
 * marker (`left`), never as a revealed page.
 *
 * The result is read as the other script drivers read it, from this reveal's marker.
 */
final class CustomJsAwaitRevealDriver implements RevealDriver
{
    public function __construct(
        private readonly ScriptedScrape $scrape,
        private readonly RevealVocabulary $vocabulary,
        /** The script (null: app/Config/reveal/reveal.js). */
        private readonly ?string $script = null,
    ) {}

    public function name(): string
    {
        return 'custom_js_await';
    }

    /** The scrape parameters of a reveal (but the url), for the reveal of $nonce. @return array<string,mixed> */
    public function params(?RevealRecipe $recipe, RevealOptions $options, ?string $nonce = null): array
    {
        $nonce ??= RevealScript::nonce();
        $script = RevealScript::build($options->recipe($recipe), $this->vocabulary, $options->limits, $this->script, $nonce);
        $limits = $options->limits + RevealScript::LIMITS;
        // No wait_for of its own (a host's is kept with its settings) and no scroll: the await is the wait.
        return array_merge($options->settings, [
            'js' => 1,
            'response_type' => 'html',
            'custom_js' => base64_encode('await ' . $script),
            // The page's load, the script's whole phase and a margin, under the client's own timeout.
            'timeout' => min(TransportFactory::REVEAL_TIMEOUT - 5, max($options->timeout, (int) ceil($limits['total_ms'] / 1000) + 30)),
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
