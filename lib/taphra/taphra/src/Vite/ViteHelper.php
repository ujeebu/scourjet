<?php
namespace Taphra\Vite;

/**
 * Vite asset helper for Taphra layouts.
 *
 * Handles both development mode (Vite dev server with HMR) and production
 * mode (hashed assets from the built manifest).
 *
 * --- Configuration ---
 *
 *   ViteHelper::configure([
 *       'build_dir'   => '/var/www/myapp/public/dist',  // path to Vite output dir
 *       'public_path' => '/dist',                        // URL prefix for built assets
 *       'dev_url'     => 'http://localhost:5173',        // Vite dev server URL
 *       'dev_mode'    => true,                           // override auto-detection
 *   ]);
 *
 * Auto-detection: dev mode is on when the app runs in development (APP_ENV=dev).
 *
 * --- Usage in a layout file ---
 *
 *   <?php use Taphra\Vite\ViteHelper; ?>
 *   <?= ViteHelper::reactRefresh() ?>         <!-- React only; no-op in prod -->
 *   <?= ViteHelper::tags('src/main.tsx') ?>   <!-- emits <link> + <script> tags -->
 *
 * --- Usage for arbitrary assets ---
 *
 *   <img src="<?= ViteHelper::asset('src/images/logo.png') ?>">
 */
class ViteHelper
{
    /** @var string|null Absolute path to the Vite output directory */
    private static $buildDir  = null;

    /** @var string URL prefix for built assets (e.g. '/dist') */
    private static $publicPath = '/dist';

    /** @var string Vite dev server base URL */
    private static $devUrl    = 'http://localhost:5173';

    /** @var bool|null null = auto-detect from APP_MODE */
    private static $devMode   = null;

    /** @var array|null Parsed manifest.json; null = not yet loaded */
    private static $manifest  = null;

    // -------------------------------------------------------------------------
    // Configuration
    // -------------------------------------------------------------------------

    /**
     * @param array $options  Accepted keys: build_dir, public_path, dev_url, dev_mode
     */
    public static function configure(array $options): void
    {
        if (isset($options['build_dir']))   self::$buildDir   = rtrim($options['build_dir'], '/');
        if (isset($options['public_path'])) self::$publicPath = rtrim($options['public_path'], '/');
        if (isset($options['dev_url']))     self::$devUrl     = rtrim($options['dev_url'], '/');
        if (array_key_exists('dev_mode', $options)) {
            self::$devMode  = ($options['dev_mode'] === null) ? null : (bool) $options['dev_mode'];
            self::$manifest = null; // reset on reconfigure
        }
    }

    // -------------------------------------------------------------------------
    // Public API
    // -------------------------------------------------------------------------

    /**
     * Return the complete set of HTML tags (<link> + <script>) for an entry point.
     *
     * In dev mode: emits the Vite client script and a module script pointing at
     * the dev server, enabling HMR.
     * In production: reads manifest.json and emits fingerprinted URLs.
     *
     * @param  string $entry  Entry file path relative to the Vite root (e.g. 'src/main.tsx')
     * @return string
     */
    public static function tags(string $entry): string
    {
        return self::isDevMode() ? self::devTags($entry) : self::prodTags($entry);
    }

    /**
     * Return the URL for any asset (entry point or static file).
     *
     * In dev mode: returns a URL on the dev server.
     * In production: looks up the hashed filename in manifest.json.
     *
     * @param  string $path  Asset path relative to the Vite root
     * @return string
     */
    public static function asset(string $path): string
    {
        if (self::isDevMode()) {
            return self::$devUrl . '/' . ltrim($path, '/');
        }

        $manifest = self::loadManifest();
        if (isset($manifest[$path]['file'])) {
            return self::$publicPath . '/' . $manifest[$path]['file'];
        }

        // Fallback: return as-is under publicPath
        return self::$publicPath . '/' . ltrim($path, '/');
    }

