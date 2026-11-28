<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra db:seed [--class=DatabaseSeeder] [--fresh]`
 *
 * Runs database seeders from app/Seeds/.
 *
 * By default runs DatabaseSeeder, which can call other seeders via $this->call([...]).
 *
 * Examples:
 *   php taphra db:seed                      # run DatabaseSeeder
 *   php taphra db:seed --class=UserSeeder   # run a specific seeder
 *   php taphra db:seed --fresh              # drop+migrate first, then seed
 */
#[AsCommand(name: 'db:seed')]
class DbSeedCommand extends Command
{
    protected static $defaultName = 'db:seed';

    protected function configure(): void
    {
        $this
            ->setDescription('Seed the database with records from app/Seeds/')
            ->addOption('class', null, InputOption::VALUE_OPTIONAL, 'Seeder class to run', 'DatabaseSeeder')
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Drop all tables and re-run all migrations before seeding');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        // --fresh: re-run migrate first
        if ($input->getOption('fresh')) {
            $output->writeln('<comment>Dropping tables and re-running migrations...</comment>');
            $migrate = $this->getApplication()->find('migrate');
            $migrate->run(new \Symfony\Component\Console\Input\ArrayInput(['--fresh' => true]), $output);
            $output->writeln('');
        }

        $className = (string) $input->getOption('class');
        $seedsPath = APP_PATH . DIRECTORY_SEPARATOR . 'Seeds';

        // Try the namespaced class first (PSR-4 autoloader handles it — no require_once).
        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $resolvedClass = $className;
        if ($ns && !class_exists($className)) {
            $fqn = $ns . '\\Seeds\\' . $className;
            if (class_exists($fqn)) {
                $resolvedClass = $fqn;
            }
        }

        // Fall back: load all seeder files from app/Seeds/ (pre-namespace apps).
        if (!class_exists($resolvedClass) && is_dir($seedsPath)) {
            foreach (glob($seedsPath . DIRECTORY_SEPARATOR . '*.php') as $file) {
                /** @noinspection PhpIncludeInspection */
                require_once $file;
            }
        }

        if (!class_exists($resolvedClass)) {
            $output->writeln("<error>Seeder class '{$className}' not found in {$seedsPath}.</error>");
            return Command::FAILURE;
        }

        /** @var \Taphra\Database\Seeder $seeder */
        $seeder = new $resolvedClass();
        $seeder->setOutput($output);

        $output->writeln("<info>Seeding:</info> {$resolvedClass}");
        $seeder->run();
        $output->writeln('');
        $output->writeln('<info>Database seeding completed.</info>');

        return Command::SUCCESS;
    }
}
