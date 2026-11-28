<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:seeder <Name>`
 *
 * Scaffolds a seeder class in app/Seeds/<Name>Seeder.php.
 *
 * Example:
 *   php taphra make:seeder User    → app/Seeds/UserSeeder.php
 *   php taphra make:seeder Post    → app/Seeds/PostSeeder.php
 */
#[AsCommand(name: 'make:seeder')]
class MakeSeederCommand extends Command
{
    protected static $defaultName = 'make:seeder';

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a database seeder in app/Seeds/')
            ->addArgument('name', InputArgument::REQUIRED, 'Resource name (e.g. User → UserSeeder)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst($input->getArgument('name'));
        $className = $name . 'Seeder';
        $dir       = APP_PATH . DIRECTORY_SEPARATOR . 'Seeds';
        $file      = $dir . DIRECTORY_SEPARATOR . $className . '.php';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (file_exists($file)) {
            $output->writeln("<error>Seeder already exists: {$file}</error>");
            return Command::FAILURE;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        file_put_contents($file, $this->stub($name, $className, $ns));
        $output->writeln("<info>Seeder created:</info> {$file}");
        $output->writeln('');
        $output->writeln("Run it with:  <comment>php taphra db:seed --class={$className}</comment>");

        return Command::SUCCESS;
    }

    private function stub(string $name, string $className, string $ns = ''): string
    {
        $factoryClass = $name . 'Factory';
        $nsDecl       = $ns ? "namespace {$ns}\\Seeds;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}
use Taphra\Database\Seeder;

class {$className} extends Seeder
{
    public function run(): void
    {
        // Example: create 10 {$name} records via factory
        // (new {$factoryClass}())->count(10)->create();

        \$this->info('{$name}Seeder done.');
    }
}
PHP;
    }
}
