<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\L10n;

/**
 * `php taphra lang:scan [locale] [--path=...] [--orphans]`
 *
 * Walks PHP source files and templates looking for __() and L10n::tr() calls,
 * then compares the discovered keys against the translation catalog and reports:
 *
 *   ✗  Keys used in source but absent from the catalog  (need translating)
 *   ?  Keys in catalog but not found in source          (possibly orphaned; --orphans)
 *
 * Only literal string arguments are extracted — dynamic keys such as
 * __($variable) or __('prefix.' . $suffix) cannot be detected statically
 * and are skipped with a note.
 *
 * Exit codes:
 *   0  — catalog is complete (no missing keys)
 *   1  — one or more keys are missing
 */
#[AsCommand(name: 'lang:scan')]
class LangScanCommand extends Command
{
    protected static $defaultName = 'lang:scan';

    /**
     * Declare the optional locale, the --path option (default: app/) and the
     * --orphans flag.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Scan source files for translation keys and report missing/orphaned entries')
            ->addArgument(
                'locale',
                InputArgument::OPTIONAL,
                'Locale to check against (default: app.locale from config)'
            )
            ->addOption(
                'path',
                'p',
                InputOption::VALUE_OPTIONAL,
                'Root directory to scan (default: app/)',
                null
            )
            ->addOption(
                'orphans',
                null,
                InputOption::VALUE_NONE,
                'Also list keys present in the catalog but not found in source'
            );
    }

    /**
     * Compare the literal translation keys used under the scan root with the
     * catalog of the locale (app.locale by default) and list the missing keys and,
     * with --orphans, the catalog keys no source uses. Returns FAILURE only when
     * keys are missing; orphans alone are a success.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $locale   = (string) ($input->getArgument('locale') ?: L10n::locale());
        $scanRoot = (string) ($input->getOption('path') ?: (defined('APP_PATH') ? APP_PATH : getcwd()));
        $orphans  = (bool) $input->getOption('orphans');

        $output->writeln("<info>Locale :</info> {$locale}");
        $output->writeln("<info>Scanning:</info> {$scanRoot}");
        $output->writeln('');

        // ── Collect keys from source ──────────────────────────────────────────
        [$sourceKeys, $fileCount] = $this->extractKeys($scanRoot);

        $output->writeln(
            sprintf('<info>Found %d unique key(s) across %d file(s).</info>', count($sourceKeys), $fileCount)
        );
        $output->writeln('');

        // ── Load catalog ──────────────────────────────────────────────────────
        L10n::setLocale($locale);
        $catalog = L10n::catalog($locale);

        $output->writeln(
            sprintf('<info>Catalog has %d key(s).</info>', count($catalog))
        );
        $output->writeln('');

        // ── Compare ───────────────────────────────────────────────────────────
        $missing  = [];
        $orphaned = [];

        foreach ($sourceKeys as $key) {
            if (!L10n::has($key, $locale)) {
                $missing[] = $key;
            }
        }

        if ($orphans) {
            $sourceSet = array_flip($sourceKeys);
            foreach (array_keys($catalog) as $key) {
                if (!isset($sourceSet[$key])) {
                    $orphaned[] = $key;
                }
            }
        }

        // ── Report ────────────────────────────────────────────────────────────
        if (empty($missing) && empty($orphaned)) {
            $output->writeln('<info>✓ Catalog is complete, no missing keys.</info>');
            return Command::SUCCESS;
        }

        if (!empty($missing)) {
            sort($missing);
            $output->writeln(
                sprintf('<comment>Missing keys (%d), add these to %s.yml:</comment>', count($missing), $locale)
            );
            foreach ($missing as $key) {
                $output->writeln("  <fg=red>✗</> {$key}");
            }
            $output->writeln('');
        }

        if (!empty($orphaned)) {
            sort($orphaned);
            $output->writeln(
                sprintf('<comment>Orphaned keys (%d), in the catalog but not in the source:</comment>', count($orphaned))
            );
            foreach ($orphaned as $key) {
                $output->writeln("  <fg=yellow>?</> {$key}");
            }
        }

        return empty($missing) ? Command::SUCCESS : Command::FAILURE;
    }

    // =========================================================================

    /**
     * Walk PHP files under $root and extract literal string arguments from
     * __() and L10n::tr() calls.
     *
     * Returns [$uniqueKeys, $fileCount].
     *
     * @return array{0: string[], 1: int}
     */
    private function extractKeys(string $root): array
    {
        $keys      = [];
        $files     = $this->phpFiles($root);
        $fileCount = count($files);

        foreach ($files as $file) {
            $contents = file_get_contents($file);
            if ($contents === false) {
                continue;
            }
            // Match: __('key'), __("key"), L10n::tr('key'), L10n::tr("key")
            if (preg_match_all(
                '/(?:__\s*\(\s*|L10n::tr\s*\(\s*)[\'"]([^\'"]+)[\'"]/',
                $contents,
                $matches
            )) {
                foreach ($matches[1] as $key) {
                    $keys[] = $key;
                }
            }
        }

        return [array_values(array_unique($keys)), $fileCount];
    }

    /**
     * Recursively collect .php files under $root, skipping vendor/, tmp/,
     * test/, and node_modules/ directories.
     *
     * @return string[]
     */
    private function phpFiles(string $root): array
    {
        if (!is_dir($root)) {
            return [];
        }

        $skip = ['vendor', 'tmp', 'test', 'tests', 'node_modules', '.git'];

        $files    = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveCallbackFilterIterator(
                new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS),
                static function (\SplFileInfo $current, $key, \RecursiveDirectoryIterator $it) use ($skip): bool {
                    if ($it->hasChildren() && in_array($current->getFilename(), $skip, true)) {
                        return false;
                    }
                    return true;
                }
            )
        );

        foreach ($iterator as $file) {
            /** @var \SplFileInfo $file */
            if ($file->isFile() && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }
}
