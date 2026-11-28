<?php
namespace App\Test\Edition;

use PHPUnit\Framework\TestCase;

/**
 * The core never reaches into the overlay (docs/editions.md): no core file names an overlay class (a use, a name in
 * code, a class name in a string) or one of the overlay's own folders, the core's routes go to core controllers only,
 * and the core's composer.json names no overlay. The overlay reaches the core through the extension points
 * (App\Lib\Edition) only. Comments may mention the overlay; code may not. Runs the same with or without hosted/.
 */
final class CoreBoundaryTest extends TestCase
{
    /** The overlay's namespace, as code or a string would write it (one or two backslashes). */
    private const OVERLAY_NAME = '/ScourJet\\\\{1,2}Hosted(\\\\|\b)/i';

    /** The overlay's own folders, as a path would name them (hosted/src, ...); the hosted storage (<storage>/hosted) is not one. */
    private const OVERLAY_PATH = '#(^|[^A-Za-z0-9_.-])hosted/(src|views|layouts|config|static|bin|test|deploy)(/|\'|"|$)#';

    /** The one core file that names the overlay's folder: the loader, which looks for <core>/hosted. */
    private const LOADER = 'app/Lib/Edition/OverlayLoader.php';

    /** The release tooling's own tests: they build a release from the core and the overlay, and a public tree without it. */
    private const RELEASE_TOOLING = ['test/Release/BuildReleaseTest.php', 'test/Release/ExportPublicTest.php'];

    private static function root(): string { return dirname(__DIR__, 2); }

    /** @return list<string> every core PHP file (views, layouts and elements included), relative to the root */
    private static function coreFiles(): array
    {
        $out = [];
        foreach (['app', 'bin', 'test'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root() . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $rel = substr($f->getPathname(), strlen(self::root()) + 1);
                if (str_ends_with($rel, '.php') && !str_starts_with($rel, 'app/tmp/') && !str_contains($rel, '/fixtures/')) { $out[] = $rel; }
            }
        }
        foreach (glob(self::root() . '/*.php') ?: [] as $f) { $out[] = basename($f); }
        sort($out);
        return $out;
    }

    public function test_no_core_file_names_an_overlay_class(): void
    {
        $bad = [];
        foreach (self::coreFiles() as $rel) {
            foreach (\PhpToken::tokenize((string) file_get_contents(self::root() . '/' . $rel)) as $t) {
                if ($t->is([T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_WHITESPACE])) { continue; }
                if (preg_match(self::OVERLAY_NAME, $t->text) === 1) { $bad[] = $rel . ':' . $t->line . ' ' . trim(mb_substr($t->text, 0, 80)); }
            }
        }
        $this->assertSame([], $bad, 'core code reaches the overlay only through App\Lib\Edition\Extensions');
    }

    public function test_no_core_file_names_an_overlay_folder(): void
    {
        $bad = [];
        foreach (self::coreFiles() as $rel) {
            if ($rel === self::LOADER || in_array($rel, self::RELEASE_TOOLING, true)) { continue; }
            foreach (\PhpToken::tokenize((string) file_get_contents(self::root() . '/' . $rel)) as $t) {
                if (!$t->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])) { continue; }
                if (preg_match(self::OVERLAY_PATH, $t->text) === 1) { $bad[] = $rel . ':' . $t->line . ' ' . trim(mb_substr($t->text, 0, 80)); }
            }
        }
        $this->assertSame([], $bad, 'the overlay\'s files are its own: the core names none of them (OverlayLoader reads its composer.json)');
    }

    public function test_the_loader_names_only_the_overlay_folder_and_its_manifest(): void
    {
        $named = [];
        foreach (\PhpToken::tokenize((string) file_get_contents(self::root() . '/' . self::LOADER)) as $t) {
            if ($t->is(T_CONSTANT_ENCAPSED_STRING) && stripos($t->text, 'hosted') !== false && !str_contains($t->text, ' ')) { $named[] = trim($t->text, "'\""); }
        }
        $this->assertSame(['/hosted'], array_values(array_unique($named)), 'the loader looks for <core>/hosted and reads only what its composer.json says');
    }

    public function test_every_core_route_goes_to_a_core_controller(): void
    {
        $routes = \Symfony\Component\Yaml\Yaml::parseFile(self::root() . '/app/Config/routes.yml') ?: [];
        $bad = [];
        foreach ((array) $routes as $section => $entries) {
            foreach ((array) $entries as $path => $target) {
                if (!is_string($target) || !str_contains($target, '/')) { continue; }
                $name = ucfirst(explode('/', $target)[0]);
                if (!is_file(self::root() . '/app/Controllers/' . $name . 'Controller.php')) { $bad[] = $section . ' ' . $path . ': ' . $target; }
            }
        }
        $this->assertSame([], $bad, 'an edition\'s routes are its own (Edition\Pages::routes), never in app/Config/routes.yml');
    }

    public function test_the_core_package_names_no_overlay(): void
    {
        $composer = (string) file_get_contents(self::root() . '/composer.json');
        $this->assertDoesNotMatchRegularExpression(self::OVERLAY_NAME, $composer, 'the overlay registers its own autoloading (OverlayLoader)');
        $this->assertStringNotContainsString('scourjet-hosted', $composer);
        $this->assertDoesNotMatchRegularExpression('#"hosted/#', $composer);
    }
}
