<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\AppBaseClass;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:controller <Name> [--rest] [--before-action]`
 */
#[AsCommand(name: 'make:controller')]
class MakeControllerCommand extends Command
{
    protected static $defaultName = 'make:controller';

    /**
     * Declare the name argument (without the Controller suffix) and the --rest and
     * --before-action flags.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new controller stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Controller name (without "Controller" suffix)')
            ->addOption('rest', 'r', InputOption::VALUE_NONE, 'Extend AppRestController (created when the app has none) instead of AppController')
            ->addOption('before-action', 'b', InputOption::VALUE_NONE, 'Include a beforeAction() hook');
    }

    /**
     * Write <Name>Controller.php in APP_CTRL_PATH with an index() action, extending
     * AppController, or AppRestController with --rest (written first when
     * missing). An HTML controller also gets Views/<name>/index.tpl.php when that
     * view does not exist. Fails when the controller exists; an invalid name
     * returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CTRL_PATH')) {
            $output->writeln('<error>APP_CTRL_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $isRest    = (bool) $input->getOption('rest');
        $hasBefore = (bool) $input->getOption('before-action');
        $base      = $isRest ? 'AppRestController' : 'AppController';
        $filename  = APP_CTRL_PATH . DIRECTORY_SEPARATOR . "{$name}Controller.php";

        if (file_exists($filename)) {
            $output->writeln("<error>Controller already exists: $filename</error>");
            return Command::FAILURE;
        }

        // A fresh app has AppController only: write AppRestController first.
        if ($isRest && AppBaseClass::restController($output) === false) {
            return Command::FAILURE;
        }

        // The parent's beforeAction() runs the CSRF check (and anything the
        // app's base controller adds), so the hook always calls it first.
        $beforeMethod = $hasBefore
            ? "\n  public function beforeAction() {\n    parent::beforeAction();\n    // runs before every action\n  }\n"
            : '';

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Controllers;\n\n" : '';

        $index = $isRest
            ? "  public function index() {\n    return \$this->json(['data' => []]);\n  }"
            : "  public function index() {\n    \$this->autoRender = true;\n  }";

        $stub = <<<PHP
<?php
{$nsDecl}class {$name}Controller extends $base {
$beforeMethod
$index
}

PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Controller created:</info> $filename");

        // An HTML controller renders Views/<name>/index.tpl.php: give it one.
        if (!$isRest && defined('APP_VIEW_PATH')) {
            $viewDir  = APP_VIEW_PATH . DIRECTORY_SEPARATOR . strtolower($name);
            $viewFile = $viewDir . DIRECTORY_SEPARATOR . 'index.tpl.php';
            if (!is_file($viewFile) && (is_dir($viewDir) || @mkdir($viewDir, 0755, true))) {
                file_put_contents($viewFile, "<h1>{$name}</h1>\n<p>Edit this page in app/Views/" . strtolower($name) . "/index.tpl.php</p>\n");
                $output->writeln("<info>View created:</info> $viewFile");
            }
        }

        return Command::SUCCESS;
    }
}
