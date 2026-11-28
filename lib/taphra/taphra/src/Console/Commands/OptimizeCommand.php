<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra optimize`          — cache config + routes to app/tmp/
 * `php taphra optimize:clear`    — delete cached files
 * `php taphra config:cache`      — cache config only
 * `php taphra route:cache`       — cache routes only
 *
 * Two complementary caching layers are written:
 *
 *  1. config.cache.php / routes.cache.php  — combined files used by AiConfig and
 *     other components that know the specific filename.
 *
 *  2. tmp/config_cache/<name>_<mode>.php   — per-file PHP-array caches used by
 *     ConfigManager on every request (mtime-invalidated, opcache-friendly).
 *     These are also written lazily on the first uncached request, but running
 *     `optimize` pre-populates them so the very first production request is fast.
 *
 * Additionally generates tmp/preload.php listing all framework source files for
 * use with PHP-FPM's opcache.preload directive (PHP 7.4+).
 */
#[AsCommand(name: 'optimize')]
class OptimizeCommand extends Command
{
    protected static $defaultName = 'optimize';

    protected function configure(): void
    {
        $this
            ->setDescription('Cache config, routes, and generate opcache preload script')
            ->setAliases([]);
    }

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

    protected function cacheRoutes(OutputInterface $output): bool
    {
        if (!defined('APP_CONFIG_PATH') || !defined('APP_TMP_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH or APP_TMP_PATH not defined.</error>');
            return false;
        }

        $routesFile = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'routes.yml';
        if (!file_exists($routesFile)) {
            $output->writeln('<comment>No routes.yml found — skipping route cache.</comment>');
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

        $mode = function_exists('getMode') ? getMode() : 'prod';
        $dir  = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config_cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $count = 0;
        foreach (glob(APP_CONFIG_PATH . DIRECTORY_SEPARATOR . '*.yml') ?: [] as $yamlFile) {
            $file = strtolower(basename($yamlFile, '.yml'));
            try {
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
                if (file_put_contents($tmp, '<?php return ' . var_export(['configMap' => $configMap, 'rawMap' => $rawData], true) . ';') !== false) {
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

        $srcDir    = TPHR_PATH . DIRECTORY_SEPARATOR . 'src';
        $files     = [];

        // Collect all framework source files
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($srcDir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }

        sort($files);

        $lines   = ['<?php', '// Taphra opcache preload — generated by `php taphra optimize`', '// Add to php-fpm pool: opcache.preload=' . $preloadFile, ''];
        $lines[] = "require_once '" . addslashes(TPHR_PATH . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php') . "';";
        $lines[] = '';
        foreach ($files as $path) {
            $lines[] = "opcache_compile_file('" . addslashes($path) . "');";
        }

        file_put_contents($preloadFile, implode("\n", $lines) . "\n");
        $output->writeln("<info>Preload script:</info> $preloadFile (" . count($files) . ' source files)');
        $output->writeln("  Add to php-fpm pool:  <comment>opcache.preload=$preloadFile</comment>");
        $output->writeln("                        <comment>opcache.preload_user=www-data</comment>");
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
        $mode = function_exists('getMode') ? getMode() : 'prod';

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

        // 3. Detect optional package flags (mirrors bootstrap.php file_exists checks)
        $pkgBase = defined('TPHR_PATH') ? dirname(TPHR_PATH) . DIRECTORY_SEPARATOR . 'packages' : null;
        $packages = [
            'validator' => $pkgBase !== null && file_exists($pkgBase . DIRECTORY_SEPARATOR . 'validator' . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Validator.php'),
            'ai'        => $pkgBase !== null && file_exists($pkgBase . DIRECTORY_SEPARATOR . 'ai'        . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'AiConfig.php'),
            'l10n'      => $pkgBase !== null && file_exists($pkgBase . DIRECTORY_SEPARATOR . 'l10n'      . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'L10n.php'),
        ];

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
