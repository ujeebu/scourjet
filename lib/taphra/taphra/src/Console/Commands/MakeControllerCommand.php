<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;

/**
 * `php taphra make:controller <Name> [--rest] [--before-action]`
 */
#[AsCommand(name: 'make:controller')]
class MakeControllerCommand extends Command
{
    protected static $defaultName = 'make:controller';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new controller stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Controller name (without "Controller" suffix)')
            ->addOption('rest', 'r', InputOption::VALUE_NONE, 'Extend RestController instead of AppController')
            ->addOption('before-action', 'b', InputOption::VALUE_NONE, 'Include a beforeAction() hook');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst($input->getArgument('name'));
        $isRest   = $input->getOption('rest');
        $hasBefore = $input->getOption('before-action');
        $base     = $isRest ? 'AppRestController' : 'AppController';
        $filename = APP_CTRL_PATH . DIRECTORY_SEPARATOR . "{$name}Controller.php";

        if (file_exists($filename)) {
            $output->writeln("<error>Controller already exists: $filename</error>");
            return Command::FAILURE;
        }

        $beforeMethod = $hasBefore
            ? "\n  public function beforeAction() {\n    // runs before every action\n  }\n"
            : '';

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Controllers;\n\n" : '';

        $stub = <<<PHP
<?php
{$nsDecl}class {$name}Controller extends $base {
$beforeMethod
  public function index() {
    \$this->autoRender = true;
  }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Controller created:</info> $filename");

        return Command::SUCCESS;
    }
}
