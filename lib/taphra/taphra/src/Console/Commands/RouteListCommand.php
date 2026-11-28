<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra route:list`
 *
 * Prints all registered routes with pattern, controller, and action.
 */
#[AsCommand(name: 'route:list')]
class RouteListCommand extends Command
{
    protected static $defaultName = 'route:list';

    protected function configure(): void
    {
        $this->setDescription('List all registered routes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_CONFIG_PATH')) {
            $output->writeln('<error>APP_CONFIG_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $routesFile = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'routes.yml';
        if (!file_exists($routesFile)) {
            $output->writeln("<error>Routes file not found: $routesFile</error>");
            return Command::FAILURE;
        }

        try {
            $routes = \Symfony\Component\Yaml\Yaml::parseFile($routesFile);
        } catch (\Throwable $e) {
            $output->writeln('<error>Failed to parse routes.yml: ' . $e->getMessage() . '</error>');
            return Command::FAILURE;
        }

        if (!is_array($routes) || empty($routes)) {
            $output->writeln('<comment>No routes defined.</comment>');
            return Command::SUCCESS;
        }

        $table = new Table($output);
        $table->setHeaders(['Pattern', 'Target / Controller', 'Notes']);

        foreach ($routes as $pattern => $target) {
            if (is_array($target)) {
                $ctrl   = $target['controller'] ?? '';
                $action = $target['action'] ?? '';
                $method = $target['method'] ?? 'ANY';
                $notes  = $method;
                $table->addRow([$pattern, "$ctrl::$action", $notes]);
            } else {
                $table->addRow([$pattern, (string) $target, '']);
            }
        }

        $table->render();

        return Command::SUCCESS;
    }
}
