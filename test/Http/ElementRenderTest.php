<?php

namespace App\Test\Http;

use App\Controllers\ProjectsController;
use Taphra\Cache\Cache;

/**
 * Proves that renderElement() works inside the test harness.
 *
 * RED: before CacheConfigManager + cache.yml exist, render() crashes with
 *      "Class CacheConfigManager not found" when Cache::init() fires.
 *      renderElement() with null cacheRules is already safe, so the RED
 *      evidence is exercised via the /projects route which now calls the
 *      normal render() path (not directRender).
 *
 * GREEN: after the fix both render() and renderElement() resolve cleanly.
 */
class ElementRenderTest extends ScourjetHttpTestCase
{
    /**
     * Exercises render() through the normal Taphra view path (not directRender).
     * Before the fix, Cache::getInstance()->getActionCacheRules() fatals on
     * missing CacheConfigManager; after the fix it returns an empty CacheRules
     * with ttl=0 and the page renders normally.
     */
    public function test_render_does_not_crash_on_missing_cache_config(): void
    {
        $this->get('/searches')
             ->assertOk()
             ->assertSee('Searches');
    }

    /**
     * Exercises renderElement() directly on a controller instance.
     * Returns the element HTML string without going through the HTTP pipeline.
     */
    public function test_render_element_returns_element_html(): void
    {
        $ctrl = new ProjectsController();
        $ctrl->name   = 'projects';
        $ctrl->action = 'index';

        $html = $ctrl->renderElement('test_ping', [], false);

        $this->assertIsString($html);
        $this->assertStringContainsString('<span>ping</span>', $html);
    }
}
