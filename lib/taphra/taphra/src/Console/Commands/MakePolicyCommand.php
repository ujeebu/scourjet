<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Console\GeneratorInput;

/**
 * `php taphra make:policy <Name>`
 *
 * Scaffolds a Policy class in app/Policies/<Name>Policy.php.
 *
 * By default generates view/create/update/delete ability methods.
 * Use --plain to generate an empty policy.
 *
 * Example:
 *   php taphra make:policy Post        → app/Policies/PostPolicy.php
 *   php taphra make:policy Post --plain
 */
#[AsCommand(name: 'make:policy')]
class MakePolicyCommand extends Command
{
    protected static $defaultName = 'make:policy';

    /**
     * Declare the name argument (without the Policy suffix) and the --plain flag.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold an authorization policy in app/Policies/')
            ->addArgument('name', InputArgument::REQUIRED, 'Resource name (e.g. Post → PostPolicy)')
            ->addOption('plain', null, InputOption::VALUE_NONE, 'Generate an empty policy without default ability methods');
    }

    /**
     * Write app/Policies/<Name>Policy.php, with the default abilities or, with
     * --plain, an empty policy, and print how to use it in a controller. Fails when
     * the file exists; an invalid name returns INVALID.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst((string) $input->getArgument('name'));
        if (!GeneratorInput::isClassName($name)) {
            $output->writeln(GeneratorInput::classNameError($name));
            return Command::INVALID;
        }
        $className = $name . 'Policy';
        $plain     = (bool) $input->getOption('plain');
        $dir       = APP_PATH . DIRECTORY_SEPARATOR . 'Policies';
        $file      = $dir . DIRECTORY_SEPARATOR . $className . '.php';

        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (file_exists($file)) {
            $output->writeln("<error>Policy already exists: {$file}</error>");
            return Command::FAILURE;
        }

        $ns = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        file_put_contents($file, $plain ? $this->plainStub($name, $className, $ns) : $this->stub($name, $className, $ns));
        $output->writeln("<info>Policy created:</info> {$file}");
        $output->writeln('');
        $output->writeln('Use in a controller:');
        $output->writeln("  <comment>\$this->authorize('update', '{$name}', \$record);</comment>   // throws 403");
        $output->writeln("  <comment>\$this->can('delete', '{$name}', \$record);</comment>         // returns bool");

        return Command::SUCCESS;
    }

    /**
     * Source of the default policy: before() falls through, anyone may view,
     * signed-in users may create, and only the owner (the record's user_id) may
     * update or delete. The record parameter is named after the resource
     * ($post for Post), or $record when that name is taken ($user) or not
     * allowed ($this).
     */
    private function stub(string $name, string $className, string $ns = ''): string
    {
        $lcName = lcfirst($name);
        $var    = in_array($lcName, ['user', 'this'], true) ? 'record' : $lcName;
        $nsDecl = $ns ? "namespace {$ns}\\Policies;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}
use Taphra\Auth\Policy;

class {$className} extends Policy
{
    /**
     * Called before any ability. Return true to grant all, false to deny all,
     * or null to fall through to the individual ability method.
     */
    public function before(mixed \$user): ?bool
    {
        // Example: admins pass everything
        // if (isset(\$user['role']) && \$user['role'] === 'admin') {
        //     return true;
        // }
        return null;
    }

    /** Anyone may view a {$lcName}. */
    public function view(mixed \$user, mixed \${$var}): bool
    {
        return true;
    }

    /** Only authenticated users may create. */
    public function create(mixed \$user): bool
    {
        return \$user !== null;
    }

    /** Only the owner may update. */
    public function update(mixed \$user, mixed \${$var}): bool
    {
        return \$this->owns(\$user, \${$var});
    }

    /** Only the owner may delete. */
    public function delete(mixed \$user, mixed \${$var}): bool
    {
        return \$this->owns(\$user, \${$var});
    }

    /**
     * True when \${$var}['user_id'] is the user's id. The record may be an
     * array or a DataStoreRow; ids are compared as strings because a database
     * may return them as strings and a JWT as integers.
     */
    private function owns(mixed \$user, mixed \${$var}): bool
    {
        \$userId  = \$user['id'] ?? null;
        \$ownerId = \${$var}['user_id'] ?? null;
        return \$userId !== null && \$ownerId !== null && (string) \$userId === (string) \$ownerId;
    }
}

PHP;
    }

    /**
     * Source of an empty policy: only a before() that falls through.
     */
    private function plainStub(string $name, string $className, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\Policies;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}
use Taphra\Auth\Policy;

class {$className} extends Policy
{
    public function before(mixed \$user): ?bool
    {
        return null;
    }
}

PHP;
    }
}