    /**
     * Return the React Fast Refresh preamble (dev mode only).
     *
     * Must appear BEFORE any other Vite tags when using @vitejs/plugin-react.
     * Is a no-op in production (returns empty string).
     *
     * @return string
     */
    public static function reactRefresh(): string
    {
        if (!self::isDevMode()) {
            return '';
        }

        $devUrl = htmlspecialchars(self::$devUrl, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<script type="module">
  import RefreshRuntime from '{$devUrl}/@react-refresh';
  RefreshRuntime.injectIntoGlobalHook(window);
  window.\$RefreshReg\$ = () => {};
  window.\$RefreshSig\$ = () => (type) => type;
  window.__vite_plugin_react_preamble_installed__ = true;
</script>
HTML;
    }

    // -------------------------------------------------------------------------
    // Internal helpers
    // -------------------------------------------------------------------------

    private static function isDevMode(): bool
    {
        if (self::$devMode !== null) {
            return self::$devMode;
        }
        // APP_MODE holds the mode value ('dev'), not the constant's name.
        return \Taphra\Framework::mode() === \Taphra\Framework::DEVELOPMENT;
    }

    /**
     * Tags for dev mode: the Vite client script (hot reload) and the entry module,
     * both loaded from the dev server.
     */
    private static function devTags(string $entry): string
    {
        $devUrl = htmlspecialchars(self::$devUrl, ENT_QUOTES, 'UTF-8');
        $src    = htmlspecialchars(self::$devUrl . '/' . ltrim($entry, '/'), ENT_QUOTES, 'UTF-8');

        return "<script type=\"module\" src=\"{$devUrl}/@vite/client\"></script>\n"
             . "<script type=\"module\" src=\"{$src}\"></script>\n";
    }

    /**
     * Tags for a built entry, read from manifest.json: a stylesheet link for each
     * CSS file of the entry and of the chunks it imports, then its module script.
     * An entry missing from the manifest gives an HTML comment instead of tags.
     */
    private static function prodTags(string $entry): string
    {
        $manifest = self::loadManifest();

        if (!isset($manifest[$entry])) {
            return '<!-- Vite: entry "' . htmlspecialchars($entry, ENT_QUOTES, 'UTF-8')
                 . '" not found in manifest.json -->' . "\n";
        }

        $info = $manifest[$entry];
        $html = '';

        // CSS from direct imports
        if (!empty($info['css'])) {
            foreach ($info['css'] as $cssFile) {
                $url  = htmlspecialchars(self::$publicPath . '/' . $cssFile, ENT_QUOTES, 'UTF-8');
                $html .= "<link rel=\"stylesheet\" href=\"{$url}\">\n";
            }
        }

        // CSS pulled in by chunk imports
        if (!empty($info['imports'])) {
            foreach ($info['imports'] as $importKey) {
                if (!empty($manifest[$importKey]['css'])) {
                    foreach ($manifest[$importKey]['css'] as $cssFile) {
                        $url  = htmlspecialchars(self::$publicPath . '/' . $cssFile, ENT_QUOTES, 'UTF-8');
                        $html .= "<link rel=\"stylesheet\" href=\"{$url}\">\n";
                    }
                }
            }
        }

        // Main JS module
        $jsUrl = htmlspecialchars(self::$publicPath . '/' . $info['file'], ENT_QUOTES, 'UTF-8');
        $html .= "<script type=\"module\" src=\"{$jsUrl}\"></script>\n";

        return $html;
    }

    /**
     * Load and cache manifest.json.
     * Supports both Vite 4 (manifest.json) and Vite 5+ (.vite/manifest.json).
     *
     * @return array
     */
    private static function loadManifest(): array
    {
        if (self::$manifest !== null) {
            return self::$manifest;
        }

        $buildDir = self::$buildDir;

        // Auto-discover relative to APP_PATH when not explicitly configured
        if (!$buildDir && defined('APP_PATH')) {
            $candidates = [
                APP_PATH . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'dist',
                APP_PATH . DIRECTORY_SEPARATOR . 'Static' . DIRECTORY_SEPARATOR . 'dist',
            ];
            foreach ($candidates as $dir) {
                if (is_dir($dir)) {
                    $buildDir = realpath($dir);
                    break;
                }
            }
        }

        if (!$buildDir) {
            self::$manifest = [];
            return [];
        }

        // Vite 5+ stores the manifest inside a .vite/ sub-directory
        $manifestPaths = [
            $buildDir . DIRECTORY_SEPARATOR . '.vite'     . DIRECTORY_SEPARATOR . 'manifest.json',
            $buildDir . DIRECTORY_SEPARATOR . 'manifest.json',
        ];

        foreach ($manifestPaths as $path) {
            if (file_exists($path)) {
                $json = file_get_contents($path);
                self::$manifest = $json ? (json_decode($json, true) ?: []) : [];
                return self::$manifest;
            }
        }

        self::$manifest = [];
        return [];
    }
}
