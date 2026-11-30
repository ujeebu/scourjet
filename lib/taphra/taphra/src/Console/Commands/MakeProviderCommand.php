<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:provider <Name>`
 *
 * Generates a service provider stub in app/Providers/.
 * The file is auto-discovered by ProviderLoader on the next request.
 */
#[AsCommand(name: 'make:provider')]
class MakeProviderCommand extends Command
{
    protected static $defaultName = 'make:provider';

    /**
     * Declare the name argument: the provider name, without the ServiceProvider
     * suffix.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new service provider stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Provider name (without "ServiceProvider" suffix)');
    }

    /**
     * Write app/Providers/<Name>ServiceProvider.php with empty register() and
     * boot() methods; ProviderLoader finds it on the next request. Fails when the
     * folder cannot be made or the file exists; an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $dir  = APP_PATH . DIRECTORY_SEPARATOR . 'Providers';

        if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
            $output->writeln("<error>Could not create directory: $dir</error>");
            return Command::FAILURE;
        }

        $filename = $dir . DIRECTORY_SEPARATOR . "{$name}ServiceProvider.php";

        if (file_exists($filename)) {
            $output->writeln("<error>Provider already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Providers;\n\n" : '';
        $use    = $ns ? '' : "use Taphra\\ServiceProvider;\nuse Taphra\\Container\\Container;\n\n";

        $stub = <<<PHP
<?php
{$nsDecl}{$use}class {$name}ServiceProvider extends \\Taphra\\ServiceProvider
{
    /**
     * Register bindings into the container.
     *
     * Bind services here. Do NOT resolve anything from the container in this
     * method; defer that to boot() or to factory closures.
     */
    public function register(): void
    {
        // \$this->app->bind(SomeInterface::class, fn() => new SomeImplementation());
    }

    /**
     * Called after ALL providers have run register().
     *
     * Safe to resolve other services here, subscribe event listeners,
     * register middleware, etc.
     */
    public function boot(): void
    {
        //
    }
}
PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Provider created:</info> $filename");
        $output->writeln('It will be auto-discovered from <comment>app/Providers/</comment> on the next request.');
        $output->writeln('Or add it explicitly to <comment>app.providers</comment> in <comment>app/Config/app.yml</comment>.');

        return Command::SUCCESS;
    }
}
