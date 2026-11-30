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
 *   php taphra db:seed --fresh              # migrate:reset first, then seed
 */
#[AsCommand(name: 'db:seed')]
class DbSeedCommand extends Command
{
    protected static $defaultName = 'db:seed';

    /**
     * Declare the --class option (default DatabaseSeeder) and the --fresh flag.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Seed the database with records from app/Seeds/')
            ->addOption('class', null, InputOption::VALUE_OPTIONAL, 'Seeder class to run', 'DatabaseSeeder')
            ->addOption('fresh', null, InputOption::VALUE_NONE, 'Roll back every migration and run them all again (migrate:reset) before seeding');
    }

    /**
     * Run one seeder class with the console as its output. The class is looked up
     * as given, then in the app's Seeds namespace, then after loading every file in
     * app/Seeds/. With --fresh, migrate:reset runs first, and seeding stops when it
     * fails.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        // --fresh: migrate:reset first (every migration down, then all up).
        if ($input->getOption('fresh')) {
            $output->writeln('<comment>Rolling back every migration and running them all again...</comment>');
            $reset = $this->getApplication()?->find('migrate:reset');
            $code  = $reset ? $reset->run(new \Symfony\Component\Console\Input\ArrayInput([]), $output) : Command::FAILURE;
            if ($code !== Command::SUCCESS) {
                $output->writeln('<error>migrate:reset failed; nothing was seeded.</error>');
                return Command::FAILURE;
            }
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
