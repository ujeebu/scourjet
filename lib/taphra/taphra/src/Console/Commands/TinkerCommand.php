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
 */
#[AsCommand(name: 'tinker')]
class TinkerCommand extends Command
{
    protected static $defaultName = 'tinker';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('Open an interactive REPL (PsySH) with the full framework booted');
    }

    /**
     * Open a PsySH shell with the ds() and config() helpers defined and $config in
     * scope, and block until the user exits. Fails when psy/psysh is not installed.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!class_exists(\Psy\Shell::class)) {
            $output->writeln('<error>psy/psysh is not installed. Run: composer require --dev psy/psysh</error>');
            return Command::FAILURE;
        }

        $output->writeln('<info>Taphra Tinker. Type exit to quit.</info>');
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

    /**
     * Greeting shown when the shell starts, with the app name (APP_HANDLE) when it
     * is defined.
     */
    private function startupMessage(): string
    {
        $app = defined('APP_HANDLE') ? APP_HANDLE : 'Taphra';
        return "<info>$app: all framework classes are available. Try: ds('Users'), config('app.name')</info>";
    }

    /**
     * Variables set in the shell: $config, a closure that reads a config value.
     *
     * @return array<string, \Closure>
     */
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

    /**
     * PHP code run when the shell starts. It defines ds('Users') (a new
     * UsersDataStore, looked up in the app's DataStores namespace first) and
     * config(), each only when no function of that name exists yet.
     */
    private function helperDefinitions(): string
    {
        return <<<'PHP'
if (!function_exists('ds')) {
    function ds(string $name) {
        $class = $name . 'DataStore';
        $ns    = defined('APP_NAMESPACE') ? (string) APP_NAMESPACE : '';
        if ($ns !== '' && class_exists($ns . '\\DataStores\\' . $class)) {
            $class = $ns . '\\DataStores\\' . $class;
        } elseif (!class_exists($class)) {
            throw new \InvalidArgumentException("DataStore class '$class' not found.");
        }
        return new $class();
    }
}
if (!function_exists('config')) {
    function config(string $key, $default = null) {
        return \Taphra\Config::get($key, $default);
    }
}
PHP;
    }
}
