<?php
namespace Taphra;

use Taphra\Cache\Cache;
use Taphra\Cache\CacheRules;

/*
MIT License (http://www.opensource.org/licenses/mit-license.php)
*/

/**
 * Loads, caches, and provides dot-notation access to YAML config files.
 *
 * Each config file (`app/Config/<file>.yml`) maps to a `<File>ConfigManager`
 * subclass that is generated in memory automatically. The `Config` facade
 * delegates to instances of this class.
 *
 * ## Lookup chain (fastest to slowest)
 *
 *   1. **TPHR_OPTIMIZED frozen config** — `$GLOBALS['__tphr_frozen']['configs'][$file]`
 *      Built by `php taphra optimize`; zero stat() calls.
 *   2. **PHP-array opcache file** — `APP_TMP_PATH/config_cache/<file>_<mode>.php`
 *      Used only while the YAML file has the mtime and size it was built
 *      from, so any edit invalidates it.
 *   3. **App cache** — the same data in the configured cache backend, keyed
 *      by the file's mtime and size; production/staging only; 24-hour TTL.
 *   4. **Live YAML parse** — `yaml_parse()` or Symfony YAML as fallback.
 *
 * ## Usage
 *
 *   // Prefer the Config facade:
 *   Config::get('app.email.host', 'localhost');
 *   Config::set('app.debug', true);
 *
 *   // Or directly on the manager:
 *   $cm = AppConfigManager::getInstance();
 *   $cm->get('email.host');
 */
class ConfigManager
{
    /** @var object|false  Cache driver (legacy FileCacher path). */
    protected $cacher = false;

    /** @var bool  Whether this instance was loaded from cache. */
    protected $cached = false;

    /** @var array|false  Flattened dot-notation config map. */
    protected $configMap = false;

    /** @var array|false  Raw (nested) YAML data, keyed by file name. */
    protected array $rawMap = [];

    /** @var string  Config file base name (e.g. 'app', 'databases'). */
    protected $configFile = '';

    /** @var array<string, static>  Per-class singleton instances. */
    static protected $instance = [];

    /**
     * Return (or create) the singleton for this config manager class.
     *
     * @param  bool $nocache  When true, skip all caches and re-parse from YAML.
     * @return static
     */
    public static function getInstance(bool $nocache = false): self
    {
        $class = get_called_class();
        if (!isset(self::$instance[$class])) {
            self::$instance[$class] = new $class($nocache);
        }
        return self::$instance[$class];
    }

    /**
     * Return (or create) a plain manager for a config file that has no
     * `<File>ConfigManager` class of its own.
     *
     * This is what lets a fresh app read any `app/Config/<file>.yml` (ai.yml,
     * cache.yml, routes.yml ...) without writing a class per file. A missing
     * file gives an empty config, so every key returns its default.
     *
     * @param  string $file     Config file base name, e.g. 'ai' for ai.yml.
     * @param  bool   $nocache  When true, skip all caches and re-parse from YAML.
     * @return self
     */
    public static function forFile(string $file, bool $nocache = false): self
    {
        $file = strtolower($file);
        $key  = self::class . '@' . $file;
        if (!isset(self::$instance[$key])) {
            self::$instance[$key] = new self($nocache, $file);
        }
        return self::$instance[$key];
    }

    /**
     * The whole config of this file, as a nested array.
     *
     * For a file split into environment sections (`all`, `dev`, `stg`, `prod`)
     * this is the `all` section merged with the section of the current mode,
     * the same view `get()` gives. A file without sections (like ai.yml) is
     * returned as written.
     *
     * @return array<string, mixed>
     */
    public function all(): array
    {
        $raw = $this->rawMap[$this->configFile] ?? [];
        if (!is_array($raw)) {
            return [];
        }
        if (!self::hasEnvSections($raw)) {
            return $raw;
        }
        $mode = \Taphra\Framework::mode();
        return array_merge(
            isset($raw['all']) && is_array($raw['all']) ? $raw['all'] : [],
            isset($raw[$mode]) && is_array($raw[$mode]) ? $raw[$mode] : []
        );
    }

