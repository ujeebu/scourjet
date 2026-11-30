<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Router;

/**
 * `php taphra route:list`
 *
 * Prints the routes the Router actually serves: the `all:` section, the
 * method sections (GET:, POST: ...) and route groups from routes.yml, plus
 * named routes. The environment sections (dev:, stg:, prod:) are not routes,
 * so they are never listed.
 */
#[AsCommand(name: 'route:list')]
class RouteListCommand extends Command
{
    protected static $defaultName = 'route:list';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('List all registered routes');
    }

    /**
     * Print the routes table and the named routes. Fails when APP_CONFIG_PATH is
     * not defined or the routes cannot be loaded.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CONFIG_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        try {
            $router = Router::getInstance();
            $rows   = self::routeRows($router);
            $named  = $router->getNamedRoutes();
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to load routes: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if ($rows === [] && $named === []) {
            $output->writeln('<comment>No routes defined.</comment> URLs like /controller/action still work without one.');
            return Command::SUCCESS;
        }

        if ($rows !== []) {
            $table = new Table($output);
            $table->setHeaders(['Method', 'Pattern', 'Target']);
            $table->setRows($rows);
            $table->render();
        }

        if ($named !== []) {
            $output->writeln('');
            $table = new Table($output);
            $table->setHeaders(['Name', 'URL template']);
            foreach ($named as $route) {
                $table->addRow([$route['name'], $route['template']]);
            }
            $table->render();
        }

        return Command::SUCCESS;
    }

    /**
     * The routes of $router as [method, pattern, target] rows, ready to print.
     * Patterns are shown without the slash escaping the Router stores them with.
     *
     * @return list<array{0: string, 1: string, 2: string}>
     */
    public static function routeRows(Router $router): array
    {
        $rows = [];
        foreach ($router->getRoutes() as $route) {
            $pattern = str_replace('\\/', '/', (string) $route['pattern']);
            $target  = is_string($route['target']) ? $route['target'] : (string) json_encode($route['target']);
            $rows[]  = [(string) $route['method'], '/' . ltrim($pattern, '/'), $target];
        }
        return $rows;
    }
}
