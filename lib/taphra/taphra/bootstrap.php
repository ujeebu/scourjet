<?php
/**
 * Taphra bootstrap.
 *
 * Loaded once per process (or once per request in FrankenPHP worker mode).
 * Responsibilities:
 *   1. Frozen production cache — load tphr_frozen.php when optimize has been run
 *   2. APP_NAMESPACE derivation
 *   3. Composer autoloader (unless the entry script loaded it already), then .env
 *   4. Deferred package wiring (PackageWiring)
 *   5. Legacy compatibility layer (TaphraTimer, tphr_* helpers, error handlers)
 */

// ── 1. Frozen production bootstrap ───────────────────────────────────────────
// `php taphra optimize` writes tphr_frozen.php — a single PHP file containing
// all config maps and pre-compiled route tables. Loading it replaces per-file
// mtime checks and Router::compileMap() with a single require and zero stat()
// calls. Falls back gracefully to the normal path when absent.
if (defined('APP_TMP_PATH') && !defined('TPHR_OPTIMIZED')) {
    $__tphr_frozen_file = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'tphr_frozen.php';
    if (file_exists($__tphr_frozen_file)) {
        // Not $__tphr_frozen itself: this file runs in the global scope, where
        // that variable IS $GLOBALS['__tphr_frozen'], and unsetting it would
        // drop the data again (TPHR_OPTIMIZED set, every fast path skipped).
        $__tphr_frozen_data = require $__tphr_frozen_file;
        if (is_array($__tphr_frozen_data)) {
            $GLOBALS['__tphr_frozen'] = $__tphr_frozen_data;
            define('TPHR_OPTIMIZED', true);
        }
        unset($__tphr_frozen_data);
    }
    unset($__tphr_frozen_file);
}

// ── 2. APP_NAMESPACE derivation ───────────────────────────────────────────────
// Auto-derives the app namespace from the app directory name (app/ → 'App').
// Apps that need a custom namespace or want to opt out define it before
// including bootstrap.php; this block is a no-op in that case.
if (!defined('APP_NAMESPACE') && defined('APP_PATH')) {
    define('APP_NAMESPACE', ucfirst(basename(APP_PATH)));
}

// ── 3. Composer autoloader ───────────────────────────────────────────────────
// Nothing to do when the entry script (the app's indexcommon.php, PHPUnit, a
// custom script) already loaded an autoloader that knows the Taphra classes.
// Otherwise the first autoload.php found wins, in this order:
//   a) The app's own: ROOT_PATH/vendor/autoload.php, or the "vendor-dir" set in
//      ROOT_PATH/composer.json (or the COMPOSER_VENDOR_DIR variable).
//   b) This file sits in an installed package: <vendor-dir>/taphra/taphra/taphra/,
//      so <vendor-dir>/autoload.php is three folders up.
//   c) A checkout of the framework repository: ../vendor/autoload.php.
// Only (c) can point at the framework's own vendor folder, and only when no
// app autoloader exists, so an app never loads a second, stale copy.
if (!class_exists(\Taphra\PackageWiring::class)) {
    (static function (): void {
        $candidates = [];
        if (defined('ROOT_PATH')) {
            $candidates[] = ROOT_PATH . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
            $vendorDir = getenv('COMPOSER_VENDOR_DIR') ?: null;
            $composerJson = ROOT_PATH . DIRECTORY_SEPARATOR . 'composer.json';
            if ($vendorDir === null && is_file($composerJson)) {
                $json      = json_decode((string) file_get_contents($composerJson), true);
                $vendorDir = is_array($json) ? ($json['config']['vendor-dir'] ?? null) : null;
            }
            if (is_string($vendorDir) && $vendorDir !== '') {
                $isAbsolute   = $vendorDir[0] === '/' || $vendorDir[0] === '\\' || preg_match('~^[A-Za-z]:[\\\\/]~', $vendorDir) === 1;
                $candidates[] = ($isAbsolute ? $vendorDir : ROOT_PATH . DIRECTORY_SEPARATOR . $vendorDir)
                    . DIRECTORY_SEPARATOR . 'autoload.php';
            }
        }
        // (b) only counts when three folders up really is a Composer vendor folder.
        $installedVendor = dirname(__DIR__, 3);
        if (is_file($installedVendor . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR . 'autoload_real.php')) {
            $candidates[] = $installedVendor . DIRECTORY_SEPARATOR . 'autoload.php';
        }
        $candidates[] = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

        foreach ($candidates as $autoload) {
            if (is_file($autoload)) {
                require_once $autoload;
                return;
            }
        }
    })();
}

// ── 3b. The app's .env file ───────────────────────────────────────────────────
// ROOT_PATH/.env (written by composer create-project with APP_SECRET_KEY)
// fills in environment variables the server did not set; a real environment
// variable always wins. It is read before the app's bootstrap.php, so APP_ENV
// in .env selects the mode. Config::get('app.key') falls back to APP_SECRET_KEY.
if (defined('ROOT_PATH')) {
    \Taphra\Env::load(ROOT_PATH . DIRECTORY_SEPARATOR . '.env');
}