    /**
     * True when a parsed config file is split into environment sections.
     *
     * @param array<mixed> $raw
     */
    private static function hasEnvSections(array $raw): bool
    {
        foreach (['all', 'dev', 'stg', 'prod', \Taphra\Framework::mode()] as $section) {
            if (array_key_exists($section, $raw)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Load the config file and populate `$configMap` / `$rawMap`.
     *
     * Consults the lookup chain described in the class docblock. The constructor
     * is protected; use `getInstance()` or `Config::get()`.
     *
     * @param bool        $nocache  Skip all cache tiers when true.
     * @param string|null $file     Config file base name. When null it is derived
     *                              from the class name (AiConfigManager reads ai.yml).
     */
    protected function __construct(bool $nocache = false, ?string $file = null)
    {
        if ($file === null) {
            // Derive the config file base name from the short class name
            // (e.g. AppConfigManager → 'app', App\Config\DatabasesConfigManager → 'databases').
            $className = get_called_class();
            $pos       = strrpos($className, '\\');
            $shortName = $pos !== false ? substr($className, $pos + 1) : $className;
            $file      = str_replace('configmanager', '', strtolower($shortName));
        }

        $this->configFile = $file;

        $fullPath = APP_PATH . SEP . 'Config' . SEP . "$file.yml";

        $mode = \Taphra\Framework::mode();

        // ── 1. TPHR_OPTIMIZED frozen config (fastest) ───────────────────────────
        if (!$nocache && defined('TPHR_OPTIMIZED')
            && isset($GLOBALS['__tphr_frozen']['configs'][$file])
        ) {
            $d = $GLOBALS['__tphr_frozen']['configs'][$file];
            $this->configMap     = $d['configMap'];
            $this->rawMap[$file] = $d['rawMap'];
            return;
        }

        // Fingerprint of the YAML file (mtime and size, one stat call). Every
        // cached copy below records the fingerprint it was built from and is
        // used only while the file still has it, so an edit is picked up at
        // once, even one that leaves an older mtime (a deploy that preserves
        // file times). Taken before the parse: a file edited during the parse
        // is stored with the old fingerprint and parsed again next time.
        $stamp = self::sourceStamp($fullPath);

        // ── 2. PHP-array opcache file (fingerprint-validated, all modes) ──────
        // Parsed YAML is written as a `return [...]` PHP file. OPcache holds it
        // in memory after the first request.
        $phpCache = null;
        if (!$nocache && defined('APP_TMP_PATH')) {
            $phpCache = APP_TMP_PATH . SEP . 'config_cache' . SEP . $file . '_' . $mode . '.php';
            $cached   = is_file($phpCache) ? @include $phpCache : null;
            if (is_array($cached) && ($cached['source'] ?? null) === $stamp
                && isset($cached['configMap'], $cached['rawMap'])) {
                $this->configMap     = $cached['configMap'];
                $this->rawMap[$file] = $cached['rawMap'];
                return;
            }
        }

        // ── 3. App cache (production/staging only) ────────────────────────────
        // For a read-only tmp folder. The key carries the fingerprint, so an
        // entry of an older version of the file is never read again.
        $nocacheLegacy = !$nocache ? $mode === TPHR_DEVELOPMENT : $nocache;

        if (!$nocacheLegacy) {
            $cache     = Cache::getInstance('', true);
            $cacheHash = self::appCacheKey($cache, $mode, $file, $stamp);
            $found     = false;
            $cachedVersion = $cache->getCachedObject($cacheHash, $found);
            if ($found && is_array($cachedVersion) && isset($cachedVersion['configMap'], $cachedVersion['rawMap'])) {
                $this->configMap     = $cachedVersion['configMap'];
                $this->rawMap[$file] = $cachedVersion['rawMap'];
                // Populate the PHP-array cache from the app cache hit.
                if ($phpCache !== null) {
                    $this->writePhpCache($phpCache, $this->configMap, $this->rawMap[$file], $stamp);
                }
                return;
            }
        }

        // ── 4. Live YAML parse ────────────────────────────────────────────────
        // A config file is optional: without it every key returns its default.
        if ($file === '' || !is_file($fullPath)) {
            $this->configMap     = [];
            $this->rawMap[$file] = [];
            return;
        }

        if (function_exists('yaml_parse')) {
            $fh      = fopen($fullPath, 'r');
            $yaml    = fread($fh, filesize($fullPath));
            fclose($fh);
            $rawData = yaml_parse($yaml);
        } else {
            $rawData = \Symfony\Component\Yaml\Yaml::parseFile($fullPath);
        }

        // Merge the 'all' section with the current-mode section.
        $rawMap          = array_merge(
            isset($rawData['all'])   && is_array($rawData['all'])   ? $rawData['all']   : [],
            isset($rawData[$mode])   && is_array($rawData[$mode])   ? $rawData[$mode]   : []
        );
        $initKey         = $file;
        $this->configMap = $this->convertToMap($rawMap, $initKey);

        if ($file === 'App') {
            $this->configMap['mode']     = $mode;
            $this->configMap['app_name'] = $rawMap['app_name'];
        }

        $this->rawMap[$file] = $rawData;

        $this->onConfigLoad();

        // Write PHP-array cache (atomic write, works in all modes).
        if ($phpCache !== null) {
            $this->writePhpCache($phpCache, $this->configMap, $this->rawMap[$file], $stamp);
        }

        // Store in the app cache (production/staging).
        if (!$nocacheLegacy) {
            $toCache = [
                'configMap' => $this->configMap,
                'rawMap'    => $this->rawMap[$file],
            ];
            $cacheRules = new CacheRules([], 86400);
            $cache->cacheObject($cacheHash, $toCache, $cacheRules);
        }
    }

    /**
     * Fingerprint of a config file: "<mtime>-<size>", or "none" when the file
     * does not exist. Cached config records the fingerprint it was built from.
     */
    public static function sourceStamp(string $path): string
    {
        $stat = @stat($path);
        return $stat === false ? 'none' : $stat['mtime'] . '-' . $stat['size'];
    }

    /**
     * Delete the cached copies of every config file: the per-file PHP cache in
     * tmp/config_cache and the entries in the app cache. The next request
     * parses the YAML again. Run by optimize:clear and cache:clear; the frozen
     * file written by `optimize` is removed by optimize:clear itself.
     *
     * @return int  how many cache files and entries were removed
     */
    public static function clearCache(): int
    {
        $count = 0;
        if (defined('APP_TMP_PATH')) {
            foreach (glob(APP_TMP_PATH . SEP . 'config_cache' . SEP . '*.php') ?: [] as $cacheFile) {
                if (@unlink($cacheFile)) {
                    $count++;
                }
            }
        }
        if (!defined('APP_PATH')) {
            return $count;
        }
        try {
            $cache = Cache::getInstance('', true);
        } catch (\Throwable $e) {
            return $count; // no app cache reachable: nothing more to clear
        }
        if ($cache === null) {
            return $count;
        }
        foreach (glob(APP_PATH . SEP . 'Config' . SEP . '*.yml') ?: [] as $yaml) {
            $file  = strtolower(basename($yaml, '.yml'));
            $stamp = self::sourceStamp($yaml);
            foreach ([Framework::DEVELOPMENT, Framework::STAGING, Framework::PRODUCTION] as $mode) {
                $key   = self::appCacheKey($cache, $mode, $file, $stamp);
                $found = false;
                try {
                    $cache->getCachedObject($key, $found);
                    if ($found && $cache->delete($key)) {
                        $count++;
                    }
                } catch (\Throwable $e) {
                    // an entry that cannot be read or deleted is left to expire
                }
            }
        }
        return $count;
    }

    /** Key of a config file's entry in the app cache (tier 3). */
    private static function appCacheKey(Cache $cache, string $mode, string $file, string $stamp): string
    {
        return $cache->getObjectHash("taphra_config_{$mode}_{$file}.yml@{$stamp}", 'ConfigManager');
    }

    /**
     * Atomically write config data as a PHP-returnable array file.
     *
     * Written to a `.tmp` file first and then renamed to avoid partial reads
     * by concurrent requests.
     *
     * @param string $path       Target cache file path.
     * @param array  $configMap  Flattened dot-notation map.
     * @param array  $rawMap     Raw nested YAML data.
     * @param string $source     sourceStamp() of the YAML file it was built from.
     */
    private function writePhpCache(string $path, array $configMap, array $rawMap, string $source): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (file_put_contents(
            $tmp,
            '<?php return ' . var_export(['source' => $source, 'configMap' => $configMap, 'rawMap' => $rawMap], true) . ';'
        ) !== false) {
            rename($tmp, $path);
        }
    }

    /**
     * Recursively convert a nested array into a flat dot-notation map.
     *
     * For example `['email' => ['host' => 'localhost']]` with `$key = 'app'`
     * produces `['app.email.host' => 'localhost']`.
     *
     * @param  array  $array  Input array (may be nested).
     * @param  string $key    Accumulated key prefix (passed by reference).
     * @return array          Flat map.
     */
    private function convertToMap(array $array, string &$key): array
    {
        if (empty($array)) {
            return [];
        }
        $initKey = $key;
        $result  = [];
        foreach ($array as $k => $val) {
            $key = $initKey ? "$initKey.$k" : $k;
            if (is_array($val)) {
                $data   = $this->convertToMap($val, $key);
                $result = array_merge($result, $data);
            } else {
                $result[$key] = $val;
            }
        }
        return $result;
    }

    /**
     * Return the flattened dot-notation config map.
     *
     * @return array<string, mixed>
     */
    public function getMap(): array
    {
        return $this->configMap;
    }

    /**
     * Return the raw (nested) YAML data, keyed by file base name.
     *
     * @return array
     */
    public function getRawMap(): array
    {
        return $this->rawMap;
    }

    /**
     * Resolve or generate the ConfigManager subclass for a given config file name.
     *
     * If the app ships a hand-written class file
     * (`app/Config/<Name>ConfigManager.class.php`), it is required and its
     * `onConfigLoad()` hook runs normally.
     *
     * If no file exists a stub class is defined in memory via `eval()` — no
     * files are written, so this works on read-only container filesystems.
     *
     * @param  string $fileName  Config file base name (e.g. 'databases', 'app').
     * @return string            Fully-qualified class name (e.g. 'DatabasesConfigManager').
     */
    public static function checkClass(string $fileName): string
    {
        $comps     = explode('_', $fileName);
        $className = '';
        foreach ($comps as $c) {
            $className .= ucfirst($c);
        }
        $className .= 'ConfigManager';

        if (!class_exists($className, false)) {
            $filePath = APP_PATH . SEP . 'Config' . SEP . "$className.class.php";
            if (file_exists($filePath)) {
                require_once $filePath;
            } else {
                // Generate the stub in memory — no disk I/O, safe on read-only filesystems.
                eval("class $className extends \\Taphra\\ConfigManager { public function onConfigLoad() {} }");
            }
        }

        return $className;
    }

    /**
     * Look up a config value by dot-notation key.
     *
     * Tries the flat configMap first (O(1)), then traverses the raw nested
     * map for sub-tree lookups that return arrays.
     *
     * @param  string $entry    Dot-notation key, e.g. 'email.smtp.host'.
     * @param  mixed  $default  Returned when the key is absent.
     * @return mixed
     */
    public function get(string $entry, mixed $default = null): mixed
    {
        if ($this->configFile !== '') {
            $entry = "{$this->configFile}.$entry";
        }

        if (isset($this->configMap[$entry])) {
            return $this->configMap[$entry];
        }

        // Traverse the raw map for keys that correspond to sub-arrays.
        $entryKeys = explode('.', $entry);
        $v         = null;
        foreach ($entryKeys as $ent) {
            if (!$v) {
                if (isset($this->rawMap[$ent])) {
                    $v = $this->rawMap[$ent];
                } else {
                    $v = null;
                    break;
                }
            } else {
                if (isset($v[$ent])) {
                    $v = $v[$ent];
                } else {
                    $v = null;
                    break;
                }
            }
        }

        // If the raw map traversal failed because the file uses environment
        // sections (e.g. Config::get("app.email") where email sits under all:),
        // look the key up in the merged all + mode view. This keeps nested
        // arrays nested: app.email gives ['smtp' => ['host' => ...]], not
        // flattened 'smtp.host' keys.
        if ($v === null && $this->configFile !== '' && count($entryKeys) > 1) {
            $node  = $this->all();
            $found = true;
            foreach (array_slice($entryKeys, 1) as $ent) {
                if (is_array($node) && array_key_exists($ent, $node)) {
                    $node = $node[$ent];
                } else {
                    $found = false;
                    break;
                }
            }
            if ($found && $node !== null) {
                $v = $node;
            }
        }

        // Last resort: rebuild the sub-array from the flat configMap. Any key in
        // configMap that starts with "$entry." belongs to this sub-tree (this
        // also covers values added at run time with set()).
        if ($v === null && is_array($this->configMap)) {
            $prefix = $entry . '.';
            $prefixLen = strlen($prefix);
            $sub = [];
            foreach ($this->configMap as $k => $val) {
                if (strncmp($k, $prefix, $prefixLen) === 0) {
                    $sub[substr($k, $prefixLen)] = $val;
                }
            }
            if (!empty($sub)) {
                return $sub;
            }
        }

        return $v === null ? ($default === null ? null : $default) : $v;
    }

    /**
     * Set a config value in memory (does not persist to disk or cache).
     *
     * Updates both the flat configMap and the nested rawMap so that subsequent
     * `get()` calls for either the leaf key or any ancestor return the new value.
     *
     * @param string $entry  Dot-notation key.
     * @param mixed  $value  New value.
     */
    public function set(string $entry, mixed $value): void
    {
        if ($this->configFile) {
            $entry = "{$this->configFile}.$entry";
        }

        // A new value replaces what was below it: drop stale flat keys.
        $prefix = $entry . '.';
        foreach (array_keys((array) $this->configMap) as $key) {
            if (strncmp((string) $key, $prefix, strlen($prefix)) === 0) {
                unset($this->configMap[$key]);
            }
        }
        $this->configMap[$entry] = $value;
        // An ancestor stored whole (an earlier set('app.logging', [...])) gets
        // the new value inside it.
        $parts = explode('.', $entry);
        for ($i = count($parts) - 1; $i >= 1; $i--) {
            $ancestor = implode('.', array_slice($parts, 0, $i));
            if (isset($this->configMap[$ancestor]) && is_array($this->configMap[$ancestor])) {
                $node = &$this->configMap[$ancestor];
                foreach (array_slice($parts, $i, -1) as $p) {
                    if (!isset($node[$p]) || !is_array($node[$p])) {
                        $node[$p] = [];
                    }
                    $node = &$node[$p];
                }
                $node[end($parts)] = $value;
                unset($node);
            }
        }

        // Also propagate into rawMap so sub-tree lookups stay consistent. In a
        // file split into environment sections (all:, dev:, prod:) the value
        // goes into the section that supplies that top-level key for this mode,
        // next to its YAML siblings; written beside the sections it would hide
        // them (get('app.session') returning only the key just set).
        $raw  = explode('.', $entry);
        $file = array_shift($raw);
        $tmp  = &$this->rawMap;
        if (!isset($tmp[$file]) || !is_array($tmp[$file])) {
            $tmp[$file] = [];
        }
        $tmp = &$tmp[$file];
        if ($this->configFile !== '' && $file === $this->configFile && $raw !== [] && self::hasEnvSections($tmp)) {
            $mode    = \Taphra\Framework::mode();
            $section = isset($tmp[$mode]) && is_array($tmp[$mode]) && array_key_exists($raw[0], $tmp[$mode]) ? $mode : 'all';
            if (!isset($tmp[$section]) || !is_array($tmp[$section])) {
                $tmp[$section] = [];
            }
            $tmp = &$tmp[$section];
        }
        foreach ($raw as $r) {
            if (!isset($tmp[$r]) || !is_array($tmp[$r])) {
                $tmp[$r] = [];
            }
            $tmp = &$tmp[$r];
        }
        $tmp = $value;
    }

    /**
     * Hook called after the config file is loaded from disk.
     *
     * Only fires on a cache miss. Override in a subclass
     * (e.g. `DatabasesConfigManager`) to run post-load logic such as
     * registering database connections.
     */
    public function onConfigLoad() {}
}
