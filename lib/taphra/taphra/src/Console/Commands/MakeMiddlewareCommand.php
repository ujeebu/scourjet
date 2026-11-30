<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:middleware <Name>`
 */
#[AsCommand(name: 'make:middleware')]
class MakeMiddlewareCommand extends Command
{
    protected static $defaultName = 'make:middleware';

    /**
     * Declare the name argument: the middleware class name.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new PSR-15 middleware stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Middleware class name');
    }

    /**
     * Write app/Middleware/<Name>.php, a PSR-15 middleware that passes the request
     * on unchanged, with a routes.yml example in its docblock. Fails when the file
     * exists; an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $mwPath   = APP_PATH . DIRECTORY_SEPARATOR . 'Middleware';
        $filename = $mwPath . DIRECTORY_SEPARATOR . "{$name}.php";

        if (!is_dir($mwPath)) {
            mkdir($mwPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Middleware already exists: $filename</error>");
            return Command::FAILURE;
        }

        $ns     = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $nsDecl = $ns ? "namespace {$ns}\\Middleware;\n\n" : '';
        $fqcn   = $ns ? "{$ns}\\Middleware\\{$name}" : $name;

        $stub = <<<PHP
<?php
{$nsDecl}use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 middleware. Attach it to a route group in app/Config/routes.yml:
 *
 *   groups:
 *     admin:
 *       prefix: /admin
 *       middleware: [{$fqcn}]
 */
class {$name} implements MiddlewareInterface {

  public function process(ServerRequestInterface \$request, RequestHandlerInterface \$handler): ResponseInterface {
    // Do something before the handler...
    \$response = \$handler->handle(\$request);
    // ...or after
    return \$response;
  }
}

PHP;

        file_put_contents($filename, $stub);
        $output->writeln("<info>Middleware created:</info> $filename");

        return Command::SUCCESS;
    }
}
