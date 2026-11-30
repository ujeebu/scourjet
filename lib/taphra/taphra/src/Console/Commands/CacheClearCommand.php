<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Cache\Cache;

/**
 * `php taphra cache:clear [--tag=tagname]`
 *
 * Clears the application cache and the compiled PHP config and lang files.
 * The cache backends keep no tags, so --tag is refused: nothing is cleared and
 * the command fails, instead of clearing everything.
 */
#[AsCommand(name: 'cache:clear')]
class CacheClearCommand extends Command
{
    protected static $defaultName = 'cache:clear';

    /**
     * Declare the --tag option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Clear the application cache')
            ->addOption('tag', 't', InputOption::VALUE_OPTIONAL, 'Clear only the entries with this tag (refused: the cache backends keep no tags)');
    }

    /**
     * Clear the cache backend, then the compiled PHP config and lang files.
     * With --tag nothing is cleared and the command returns FAILURE, because no
     * cache backend keeps tags. Also returns FAILURE when the backend throws.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($input->getOption('tag') !== null || $input->hasParameterOption(['--tag', '-t'], true)) {
            $output->writeln('<error>cache:clear --tag is not supported: the cache backends keep no tags. Nothing was cleared.</error>');
            $output->writeln('Run <info>php taphra cache:clear</info> without --tag to clear the whole cache.');
            return Command::FAILURE;
        }

        try {
            $cacher = Cache::getInstance();
            $cacher->clear();

            // Also clear the PHP-array config cache (opcache-friendly config files)
            $this->clearPhpConfigCache($output);

            $output->writeln('<info>Cache cleared successfully.</info>');
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to clear cache: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /**
     * Delete the cached config (ConfigManager::clearCache()) and the PHP files in
     * APP_TMP_PATH/lang_cache, and print how many were removed. Does nothing when
     * APP_TMP_PATH is not defined.
     */
    private function clearPhpConfigCache(OutputInterface $output): void
    {
        if (!defined('APP_TMP_PATH')) {
            return;
        }
        $count = \Taphra\ConfigManager::clearCache();
        $dir   = APP_TMP_PATH . DIRECTORY_SEPARATOR . 'lang_cache';
        foreach (is_dir($dir) ? (glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: []) : [] as $file) {
            if (@unlink($file)) {
                $count++;
            }
        }
        if ($count > 0) {
            $output->writeln("<info>Removed {$count} PHP config/lang cache file(s).</info>");
        }
    }
}
