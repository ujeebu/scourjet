<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\AppBaseClass;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:helper <Name>`
 */
#[AsCommand(name: 'make:helper')]
class MakeHelperCommand extends Command
{
    protected static $defaultName = 'make:helper';

    /**
     * Declare the name argument: the helper name, without the Helper suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new ViewHelper stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Helper name (without "Helper" suffix)');
    }

    /**
     * Write app/Helpers/<Name>Helper.php extending the app's base helper
     * (see baseHelperClass(), written first when missing); asking for the base helper
     * itself makes it extend Taphra\ViewHelper. Fails when the file exists; an
     * invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name        = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $helperPath  = APP_PATH . DIRECTORY_SEPARATOR . 'Helpers';
        $filename    = $helperPath . DIRECTORY_SEPARATOR . "{$name}Helper.php";

        if (!is_dir($helperPath)) {
            mkdir($helperPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Helper already exists: $filename</error>");
            return Command::FAILURE;
        }

        $parent    = self::baseHelperClass(defined('APP_HANDLE') ? (string) APP_HANDLE : '');
        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl    = $ns ? "namespace {$ns}\\Helpers;\n\n" : '';
        $var       = lcfirst($name);

        // A fresh app has no base helper yet: write it first. The base helper
        // itself (make:helper App) extends the framework's ViewHelper.
        if ($name . 'Helper' === $parent) {
            $parent = '\\Taphra\\ViewHelper';
        } elseif (AppBaseClass::helper($parent, $output) === false) {
            return Command::FAILURE;
        }

        $stub = <<<PHP
<?php
{$nsDecl}/**
 * View helper. List it in a controller (\$helpers = ['{$name}Helper']) and
 * call it from that controller's views as \${$var}.
 */
class {$name}Helper extends $parent {

}

PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Helper created:</info> $filename");

        return Command::SUCCESS;
    }

    /**
     * Class name of the app's base helper, made from the app handle: "shop"
     * gives ShopHelper and "my-app" MyAppHelper (only letters and digits are
     * kept, the rest separates words). A handle that gives no valid class name
     * ('' or "2024") gives AppHelper.
     */
    public static function baseHelperClass(string $appHandle): string
    {
        $base = GeneratorInput::studlyFromText(strtolower($appHandle));
        return (GeneratorInput::isClassName($base) ? $base : 'App') . 'Helper';
    }
}
