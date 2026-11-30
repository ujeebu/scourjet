<?php
namespace Taphra\Console;

use Symfony\Component\Console\Application as SymfonyApplication;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Console\Output\ConsoleOutput;
use Taphra\Console\Commands\LegacyMigrationCommand;
use Taphra\Console\Commands\TinkerCommand;
use Taphra\Console\Commands\ServeCommand;
use Taphra\Console\Commands\KeyGenerateCommand;
use Taphra\Console\Commands\CacheClearCommand;
use Taphra\Console\Commands\RouteListCommand;
use Taphra\Console\Commands\MigrateCommand;
use Taphra\Console\Commands\MigrateActionCommand;
use Taphra\Console\Commands\QueueWorkCommand;
use Taphra\Console\Commands\QueueFailedCommand;
use Taphra\Console\Commands\ScheduleRunCommand;
use Taphra\Console\Commands\ScheduleListCommand;
use Taphra\Console\Commands\MakeControllerCommand;
use Taphra\Console\Commands\MakeProviderCommand;
use Taphra\Console\Commands\MakeModelCommand;
use Taphra\Console\Commands\MakeDatastoreCommand;
use Taphra\Console\Commands\MakeMigrationCommand;
use Taphra\Console\Commands\MakeMiddlewareCommand;
use Taphra\Console\Commands\MakeTestCommand;
use Taphra\Console\Commands\MakeConsoleCommand;
use Taphra\Console\Commands\MakeHelperCommand;
use Taphra\Console\Commands\MakeToolCommand;
use Taphra\Console\Commands\MakePromptCommand;
use Taphra\Console\Commands\MakeDockerfileCommand;
use Taphra\Console\Commands\DebugRequestCommand;
use Taphra\Console\Commands\MigrateDiffCommand;
use Taphra\Console\Commands\QueueListenCommand;
use Taphra\Console\Commands\OptimizeCommand;
use Taphra\Console\Commands\OptimizeClearCommand;
use Taphra\Console\Commands\SetupCommand;
use Taphra\Console\Commands\McpServeCommand;
use Taphra\Console\Commands\LangScanCommand;
use Taphra\Console\Commands\MakeAuthCommand;
use Taphra\Console\Commands\MakeApiResourceCommand;
use Taphra\Console\Commands\RouteOpenApiCommand;
use Taphra\Console\Commands\MakePolicyCommand;
use Taphra\Console\Commands\MakeSeederCommand;
use Taphra\Console\Commands\MakeFactoryCommand;
use Taphra\Console\Commands\DbSeedCommand;
use Taphra\Console\Commands\MakeCrudCommand;
use Taphra\Console\Commands\MakeMcpCommand;
use Taphra\Console\Commands\AiBuildCommand;
use Taphra\Console\Commands\AiFixCommand;
use Taphra\Console\Commands\AiRollbackCommand;
use Taphra\Console\Commands\MakeCommandCommand;
use Taphra\Console\Commands\MakeHandlerCommand;

class Application extends SymfonyApplication
{
    const VERSION = '1.0.0';

    /**
     * Register the built-in commands, then the app's commands from app/Console/,
     * then the commands of the service providers.
     */
    public function __construct()
    {
        parent::__construct('Taphra', self::VERSION);
        $this->registerBuiltinCommands();
        $this->discoverAppCommands();
        $this->registerProviderCommands();
    }

    /**
     * Boot the service providers and add the commands they declare
     * (ServiceProvider::commands(), the billing:* commands for example).
     * The container gets this application as 'console'. A provider that fails
     * to boot is reported, and the built-in commands stay usable.
     */
    private function registerProviderCommands(): void
    {
        if (!class_exists(\Taphra\Framework::class)) {
            return;
        }
        try {
            $container = \Taphra\Framework::getInstance()->getContainer();
            if (!$container->has('console')) {
                $container->instance('console', $this);
            }
            foreach (\Taphra\ProviderLoader::providers() as $provider) {
                $commands = array_filter($provider->commands(), static fn($c) => $c instanceof \Symfony\Component\Console\Command\Command);
                $this->addNamedCommands(array_values($commands));
            }
        } catch (\Throwable $e) {
            fwrite(STDERR, 'A service provider failed to boot: ' . $e->getMessage() . PHP_EOL);
        }
    }

    /**
     * Boot and run the application (replaces Console::run()).
     */
    public static function boot(): self
    {
        return new static();
    }

