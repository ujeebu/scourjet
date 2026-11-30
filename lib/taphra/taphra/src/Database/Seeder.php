<?php
namespace Taphra\Database;

use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Base class for database seeders.
 *
 * Create seeders in app/Seeds/:
 *
 *   class UserSeeder extends Seeder {
 *     public function run(): void {
 *       $factory = new UserFactory();
 *       $factory->count(50)->create();
 *       $this->info('Created 50 users.');
 *     }
 *   }
 *
 *   class DatabaseSeeder extends Seeder {
 *     public function run(): void {
 *       $this->call([
 *         UserSeeder::class,
 *         PostSeeder::class,
 *       ]);
 *     }
 *   }
 *
 * Run from the CLI:
 *   php taphra db:seed                     # runs DatabaseSeeder
 *   php taphra db:seed --class=UserSeeder  # runs a specific seeder
 */
abstract class Seeder
{
    /** @var OutputInterface */
    private $output;

    /**
     * Start with output discarded. DbSeedCommand passes the console output
     * with setOutput() before run().
     */
    public function __construct()
    {
        $this->output = new NullOutput();
    }

    /**
     * Run the seeder logic. Implement in every subclass.
     */
    abstract public function run(): void;

    /**
     * Run one or more seeder classes.
     *
     * @param  string|string[] $seederClasses
     */
    protected function call(string|array $seederClasses): void
    {
        foreach ((array) $seederClasses as $class) {
            if (!class_exists($class) && defined('APP_PATH')) {
                $file = APP_PATH . DIRECTORY_SEPARATOR . 'Seeds'
                      . DIRECTORY_SEPARATOR . $class . '.php';
                if (file_exists($file)) {
                    /** @noinspection PhpIncludeInspection */
                    require_once $file;
                }
            }

            /** @var Seeder $seeder */
            $seeder = new $class();
            $seeder->setOutput($this->output);

            $this->output->writeln("  <comment>Seeding:</comment> {$class}");
            $seeder->run();
            $this->output->writeln("  <info>Seeded:</info>  {$class}");
        }
    }

    /**
     * @internal Called by DbSeedCommand before run().
     */
    public function setOutput(OutputInterface $output): void
    {
        $this->output = $output;
    }

    /**
     * Print an informational message to the console.
     */
    protected function info(string $message): void
    {
        $this->output->writeln("<info>{$message}</info>");
    }

    /**
     * Print a warning to the console.
     */
    protected function warn(string $message): void
    {
        $this->output->writeln("<comment>{$message}</comment>");
    }
}
