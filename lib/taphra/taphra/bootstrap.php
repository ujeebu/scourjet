<?php
/**
 * Taphra bootstrap.
 *
 * Loaded once per process (or once per request in FrankenPHP worker mode).
 * Responsibilities:
 *   1. Frozen production cache — load tphr_frozen.php when optimize has been run
 *   2. APP_NAMESPACE derivation
 *   3. Composer PSR-4 autoloader
 *   4. Deferred package wiring (PackageWiring)
 *   5. Legacy compatibility layer (TaphraTimer, wa_* helpers, error handlers)
 */

// ── 1. Frozen production bootstrap ───────────────────────────────────────────
// `php taphra optimize` writes tphr_frozen.php — a single PHP file containing
// all config maps and pre-compiled route tables. Loading it replaces per-file
// mtime checks and Router::compileMap() with a single require and zero stat()
// calls. Falls back gracefully to the normal path when absent.
if (defined('APP_TMP_PATH') && !defined('TPHR_OPTIMIZED')) {
    $__tphr_frozen_file = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'tphr_frozen.php';
    if (file_exists($__tphr_frozen_file)) {
        $__tphr_frozen = require $__tphr_frozen_file;
        if (is_array($__tphr_frozen)) {
            $GLOBALS['__tphr_frozen'] = $__tphr_frozen;
            define('TPHR_OPTIMIZED', true);
        }
        unset($__tphr_frozen);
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

// ── 3. Composer PSR-4 autoloader ─────────────────────────────────────────────
// Two cases:
//   a) Standalone dev (monorepo root): TPHR_PATH is NOT inside a vendor/ tree.
//      Load TPHR_PATH/../vendor/autoload.php — the monorepo's own autoloader.
//   b) Installed as a Composer package: TPHR_PATH is inside the host app's
//      vendor/taphra/taphra/taphra/. Load the host app's vendor/autoload.php
//      (ROOT_PATH/vendor/autoload.php) so all Taphra\ classes are available.
//      We must NOT load the nested copy (TPHR_PATH/../vendor/autoload.php)
//      because it may contain stale autoload_files referencing moved files.
$__tphr_tphr = str_replace('\\', '/', TPHR_PATH);
if (strpos($__tphr_tphr, '/vendor/taphra/') !== false) {
    // Installed as package — load the host app's autoloader
    if (defined('ROOT_PATH') && file_exists(ROOT_PATH . SEP . 'vendor' . SEP . 'autoload.php')) {
        require_once ROOT_PATH . SEP . 'vendor' . SEP . 'autoload.php';
    }
} else {
    // Standalone dev — load our own autoloader
    $__tphr_vendor = TPHR_PATH . SEP . '..' . SEP . 'vendor' . SEP . 'autoload.php';
    if (file_exists($__tphr_vendor)) {
        require_once $__tphr_vendor;
    }
    unset($__tphr_vendor);
}
unset($__tphr_tphr);

// ── 4. Deferred package wiring ────────────────────────────────────────────────
// PackageWiring::register() stores a method + args tuple — it does NOT load
// the target class. Each package class calls PackageWiring::applyTo(self::class)
// once at its first-use entry point, which replays the stored calls and discards
// them. Net effect: none of the optional package classes are loaded until the
// application actually uses them.

// Resolve package presence flags from the frozen manifest (zero stat() calls)
// or fall back to file_exists() on the first request.
if (defined('TPHR_OPTIMIZED') && isset($GLOBALS['__tphr_frozen']['packages'])) {
    $__wa_pkg = $GLOBALS['__tphr_frozen']['packages'];
} else {
    $__wa_pkg = [
        'validator' => file_exists(__DIR__ . '/../packages/validator/src/Validator.php'),
        'ai'        => file_exists(__DIR__ . '/../packages/ai/src/AiConfig.php'),
        'l10n'      => file_exists(__DIR__ . '/../packages/l10n/src/L10n.php'),
    ];
}

if ($__wa_pkg['validator'] ?? false) {
    \Taphra\PackageWiring::register(
        \Taphra\Validator::class,
        'setDatabaseResolver',
        static function (string $connection) {
            return \Taphra\DatabaseConnection::load($connection);
        }
    );
}

if ($__wa_pkg['ai'] ?? false) {
    \Taphra\PackageWiring::register(
        \Taphra\Ai\AiConfig::class,
        'setConfigResolver',
        static function () {
            try { return \Taphra\Config::get('ai') ?? []; } catch (\Throwable $e) { return []; }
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
        $cache->cacheObject(
            $cache->getObjectHash($key, 'DataStore_Definition'),
            $val,
            new \Taphra\Cache\CacheRules([], \Taphra\Config::get('settings.datastores.dd_default_cache_ttl'))
        );
    }
);
\Taphra\PackageWiring::register(
    \Taphra\DataStore::class,
    'setResultCacheDriver',
    static fn(array $cb, array $args, mixed $rules): mixed =>
        \Taphra\Cache\Cache::getInstance()->getCachedFunctionOutput($cb, $args, $rules)
);

if ($__wa_pkg['l10n'] ?? false) {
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
            if (function_exists('wa_log')) { wa_log($message); }
        }
    );
}

unset($__wa_pkg);

// ── 5. Legacy compatibility layer ─────────────────────────────────────────────
// TaphraTimer, Taphra singleton, wa_* logging helpers, and getMode() — global
// utilities still used across the framework. Defined in helpers.php to keep
// bootstrap.php focused on wiring rather than declarations.
require_once __DIR__ . '/helpers.php';
