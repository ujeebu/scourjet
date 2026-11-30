<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra optimize:clear`
 *
 * Deletes the cached config and routes files created by `optimize`, and the
 * config cache ConfigManager keeps (tmp/config_cache and the app cache).
 */
#[AsCommand(name: 'optimize:clear')]
class OptimizeClearCommand extends Command
{
    protected static $defaultName = 'optimize:clear';

    /**
     * Set the description and the config:cache:clear and route:cache:clear
     * aliases.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Delete cached config and routes files')
            ->setAliases(['config:cache:clear', 'route:cache:clear']);
    }

    /**
     * Delete what optimize wrote: config.cache.php, routes.cache.php,
     * tphr_frozen.php, the ConfigManager caches and the compiled lang files.
     * Fails only when APP_TMP_PATH is not defined.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_TMP_PATH')) {
            $output->writeln('<error>APP_TMP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $files = [
            APP_TMP_PATH . DIRECTORY_SEPARATOR . 'config.cache.php',
            APP_TMP_PATH . DIRECTORY_SEPARATOR . 'routes.cache.php',
            APP_TMP_PATH . DIRECTORY_SEPARATOR . 'tphr_frozen.php',
        ];

        $deleted = 0;
        foreach ($files as $file) {
            if (file_exists($file)) {
                unlink($file);
                $output->writeln("<info>Deleted:</info> $file");
                $deleted++;
            }
        }

        // The cached copies of the config files: tmp/config_cache and the
        // entries in the app cache (which would otherwise refill config_cache
        // with the old values on the next request).
        $removed = \Taphra\ConfigManager::clearCache();
        if ($removed > 0) {
            $output->writeln("<info>Deleted:</info> $removed cached config file(s) and entries");
            $deleted += $removed;
        }

        // Remove compiled lang caches
        $langCacheDir = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'lang_cache';
        if (is_dir($langCacheDir)) {
            foreach (glob($langCacheDir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                if (@unlink($file)) {
                    $output->writeln("<info>Deleted:</info> $file");
                    $deleted++;
                }
            }
        }

        if ($deleted === 0) {
            $output->writeln('<comment>No cached files found.</comment>');
        } else {
            $output->writeln("<info>$deleted cache file(s) removed.</info>");
        }

        return Command::SUCCESS;
    }
}
