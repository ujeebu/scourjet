<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra optimize` writes, in APP_TMP_PATH (app/tmp/), every cache a
 * production app can use; run it on every deploy. `php taphra optimize:clear`
 * deletes them again, except preload.php. There are no config:cache or
 * route:cache commands: optimize always writes everything.
 *
 * Files written:
 *
 *  1. config.cache.php and routes.cache.php: every config YAML file and
 *     routes.yml as PHP arrays (AiConfig reads config.cache.php).
 *  2. config_cache/<name>_<mode>.php: the per-file caches ConfigManager reads
 *     on every request, checked against the YAML file times. A request writes
 *     a missing one itself; optimize writes them all up front, so the first
 *     request after a deploy parses no YAML.
 *  3. lang_cache/<locale>.php: each translation file as a PHP array.
 *  4. preload.php: loads every framework class that loads here, for
 *     opcache.preload in PHP-FPM.
 *  5. tphr_frozen.php: the config caches, the compiled routes and the package
 *     flags in one file that bootstrap.php loads on every request.
 */
#[AsCommand(name: 'optimize')]
class OptimizeCommand extends Command
{
    protected static $defaultName = 'optimize';

    /**
     * Set the command description (the command has no aliases).
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Cache config, routes, and generate opcache preload script')
            ->setAliases([]);
    }

    /**
     * Write every cache the app can use in production: the combined config and
     * route caches, the per-file config caches, the lang caches, the opcache
     * preload script and tphr_frozen.php. Returns FAILURE when the config or route
     * cache could not be made; the other steps only report problems.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $success = true;

        if (!$this->cacheConfig($output)) {
            $success = false;
        }
        if (!$this->cacheRoutes($output)) {
            $success = false;
        }
        $this->warmPerFileConfigCache($output);
        $this->compileLangFiles($output);
        $this->generatePreloadScript($output);
        $this->generateFrozenBootstrap($output);

        if ($success) {
            $output->writeln('<info>Optimization complete.</info>');
        }

        return $success ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * Write APP_TMP_PATH/config.cache.php with every YAML file of the config
     * folder, keyed by file name. Files that do not parse are skipped. Returns
     * false only when APP_CONFIG_PATH or APP_TMP_PATH is not defined.
     */
    protected function cacheConfig(OutputInterface $output): bool
    {
        if (!defined('APP_CONFIG_PATH') || !defined('APP_TMP_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH or APP_TMP_PATH not defined.</error>');
            return false;
        }

        $cacheFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config.cache.php';

        // Collect all YAML config files
        $data = [];
        foreach (glob(APP_CONFIG_PATH . DIRECTORY_SEPARATOR . '*.yml') ?: [] as $file) {
            $key = basename($file, '.yml');
            try {
                $parsed = \Symfony\Component\Yaml\Yaml::parseFile($file);
                if (is_array($parsed)) {
                    $data[$key] = $parsed;
                }
            } catch (\Throwable $e) {
                $output->writeln("<comment>  Skipped $file: " . $e->getMessage() . '</comment>');
            }
        }

        $export = '<?php return ' . var_export($data, true) . ';';
        file_put_contents($cacheFile, $export);
        $output->writeln("<info>Config cached:</info> $cacheFile (" . count($data) . ' files)');

        return true;
    }

    /**
     * Write APP_TMP_PATH/routes.cache.php with the parsed routes.yml. An app
     * without routes.yml is skipped and still returns true; returns false when the
     * paths are not defined or routes.yml does not parse.
     */
    protected function cacheRoutes(OutputInterface $output): bool
    {
        if (!defined('APP_CONFIG_PATH') || !defined('APP_TMP_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH or APP_TMP_PATH not defined.</error>');
            return false;
        }

        $routesFile = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'routes.yml';
        if (!file_exists($routesFile)) {
            $output->writeln('<comment>No routes.yml found, skipping the route cache.</comment>');
            return true;
        }

        $cacheFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'routes.cache.php';

        try {
            $routes = \Symfony\Component\Yaml\Yaml::parseFile($routesFile);
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to parse routes.yml: ' . $e->getMessage() . '</error>');
            return false;
        }

        $export = '<?php return ' . var_export($routes, true) . ';';
        file_put_contents($cacheFile, $export);
        $output->writeln("<info>Routes cached:</info> $cacheFile (" . count((array) $routes) . ' routes)');

        return true;
    }

    /**
     * Pre-populate the per-file PHP config cache used by ConfigManager.
     * These files are written lazily on first request but pre-populating them
     * ensures zero YAML parsing cost even on the very first request after deploy.
     */
    protected function warmPerFileConfigCache(OutputInterface $output): void
    {
        if (!defined('APP_CONFIG_PATH') || !defined('APP_TMP_PATH')) {
            return;
        }

        $mode = \Taphra\Framework::mode('prod');
        $dir  = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $count = 0;
        foreach (glob(APP_CONFIG_PATH . DIRECTORY_SEPARATOR . '*.yml') ?: [] as $yamlFile) {
            $file = strtolower(basename($yamlFile, '.yml'));
            try {
                $stamp   = \Taphra\ConfigManager::sourceStamp($yamlFile);
                $rawData = \Symfony\Component\Yaml\Yaml::parseFile($yamlFile);
                if (!is_array($rawData)) {
                    continue;
                }

                $rawMap = array_merge(
                    isset($rawData['all'])   && is_array($rawData['all'])   ? $rawData['all']   : [],
                    isset($rawData[$mode])   && is_array($rawData[$mode])   ? $rawData[$mode]   : []
                );

                // Build flattened configMap (mirrors ConfigManager::convertToMap logic)
                $configMap = $this->convertToMap($rawMap, $file);
                if ($file === 'app' || $file === 'App') {
                    $configMap['mode']     = $mode;
                    $configMap['app_name'] = $rawMap['app_name'] ?? '';
                }

                $phpCache = $dir . DIRECTORY_SEPARATOR . $file . '_' . $mode . '.php';
                $tmp      = $phpCache . '.tmp.' . getmypid();
                // Store the full original $rawData (not the merged $rawMap) so that
                // ConfigManager::getRawMap() returns the complete section structure
                // (e.g. 'all:', 'GET:', 'names:') that components like Router need.
                $entry = ['source' => $stamp, 'configMap' => $configMap, 'rawMap' => $rawData];
                if (file_put_contents($tmp, '<?php return ' . var_export($entry, true) . ';') !== false) {
                    rename($tmp, $phpCache);
                    $count++;
                }
            } catch (\Throwable $e) {
                $output->writeln("<comment>  Skipped config cache for $file: " . $e->getMessage() . '</comment>');
            }
        }

        $output->writeln("<info>Config cache warmed:</info> $count file(s) → $dir");
    }

    /**
     * Compile all YAML translation files in app/Translations/ to PHP-array
     * caches in app/tmp/lang_cache/.
     *
     * These caches are mtime-invalidated at runtime and are loaded lazily even
     * without pre-compilation. Pre-compiling them ensures the very first request
     * after a deploy pays no YAML-parsing cost.
     */
    protected function compileLangFiles(OutputInterface $output): void
    {
        if (!defined('APP_TR_PATH') || !defined('APP_TMP_PATH')) {
            return;
        }

        $dir = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'lang_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $count = 0;
        foreach (glob(APP_TR_PATH . DIRECTORY_SEPARATOR . '*.yml') ?: [] as $yamlFile) {
            $locale = basename($yamlFile, '.yml');
            try {
                $raw = \Symfony\Component\Yaml\Yaml::parseFile($yamlFile);
                if (!is_array($raw)) {
                    continue;
                }
                $catalog = \Taphra\L10n::flatten($raw);
                $path    = $dir . DIRECTORY_SEPARATOR . $locale . '.php';
                $tmp     = $path . '.tmp.' . getmypid();
                if (file_put_contents($tmp, '<?php return ' . var_export($catalog, true) . ";\n") !== false) {
                    rename($tmp, $path);
                    $count++;
                }
            } catch (\Throwable $e) {
                $output->writeln("<comment>  Skipped lang cache for {$locale}: " . $e->getMessage() . '</comment>');
            }
        }

        if ($count > 0) {
            $output->writeln("<info>Lang cache compiled:</info> {$count} locale(s) → {$dir}");
        }
    }

    /**
     * Generate a PHP preload script listing all framework source files.
     *
     * Usage (php-fpm pool config or php.ini):
     *   opcache.preload=/path/to/app/tmp/preload.php
     *   opcache.preload_user=www-data
     *
     * Re-run `php taphra optimize` after any framework upgrade.
     */
    protected function generatePreloadScript(OutputInterface $output): void
    {
        if (!defined('APP_TMP_PATH') || !defined('TPHR_PATH')) {
            return;
        }

        $preloadFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'preload.php';

        $srcDir  = TPHR_PATH . DIRECTORY_SEPARATOR . 'src';
        $classes = [];

        // One class per file under taphra/src (PSR-4: Taphra\ + the path).
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($file->getPathname(), strlen($srcDir) + 1, -4);
            $class    = 'Taphra\\' . str_replace(DIRECTORY_SEPARATOR, '\\', $relative);
            $code     = (string) file_get_contents($file->getPathname());
            $short    = basename(str_replace(DIRECTORY_SEPARATOR, '/', $relative));
            // Only files the autoloader finds under their own name: a file whose
            // namespace does not match its folder would be loaded twice.
            $ns = preg_match('/^\s*namespace\s+([^;\s]+)\s*;/m', $code, $m) === 1 ? $m[1] : '';
            if ($ns . '\\' . $short === $class
                && preg_match('/^\s*(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+' . preg_quote($short, '/') . '\b/m', $code) === 1) {
                $classes[] = $class;
            }
        }
        sort($classes);

        // Keep only the classes that load here: one whose optional dependency
        // is not installed (PHPUnit for Taphra\Testing, for example) would stop
        // the preload with "Can't preload unlinked class".
        $classes = array_values(array_filter($classes, static function (string $class): bool {
            try {
                return class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);
            } catch (\Throwable $e) {
                return false;
            }
        }));

        // opcache_compile_file() on each file cannot link a class whose parent
        // or interfaces are not compiled yet ("Can't preload unlinked class").
        // Loading the classes through the autoloader pulls those in first; a
        // class whose optional dependency is not installed is skipped.
        $lines   = ['<?php', '// Taphra opcache preload, generated by `php taphra optimize`', '// Add to php-fpm pool: opcache.preload=' . $preloadFile, ''];
        $lines[] = "require_once '" . addslashes(self::activeAutoloadFile()) . "';";
        $lines[] = '';
        $lines[] = '$classes = ' . var_export($classes, true) . ';';
        $lines[] = 'foreach ($classes as $class) {';
        $lines[] = '    try {';
        $lines[] = '        class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class);';
        $lines[] = '    } catch (\Throwable $e) {';
        $lines[] = '        // an optional dependency is missing: leave this class to the autoloader';
        $lines[] = '    }';
        $lines[] = '}';
        $files = $classes;

        file_put_contents($preloadFile, implode("\n", $lines) . "\n");
        $output->writeln("<info>Preload script:</info> $preloadFile (" . count($files) . ' classes)');
        $output->writeln("  Add to php-fpm pool:  <comment>opcache.preload=$preloadFile</comment>");
        $output->writeln("                        <comment>opcache.preload_user=www-data</comment>");
    }

    /**
     * The autoload.php of the Composer autoloader this process runs with, so
     * the preload script loads the same one whatever the vendor folder is.
     */
    private static function activeAutoloadFile(): string
    {
        if (class_exists(\Composer\Autoload\ClassLoader::class, false)) {
            foreach (array_keys(\Composer\Autoload\ClassLoader::getRegisteredLoaders()) as $vendorDir) {
                $file = $vendorDir . DIRECTORY_SEPARATOR . 'autoload.php';
                if (is_file($file)) {
                    return $file;
                }
            }
        }
        if (defined('ROOT_PATH')) {
            return ROOT_PATH . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
        }
        return dirname(TPHR_PATH) . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    }

    /**
     * Assemble tphr_frozen.php from all previously-warmed caches.
     *
     * Must be called after warmPerFileConfigCache() so the per-file PHP caches
     * already exist. Combines config data, compiled route tables, package flags,
     * and the has_cache_config flag into a single PHP file that bootstrap.php
     * loads on every request to bypass stat() calls and YAML parsing entirely.
     *
     * The constant TPHR_OPTIMIZED is defined at runtime when this file is loaded,
     * enabling fast-paths in ConfigManager, Router, and FrontController.
     */
    protected function generateFrozenBootstrap(OutputInterface $output): void
    {
        if (!defined('APP_TMP_PATH')) {
            return;
        }

        $frozenFile = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'tphr_frozen.php';
        $mode = \Taphra\Framework::mode('prod');

        // 1. Read all per-file PHP config caches written by warmPerFileConfigCache()
        $configs = [];
        $configCacheDir = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config_cache';
        if (is_dir($configCacheDir)) {
            $suffix = '_' . $mode . '.php';
            $sufLen = strlen($suffix);
            foreach (glob($configCacheDir . DIRECTORY_SEPARATOR . '*' . $suffix) ?: [] as $phpCache) {
                $baseName = basename($phpCache);
                $file = substr($baseName, 0, -$sufLen);   // strip _<mode>.php
                $cached = @include $phpCache;
                if (is_array($cached) && isset($cached['configMap'], $cached['rawMap'])) {
                    $configs[$file] = $cached;
                }
            }
        }

        // 2. Compile routes directly from YAML.
        // We call buildFreshCompiledState() instead of getInstance()->getRouter() so that
        // routes are always read from routes.yml even when TPHR_OPTIMIZED is already set
        // from a previous optimize run.
        $compiledRoutes = [];
        try {
            $compiledRoutes = \Taphra\Router::buildFreshCompiledState();
        } catch (\Throwable $e) {
            $output->writeln('<comment>  Router compilation unavailable: ' . $e->getMessage() . '</comment>');
        }

        // 3. Detect optional package flags (the same check bootstrap.php runs)
        $packages = \Taphra\PackageWiring::detectPackages();

        // 4. Whether the app has a cache.yml (used by FrontController::hasCacheConfig())
        $hasCacheConfig = defined('APP_CONFIG_PATH') && file_exists(APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'cache.yml');

        // 5. Write atomically
        $frozen = [
            'configs'          => $configs,
            'compiled_routes'  => $compiledRoutes,
            'packages'         => $packages,
            'has_cache_config' => $hasCacheConfig,
        ];

        $tmp = $frozenFile . '.tmp.' . getmypid();
        if (file_put_contents($tmp, '<?php return ' . var_export($frozen, true) . ";\n") !== false) {
            rename($tmp, $frozenFile);
            $routeCount = count($compiledRoutes['all']['static'] ?? []) + count($compiledRoutes['all']['regex'] ?? []);
            $output->writeln(
                '<info>Frozen bootstrap:</info> ' . $frozenFile .
                ' (' . count($configs) . ' config(s), ' . $routeCount . ' route(s))'
            );
        } else {
            $output->writeln('<error>Failed to write frozen bootstrap: ' . $frozenFile . '</error>');
        }
    }

    /**
     * Mirror of ConfigManager::convertToMap() — converts a nested array to
     * a dot-notation flat map (e.g. ['db'=>['host'=>'x']] → ['app.db.host'=>'x']).
     */
    private function convertToMap(array $array, string $initKey): array
    {
        if (empty($array)) {
            return [];
        }
        $result = [];
        foreach ($array as $k => $val) {
            $key = $initKey ? "$initKey.$k" : $k;
            if (is_array($val)) {
                $result = array_merge($result, $this->convertToMap($val, $key));
            } else {
                $result[$key] = $val;
            }
        }
        return $result;
    }
}
