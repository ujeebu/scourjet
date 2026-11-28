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
 *      Mtime-checked against the YAML source; automatically invalidated when
 *      the YAML file is touched.
 *   3. **Legacy FileCacher** — JSON-serialized array in the configured cache
 *      backend; production/staging only; 24-hour TTL.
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
     * Load the config file and populate `$configMap` / `$rawMap`.
     *
     * Consults the lookup chain described in the class docblock. The constructor
     * is protected; use `getInstance()` or `Config::get()`.
     *
     * @param bool $nocache  Skip all cache tiers when true.
     */
    protected function __construct(bool $nocache = false)
    {
        $className = get_called_class();

        // Derive the config file base name from the short class name
        // (e.g. AppConfigManager → 'app', App\Config\DatabasesConfigManager → 'databases').
        $pos       = strrpos($className, '\\');
        $shortName = $pos !== false ? substr($className, $pos + 1) : $className;
        $file      = str_replace('configmanager', '', strtolower($shortName));

        $this->configFile = $file;

        $fullPath = APP_PATH . SEP . 'Config' . SEP . "$file.yml";

        $mode = getMode();

        // ── 1. TPHR_OPTIMIZED frozen config (fastest) ───────────────────────────
        if (!$nocache && defined('TPHR_OPTIMIZED')
            && isset($GLOBALS['__tphr_frozen']['configs'][$file])
        ) {
            $d = $GLOBALS['__tphr_frozen']['configs'][$file];
            $this->configMap     = $d['configMap'];
            $this->rawMap[$file] = $d['rawMap'];
            return;
        }

        // ── 2. PHP-array opcache file (mtime-validated, all modes) ────────────
        // Parsed YAML is written as a `return [...]` PHP file. OPcache holds it
        // in memory after the first request. A YAML change auto-invalidates via
        // mtime — no manual cache flush needed.
        $phpCache = null;
        if (!$nocache && defined('APP_TMP_PATH')) {
            $phpCache = APP_TMP_PATH . SEP . 'config_cache' . SEP . $file . '_' . $mode . '.php';
            if (
                file_exists($phpCache) &&
                (!is_file($fullPath) || filemtime($phpCache) >= filemtime($fullPath))
            ) {
                $cached = require $phpCache;
                if (is_array($cached)) {
                    $this->configMap     = $cached['configMap'];
                    $this->rawMap[$file] = $cached['rawMap'];
                    return;
                }
            }
        }

        // ── 3. Legacy FileCacher (production/staging only) ────────────────────
        $nocacheLegacy = !$nocache ? $mode === TPHR_DEVELOPMENT : $nocache;

        if (!$nocacheLegacy) {
            $cache     = Cache::getInstance(false, true);
            $cacheHash = $cache->getObjectHash("taphra_config_{$mode}_{$file}.yml", 'ConfigManager');
            $found     = false;
            $cachedVersion = $cache->getCachedObject($cacheHash, $found);
            if ($found) {
                $this->configMap     = $cachedVersion['configMap'];
                $this->rawMap[$file] = $cachedVersion['rawMap'];
                // Populate the PHP-array cache from the legacy cache hit.
                if ($phpCache !== null) {
                    $this->writePhpCache($phpCache, $this->configMap, $this->rawMap[$file]);
                }
                return;
            }
        }

        // ── 4. Live YAML parse ────────────────────────────────────────────────
        if (!is_file($fullPath)) {
            if (empty($file)) {
                return;
            }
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
            $this->writePhpCache($phpCache, $this->configMap, $this->rawMap[$file]);
        }

        // Store in legacy FileCacher (production/staging).
        // TODO: emit a cache-invalidation event (e.g. Event::emit('config.loaded', $file))
        // so that other parts of the app can react when config is refreshed from disk.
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
     * Atomically write config data as a PHP-returnable array file.
     *
     * Written to a `.tmp` file first and then renamed to avoid partial reads
     * by concurrent requests.
     *
     * @param string $path       Target cache file path.
     * @param array  $configMap  Flattened dot-notation map.
     * @param array  $rawMap     Raw nested YAML data.
     */
    private function writePhpCache(string $path, array $configMap, array $rawMap): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }
        $tmp = $path . '.tmp.' . getmypid();
        if (file_put_contents(
            $tmp,
            '<?php return ' . var_export(['configMap' => $configMap, 'rawMap' => $rawMap], true) . ';'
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

        // If the raw map traversal failed (e.g. databases.yml uses dev/prod nesting but
        // Config::get("databases.app_master") is looking for a merged sub-tree), fall back
        // to reconstructing the sub-array from the flat configMap. Any key in configMap that
        // starts with "$entry." belongs to this sub-tree.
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

        $this->configMap[$entry] = $value;

        // Also propagate into rawMap so sub-tree lookups stay consistent.
        $raw = explode('.', $entry);
        $tmp = &$this->rawMap;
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