// ── 4. Deferred package wiring ────────────────────────────────────────────────
// PackageWiring::register() stores a method + args tuple — it does NOT load
// the target class. Each package class calls PackageWiring::applyTo(self::class)
// once at its first-use entry point, which replays the stored calls and discards
// them. Net effect: none of the optional package classes are loaded until the
// application actually uses them.

// Resolve package presence flags from the frozen manifest (zero stat() calls)
// or ask the autoloader on the first request.
if (defined('TPHR_OPTIMIZED') && isset($GLOBALS['__tphr_frozen']['packages'])) {
    $__tphr_pkg = $GLOBALS['__tphr_frozen']['packages'];
} else {
    // Asks the autoloader whether each package is installed, without loading
    // its classes, so this works with any vendor folder or install layout.
    $__tphr_pkg = \Taphra\PackageWiring::detectPackages();
}

if ($__tphr_pkg['validator'] ?? false) {
    \Taphra\PackageWiring::register(
        \Taphra\Validator::class,
        'setDatabaseResolver',
        static function (string $connection) {
            return \Taphra\DatabaseConnection::load($connection);
        }
    );
}

if ($__tphr_pkg['ai'] ?? false) {
    \Taphra\PackageWiring::register(
        \Taphra\Ai\AiConfig::class,
        'setConfigResolver',
        static function () {
            // The whole of app/Config/ai.yml; no AiConfigManager class is needed.
            try {
                $ai = \Taphra\Config::get('ai', []);
                return is_array($ai) ? $ai : [];
            } catch (\Throwable $e) {
                return [];
            }
        }
    );
    \Taphra\PackageWiring::register(
        \Taphra\Ai\Conversation::class,
        'registerBackend',
        'session',
        static function () { return new \Taphra\Ai\SessionConversationStore(); }
    );
    \Taphra\PackageWiring::register(
        \Taphra\Ai\Conversation::class,
        'registerBackend',
        'cache',
        static function () { return new \Taphra\Ai\CacheConversationStore(); }
    );
    if (defined('APP_PATH')) {
        \Taphra\PackageWiring::register(
            \Taphra\Ai\Prompt::class,
            'setPromptsPath',
            APP_PATH . DIRECTORY_SEPARATOR . 'Prompts'
        );
    }
}

// DataStore resolvers — wired unconditionally (DataStore is always in taphra/db)
\Taphra\PackageWiring::register(
    \Taphra\DataStore::class,
    'setConfigResolver',
    static fn(string $conn) => \Taphra\Config::get("databases.{$conn}")
);
\Taphra\PackageWiring::register(
    \Taphra\DataStore::class,
    'setSchemaCache',
    static function (string $key): mixed {
        $cache = \Taphra\Cache\Cache::getInstance();
        $found = false;
        $val   = $cache->getCachedObject($cache->getObjectHash($key, 'DataStore_Definition'), $found);
        return $found ? $val : false;
    },
    static function (string $key, mixed $val): void {
        $cache = \Taphra\Cache\Cache::getInstance();
        // settings.yml is optional (the skeleton has none): an hour by default.
        $ttl = \Taphra\Config::get('settings.datastores.dd_default_cache_ttl', 3600);
        $cache->cacheObject(
            $cache->getObjectHash($key, 'DataStore_Definition'),
            $val,
            new \Taphra\Cache\CacheRules([], is_numeric($ttl) ? (int) $ttl : 3600)
        );
    }
);
\Taphra\PackageWiring::register(
    \Taphra\DataStore::class,
    'setResultCacheDriver',
    static fn(array $cb, array $args, mixed $rules): mixed =>
        \Taphra\Cache\Cache::getInstance()->getCachedFunctionOutput($cb, $args, $rules)
);

if ($__tphr_pkg['l10n'] ?? false) {
    \Taphra\PackageWiring::register(
        \Taphra\L10n::class,
        'setConfigResolver',
        static function () {
            try {
                return [
                    'locale'          => (string) \Taphra\Config::get('app.locale', 'en'),
                    'fallback_locale' => (string) \Taphra\Config::get('app.fallback_locale', ''),
                ];
            } catch (\Throwable $e) {
                return [];
            }
        }
    );
    if (defined('APP_TR_PATH')) {
        \Taphra\PackageWiring::register(\Taphra\L10n::class, 'setTranslationsPath', APP_TR_PATH);
    }
    if (defined('APP_TMP_PATH')) {
        \Taphra\PackageWiring::register(
            \Taphra\L10n::class,
            'setCachePath',
            APP_TMP_PATH . DIRECTORY_SEPARATOR . 'lang_cache'
        );
    }
    \Taphra\PackageWiring::register(
        \Taphra\L10n::class,
        'setLogger',
        static function (string $message) {
            \Taphra\TaphraObject::getInstance()->log($message, \Taphra\Logger::TYPE_NOTICE);
        }
    );
}

unset($__tphr_pkg);

// ── 5. Legacy compatibility layer ─────────────────────────────────────────────
// TaphraTimer, Taphra singleton, tphr_* logging helpers, and getMode() — global
// utilities still used across the framework. Defined in helpers.php to keep
// bootstrap.php focused on wiring rather than declarations.
require_once __DIR__ . '/helpers.php';
