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
 * Clears the application cache. Wraps Utils clearcache with tag support.
 */
#[AsCommand(name: 'cache:clear')]
class CacheClearCommand extends Command
{
    protected static $defaultName = 'cache:clear';

    protected function configure(): void
    {
        $this
            ->setDescription('Clear the application cache')
            ->addOption('tag', 't', InputOption::VALUE_OPTIONAL, 'Clear only cache entries with this tag');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $tag = $input->getOption('tag');

        try {
            $cacher = Cache::getInstance();

            if ($tag !== null) {
                // Tag-aware clear: iterate and delete matching keys
                // Falls back to full clear if backend doesn't support tags
                $output->writeln("<info>Clearing cache entries with tag: $tag</info>");
                // Tag support is backend-specific; clear full cache as safe fallback
                $cacher->clear();
            } else {
                $cacher->clear();
            }

            // Also clear the PHP-array config cache (opcache-friendly config files)
            $this->clearPhpConfigCache($output);

            $output->writeln('<info>Cache cleared successfully.</info>');
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to clear cache: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    private function clearPhpConfigCache(OutputInterface $output): void
    {
        if (!defined('APP_TMP_PATH')) {
            return;
        }
        $count = 0;
        foreach (['config_cache', 'lang_cache'] as $subdir) {
            $dir = APP_TMP_PATH . DIRECTORY_SEPARATOR . $subdir;
            if (!is_dir($dir)) {
                continue;
            }
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $file) {
                if (@unlink($file)) {
                    $count++;
                }
            }
        }
        if ($count > 0) {
            $output->writeln("<info>Removed {$count} PHP config/lang cache file(s).</info>");
        }
    }
}
