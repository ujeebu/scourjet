<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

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

    protected function configure(): void
    {
        $this
            ->setDescription('Scaffold an authorization policy in app/Policies/')
            ->addArgument('name', InputArgument::REQUIRED, 'Resource name (e.g. Post → PostPolicy)')
            ->addOption('plain', null, InputOption::VALUE_NONE, 'Generate an empty policy without default ability methods');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('APP_PATH')) {
            $output->writeln('<error>APP_PATH is not defined. Run from the app root.</error>');
            return Command::FAILURE;
        }

        $name      = ucfirst($input->getArgument('name'));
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

    private function stub(string $name, string $className, string $ns = ''): string
    {
        $lcName = lcfirst($name);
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
    public function before(\$user)
    {
        // Example: admins pass everything
        // if (isset(\$user['role']) && \$user['role'] === 'admin') {
        //     return true;
        // }
        return null;
    }

    /** Anyone may view a {$lcName}. */
    public function view(\$user, array \${$lcName}): bool
    {
        return true;
    }

    /** Only authenticated users may create. */
    public function create(\$user): bool
    {
        return \$user !== null;
    }

    /** Only the owner may update. */
    public function update(\$user, array \${$lcName}): bool
    {
        return isset(\$user['id']) && \$user['id'] === \${$lcName}['user_id'];
    }

    /** Only the owner may delete. */
    public function delete(\$user, array \${$lcName}): bool
    {
        return isset(\$user['id']) && \$user['id'] === \${$lcName}['user_id'];
    }
}
PHP;
    }

    private function plainStub(string $name, string $className, string $ns = ''): string
    {
        $nsDecl = $ns ? "namespace {$ns}\\Policies;\n\n" : '';

        return <<<PHP
<?php
{$nsDecl}
use Taphra\Auth\Policy;

class {$className} extends Policy
{
    public function before(\$user)
    {
        return null;
    }
}
PHP;
    }
}
