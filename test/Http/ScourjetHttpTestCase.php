<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\RunServiceProvider;
use Taphra\Testing\HttpTestCase;

/**
 * Base HttpTestCase for ScourJet HTTP tests.
 *
 * Provides a shared temp-dir lifecycle and rmdir_recursive helper,
 * consolidating the duplicated setUp/tearDown patterns from Task-2 tests.
 */
abstract class ScourjetHttpTestCase extends HttpTestCase
{
    protected string $tmpDir;

    /** The output-buffer depth when the test began (PHPUnit's own buffer included). */
    private int $obLevel = 0;

    protected function setUp(): void
    {
        $this->obLevel = ob_get_level();
        parent::setUp();
        $this->tmpDir = \App\Test\Support\TestDir::make('scourjet_test_');
        // Stores that find their own directory (settings, notifications, credits) read the test's
        // temp dir, never the real storage/scourjet. Tests may still point it elsewhere.
        putenv('SCOURJET_STORAGE=' . $this->tmpDir);

        // Isolate the workspace header so a SaaS-seam test (WorkspaceResolutionTest
        // sets HTTP_X_WORKSPACE_ID) can't bleed a non-default workspace into others.
        unset($_SERVER['HTTP_X_WORKSPACE_ID']);

        // Clear the file cache so data-dependent views don't leak between tests.
        $cacheDir = defined('APP_FILECACHE_PATH') ? APP_FILECACHE_PATH : (APP_PATH . '/tmp/Filecache');
        if (is_dir($cacheDir)) {
            foreach (glob($cacheDir . '/*') as $f) {
                if (is_file($f)) {
                    @unlink($f);   // another phpunit run on this tree may have removed it first
                }
            }
        }
    }

    /**
     * The app's own pipeline (app/Static/indexcommon.php) less CORS, the security headers and the
     * JSON body parser: the edition's routes, the production error shield and route guard (pass-throughs in dev), the
     * edition's gate (self-hosted, LocalGate: a pass-through in dev unless SCOURJET_LOCAL_GATE is on; hosted, HostedGate and
     * the visit counts), then the app's dispatcher.
     */
    protected function buildPipeline(): \Taphra\Http\MiddlewarePipeline
    {
        return (new \Taphra\Http\MiddlewarePipeline())
            ->pipe(new \App\Lib\Edition\EditionRoutes())
            ->pipe(new \App\Lib\Production\ErrorShield())
            ->pipe(new \App\Lib\Production\ErrorPages())
            ->pipe(new \App\Lib\I18n\LocaleRoutes())
            ->pipe(new \App\Lib\Production\RouteGuard())
            ->pipe(new \App\Lib\Edition\EditionGate())
            ->pipe(new \App\Lib\Production\AppActionDispatcher());
    }

    protected function tearDown(): void
    {
        // An action that throws or answers 404 leaves Taphra's FrontController buffer open (it calls
        // ob_start() and never closes it on the exception path): close what the test opened, so the
        // test is not reported risky. Buffers PHPUnit opened before setUp are never touched.
        while (ob_get_level() > $this->obLevel) { ob_end_clean(); }
        RunServiceProvider::reset();
        putenv('SCOURJET_STORAGE');
        if (is_dir($this->tmpDir)) {
            $this->rmdir_recursive($this->tmpDir);
        }
        parent::tearDown();
    }

    protected function rmdir_recursive(string $dir): void
    {
        foreach (scandir($dir) as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rmdir_recursive($path) : unlink($path);
        }
        rmdir($dir);
    }
}
