<?php
namespace App\Lib\Edition;

/**
 * Finds and loads the private overlay: a folder holding a composer package (its composer.json) that adds the hosted
 * edition to this core through the extension points (Extensions). The overlay is `hosted/` beside app/ in this
 * repository and in every hosted build; SCOURJET_OVERLAY_DIR names another folder. A tree without one (the public
 * tree, a self-hosted install) runs the core alone, and the edition is never hosted (Account\Edition::isHosted).
 *
 * The core never names an overlay class or file. What it needs to know is in the overlay's composer.json:
 *   - autoload / autoload-dev psr-4: the overlay's namespaces and folders (registered here, not by the core's composer);
 *   - extra.scourjet.overlay: its entry class, an Overlay, built once and asked to fill the Registry;
 *   - extra.scourjet.settings: the edition's settings file (hosted.json), read by Account\Edition.
 *
 * Nothing is loaded until the edition asks for it (Edition::isHosted() true and an extension point read), so a
 * self-hosted process with the overlay present includes none of its files. Tests register the overlay's autoloading
 * up front (test/bootstrap.php) so its own tests can name its classes, and can pretend it is absent.
 */
final class OverlayLoader
{
    public const ENV_DIR = 'SCOURJET_OVERLAY_DIR';

    private static bool $resolved = false;
    private static ?string $dir = null;
    private static bool $absent = false;
    /** @var array<string, mixed>|null */
    private static ?array $manifest = null;
    /** @var array<string, true> the folders whose autoloading is registered */
    private static array $autoloaded = [];
    private static ?Registry $registry = null;

    /** The core tree: the folder holding app/. */
    public static function coreRoot(): string
    {
        return dirname(__DIR__, 3);
    }

    /** The overlay's folder, or null when this tree has none (or a test pretends so). */
    public static function dir(): ?string
    {
        if (self::$absent) { return null; }
        if (!self::$resolved) {
            $env = getenv(self::ENV_DIR);
            $d = rtrim(is_string($env) && $env !== '' ? $env : self::coreRoot() . '/hosted', '/');
            self::$dir = is_file($d . '/composer.json') ? $d : null;
            self::$resolved = true;
        }
        return self::$dir;
    }

    /** True when this tree has an overlay. */
    public static function present(): bool
    {
        return self::dir() !== null;
    }

    /** The overlay's composer.json, [] without an overlay. @return array<string, mixed> */
    public static function manifest(): array
    {
        $dir = self::dir();
        if ($dir === null) { return []; }
        if (self::$manifest === null) {
            $m = json_decode((string) file_get_contents($dir . '/composer.json'), true);
            if (!is_array($m)) { throw new \RuntimeException('the overlay\'s composer.json is not valid JSON: ' . $dir . '/composer.json'); }
            self::$manifest = $m;
        }
        return self::$manifest;
    }

    /** The edition's settings file the overlay names (extra.scourjet.settings), or null. */
    public static function settingsFile(): ?string
    {
        $rel = self::manifest()['extra']['scourjet']['settings'] ?? null;
        return is_string($rel) && $rel !== '' ? self::dir() . '/' . ltrim($rel, '/') : null;
    }

    /** The overlay's tests folder (extra.scourjet.tests, else test/), or null when the tree has no overlay or it has none. */
    public static function testsDir(): ?string
    {
        if (!self::present()) { return null; }
        $rel = self::manifest()['extra']['scourjet']['tests'] ?? 'test';
        $d = self::dir() . '/' . trim(is_string($rel) ? $rel : 'test', '/');
        return is_dir($d) ? $d : null;
    }

    /**
     * Registers the overlay's psr-4 autoloading (with $dev, its autoload-dev too, for its tests). Nothing without an
     * overlay; each part once.
     */
    public static function autoload(bool $dev = false): void
    {
        $dir = self::dir();
        if ($dir === null) { return; }
        foreach ($dev ? ['autoload', 'autoload-dev'] : ['autoload'] as $part) {
            if (isset(self::$autoloaded[$dir . '|' . $part])) { continue; }
            self::$autoloaded[$dir . '|' . $part] = true;
            $map = [];
            foreach ((array) (self::manifest()[$part]['psr-4'] ?? []) as $prefix => $paths) {
                foreach ((array) $paths as $p) { $map[] = [(string) $prefix, $dir . '/' . trim((string) $p, '/') . '/']; }
            }
            if ($map === []) { continue; }
            spl_autoload_register(static function (string $class) use ($map): void {
                foreach ($map as [$prefix, $base]) {
                    if (!str_starts_with($class, $prefix)) { continue; }
                    $f = $base . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
                    if (is_file($f)) { require $f; return; }
                }
            });
        }
    }

    /**
     * The overlay's registry: its autoloading registered, its entry class (extra.scourjet.overlay) built and asked to
     * register, once a process. Throws when the tree has no overlay or the overlay is incomplete: a hosted process never
     * runs on the self-hosted defaults by mistake.
     */
    public static function registry(): Registry
    {
        if (self::$registry !== null) { return self::$registry; }
        if (!self::present()) { throw new \LogicException('the hosted edition needs the overlay, and this tree has none'); }
        self::autoload();
        $class = self::manifest()['extra']['scourjet']['overlay'] ?? null;
        if (!is_string($class) || !class_exists($class)) {
            throw new \LogicException('the overlay names no entry class it has (extra.scourjet.overlay in ' . self::dir() . '/composer.json)');
        }
        $overlay = new $class();
        if (!$overlay instanceof Overlay) { throw new \LogicException('the overlay\'s entry class is no ' . Overlay::class . ': ' . $class); }
        $r = new Registry();
        $overlay->register($r);
        $r->complete();
        return self::$registry = $r;
    }

    /** True once the overlay's registry was built in this process. */
    public static function loaded(): bool
    {
        return self::$registry !== null;
    }

    /** Tests: the overlay is $dir from now on (null: found again as at the start); what was loaded is forgotten. */
    public static function useDir(?string $dir): void
    {
        self::$absent = false;
        self::$resolved = $dir !== null;
        self::$dir = $dir !== null && is_file(rtrim($dir, '/') . '/composer.json') ? rtrim($dir, '/') : null;
        self::$manifest = null;
        self::$registry = null;
    }

    /** Tests: while on, this tree acts as one without an overlay (the public tree). */
    public static function pretendAbsent(bool $on): void
    {
        self::$absent = $on;
        if (!$on) { self::$manifest = null; }
    }
}
