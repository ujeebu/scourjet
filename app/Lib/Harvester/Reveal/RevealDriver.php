<?php
namespace App\Lib\Harvester\Reveal;

/**
 * Reveals what a page hides behind a user action and returns the page as it then stands. The
 * engine never cares how: the custom_js drivers run the reviewed reveal script through a
 * scrape's custom_js today (CustomJsAwaitRevealDriver awaits it, the default with
 * AwaitFallbackRevealDriver; CustomJsScrollRevealDriver gives it its time with a scroll wait;
 * CustomJsRevealDriver waits on its marker);
 * ActionsRevealDriver maps the recipe onto the scrape API's own page actions once the API offers
 * them (RevealDrivers picks).
 */
interface RevealDriver
{
    /** A short name for logs and the run's notices (custom_js_scroll, custom_js_await, custom_js, actions). */
    public function name(): string;

    /**
     * @param ?RevealRecipe $recipe what to click (null: auto-detect the option's kinds)
     * @throws \RuntimeException when the page could not be fetched at all
     */
    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult;
}
