<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:factory <Name>`
 *
 * Scaffolds a DataStore factory in app/Factories/<Name>Factory.php.
 *
 * Example:
 *   php taphra make:factory User    → app/Factories/UserFactory.php
 *   php taphra make:factory Post    → app/Factories/PostFactory.php
 */
#[AsCommand(name: 'make:factory')]
class MakeFactoryCommand extends Command
{
    protected static $defaultName = 'make:factory';

    /**
     * Declare the name argument: the resource name, without the Factory suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold a DataStore factory in app/Factories/')
            ->addArgument('name', InputArgument::REQUIRED, 'Resource name (e.g. User → UserFactory)');
    }

    /**
     * Write app/Factories/<Name>Factory.php. Fails when APP_PATH is not defined or
     * the file already exists, and returns INVALID for a name that is not a class name.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $className = $name . 'Factory';
        $dir       = APP_PATH . DIRECTORY_SEPARATOR . 'Factories';
        $file      = $dir . DIRECTORY_SEPARATOR . $className . '.php';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (file_exists($file)) {
            $output->writeln("<error>Factory already exists: {$file}</error>");
            return Command::FAILURE;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        file_put_contents($file, $this->stub($name, $className, $ns));
        $output->writeln("<info>Factory created:</info> {$file}");

        return Command::SUCCESS;
    }

    /**
     * Source of the new factory: a DataStoreFactory for <Name>DataStore with an
     * empty definition() and commented examples.
     *
     * @param string $ns  App namespace; '' writes a class without namespace.
     */
    private function stub(string $name, string $className, string $ns = ''): string
    {
        $dataStore = $name . 'DataStore';
        $lcName    = strtolower($name);
        $nsDecl    = $ns ? "namespace {$ns}\\Factories;\n\n" : '';
        $dsUse     = $ns ? "use {$ns}\\DataStores\\{$dataStore};\n" : '';

        return <<<PHP
<?php
{$nsDecl}
use Taphra\Database\DataStoreFactory;
{$dsUse}

class {$className} extends DataStoreFactory
{
    protected \$dataStore = {$dataStore}::class;

    public function definition(): array
    {
        static \$n = 0;
        \$n++;

        return [
            // 'name'       => "{$name} #{\$n}",
            // 'email'      => "{$lcName}{\$n}@example.com",
            // 'created_at' => date('Y-m-d H:i:s'),
        ];
    }

    // ── States ────────────────────────────────────────────────────────────────

    // Example state:
    // public function active(): self {
    //     return \$this->state(fn(\$attrs) => ['status' => 'active']);
    // }
}
PHP;
    }
}