    /**
     * Add the commands that ship with the framework, and the taphra/dev commands
     * when that package is installed.
     */
    private function registerBuiltinCommands(): void
    {
        $this->addNamedCommands([
            // Legacy wrappers (BC)
            new LegacyMigrationCommand(),

            // Modern commands
            new TinkerCommand(),
            new ServeCommand(),
            new KeyGenerateCommand(),
            new CacheClearCommand(),
            new RouteListCommand(),
            new MigrateCommand(),
            ...MigrateActionCommand::all(),
            new QueueWorkCommand(),
            new QueueFailedCommand(),
            new ScheduleRunCommand(),
            new ScheduleListCommand(),

            // make:* generators
            new MakeControllerCommand(),
            new MakeProviderCommand(),
            new MakeModelCommand(),
            new MakeDatastoreCommand(),
            new MakeMigrationCommand(),
            new MakeMiddlewareCommand(),
            new MakeTestCommand(),
            new MakeConsoleCommand(),
            new MakeHelperCommand(),
            new MakeToolCommand(),
            new MakePromptCommand(),
            new MakeDockerfileCommand(),
            new MakeCommandCommand(),
            new MakeHandlerCommand(),

            // Debug / introspection
            new DebugRequestCommand(),
            new MigrateDiffCommand(),

            // Queue
            new QueueListenCommand(),

            // Optimize
            new OptimizeCommand(),
            new OptimizeClearCommand(),

            // Setup wizard
            new SetupCommand(),

            // MCP server
            new McpServeCommand(),

            // Localisation
            new LangScanCommand(),

            // Frontend / API
            new MakeAuthCommand(),
            new MakeApiResourceCommand(),
            new RouteOpenApiCommand(),

            // Authorization
            new MakePolicyCommand(),

            // Seeders & factories
            new MakeSeederCommand(),
            new MakeFactoryCommand(),
            new DbSeedCommand(),

            // CRUD scaffold
            new MakeCrudCommand(),

            // MCP controller scaffold
            new MakeMcpCommand(),

            // AI app builder + fixer + rollback
            new AiBuildCommand(),
            new AiFixCommand(),
            new AiRollbackCommand(),
        ]);

        $this->registerDevCommands();
    }

    /**
     * Register commands from taphra/dev (require-dev only).
     * Uses class_exists so the app boots cleanly in production without the package.
     */
    private function registerDevCommands(): void
    {
        $devCommands = [
            'Taphra\\Dev\\Commands\\UpgradePrepCommand',
            'Taphra\\Dev\\Commands\\UpgradeCheckCommand',
        ];

        foreach ($devCommands as $class) {
            if (class_exists($class)) {
                $this->addNamedCommands([new $class()]);
            }
        }
    }

    /**
     * Add commands, naming the ones written for older Symfony Console versions.
     *
     * Symfony Console 7 no longer reads the static $defaultName and
     * $defaultDescription properties, and refuses a command without a name.
     * Commands that still declare them (app commands made by an older
     * make:console, for example) get their name and description from them.
     *
     * @param list<\Symfony\Component\Console\Command\Command> $commands
     */
    private function addNamedCommands(array $commands): void
    {
        foreach ($commands as $command) {
            self::applyLegacyName($command);
        }
        $this->addCommands($commands);
    }

    /**
     * Copy a static $defaultName / $defaultDescription onto a command that has
     * no name or description of its own.
     */
    public static function applyLegacyName(\Symfony\Component\Console\Command\Command $command): void
    {
        $class = new \ReflectionClass($command);
        if ((string) $command->getName() === '' && $class->hasProperty('defaultName')) {
            $prop = $class->getProperty('defaultName');
            if ($prop->isStatic() && is_string($name = $prop->getValue()) && $name !== '') {
                $command->setName($name);
            }
        }
        if ($command->getDescription() === '' && $class->hasProperty('defaultDescription')) {
            $prop = $class->getProperty('defaultDescription');
            if ($prop->isStatic() && is_string($desc = $prop->getValue()) && $desc !== '') {
                $command->setDescription($desc);
            }
        }
    }

    /**
     * Auto-discover and register commands from app/Console/.
     * Any class file in APP_PATH/Console/ that extends Taphra\Console\Command
     * is registered automatically.
     */
    private function discoverAppCommands(): void
    {
        if (!defined('APP_PATH')) {
            return;
        }

        $consolePath = APP_PATH . DIRECTORY_SEPARATOR . 'Console';
        if (!is_dir($consolePath)) {
            return;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';

        foreach (glob($consolePath . DIRECTORY_SEPARATOR . '*.php') as $file) {
            $shortName = basename($file, '.php');

            // PSR-4: try namespaced class first (no require_once needed).
            $resolvedClass = null;
            if ($ns) {
                $fqn = $ns . '\\Console\\' . $shortName;
                if (class_exists($fqn) && is_subclass_of($fqn, Command::class)) {
                    $resolvedClass = $fqn;
                }
            }

            // Fall back to bare class name (pre-namespace apps).
            if ($resolvedClass === null) {
                require_once $file;
                if (class_exists($shortName) && is_subclass_of($shortName, Command::class)) {
                    $resolvedClass = $shortName;
                }
            }

            if ($resolvedClass !== null) {
                $this->addNamedCommands([new $resolvedClass()]);
            }
        }
    }
}
