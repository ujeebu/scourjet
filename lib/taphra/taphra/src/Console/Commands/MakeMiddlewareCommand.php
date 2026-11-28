<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra make:middleware <Name>`
 */
#[AsCommand(name: 'make:middleware')]
class MakeMiddlewareCommand extends Command
{
    protected static $defaultName = 'make:middleware';

    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new PSR-15 middleware stub')
            ->addArgument('name', InputArgument::REQUIRED, 'Middleware class name');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $name     = ucfirst($input->getArgument('name'));
        $mwPath   = APP_PATH . DIRECTORY_SEPARATOR . 'Middleware';
        $filename = $mwPath . DIRECTORY_SEPARATOR . "{$name}.php";

        if (!is_dir($mwPath)) {
            mkdir($mwPath, 0755, true);
        }

        if (file_exists($filename)) {
            $output->writeln("<error>Middleware already exists: $filename</error>");
            return Command::FAILURE;
        }

        $stub = <<<PHP
<?php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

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
