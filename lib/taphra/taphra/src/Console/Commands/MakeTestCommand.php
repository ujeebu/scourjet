<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:test <Name> [--unit|--integration]`
 */
#[AsCommand(name: 'make:test')]
class MakeTestCommand extends Command
{
    protected static $defaultName = 'make:test';

    /**
     * Declare the name argument (without the Test suffix) and the --unit (default)
     * and --integration flags.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new PHPUnit test stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Test class name (without "Test" suffix)')
            ->addOption('unit', 'u', InputOption::VALUE_NONE, 'Generate a unit test (default)')
            ->addOption('integration', 'i', InputOption::VALUE_NONE, 'Generate an integration test');
    }

    /**
     * Write test/unit/<Name>Test.php (test/integration/ with --integration) under
     * ROOT_PATH: a PHPUnit test with one passing example. Fails when the file
     * exists; an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('ROOT_PATH')) {
            $output->writeln('<error>ROOT_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name        = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $integration = $input->getOption('integration');
        $subDir      = $integration ? 'integration' : 'unit';
        $testPath    = ROOT_PATH . DIRECTORY_SEPARATOR . 'test' . DIRECTORY_SEPARATOR . $subDir;
        $filename    = $testPath . DIRECTORY_SEPARATOR . "{$name}Test.php";

        if (!is_dir($testPath)) {
            mkdir($testPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Test already exists: $filename</error>");
            return Command::FAILURE;
        }

        $stub = <<<PHP
<?php
use PHPUnit\Framework\TestCase;

class {$name}Test extends TestCase {

  public function testExample(): void {
    \$this->assertTrue(true);
  }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Test created:</info> $filename");

        return Command::SUCCESS;
    }
}
