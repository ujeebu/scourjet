<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Config;
use Taphra\Cache\Cache;
use Taphra\Session;

/**
 * `php taphra tinker`
 *
 * Boots the full framework then drops into a PsySH interactive REPL.
 * Pre-loaded helpers:
 *   ds('Users')       → new UsersDataStore()
 *   config('app.key') → Config::get('app.key')
 *   ai()              → AI provider instance
 */
#[AsCommand(name: 'tinker')]
class TinkerCommand extends Command
{
    protected static $defaultName = 'tinker';

    protected function configure(): void
    {
        $this->setDescription('Open an interactive REPL (PsySH) with the full framework booted');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!class_exists(\Psy\Shell::class)) {
            $output->writeln('<error>psy/psysh is not installed. Run: composer require --dev psy/psysh</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Taphra Tinker — type exit to quit.</info>');
        $output->writeln('');

        $config = new \Psy\Configuration([
            'startupMessage' => $this->startupMessage(),
        ]);

        // Pre-load helper functions into the REPL scope
        $shell = new \Psy\Shell($config);
        $shell->setScopeVariables($this->scopeVariables());

        // Execute helper function definitions as startup code
        $shell->addInput($this->helperDefinitions(), true);

        $shell->run();

        return Command::SUCCESS;
    }

    private function startupMessage(): string
    {
        $app = defined('APP_HANDLE') ? APP_HANDLE : 'Taphra';
        return "<info>$app — all framework classes available. Try: ds('Users'), config('app.name')</info>";
    }

    private function scopeVariables(): array
    {
        $vars = [];

        if (class_exists(\Taphra\Config::class)) {
            try {
                $vars['config'] = fn(string $key, $default = null) => \Taphra\Config::get($key, $default);
            } catch (\Throwable $e) {
                // ignore
            }
        }

        return $vars;
    }

    private function helperDefinitions(): string
    {
        return <<<'PHP'
function ds(string $name) {
    $class = $name . 'DataStore';
    if (!class_exists($class)) {
        throw new \InvalidArgumentException("DataStore class '$class' not found.");
    }
    return new $class();
}
function config(string $key, $default = null) {
    return \Taphra\Config::get($key, $default);
}
PHP;
    }
}
