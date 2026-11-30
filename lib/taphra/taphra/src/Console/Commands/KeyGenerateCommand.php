<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `php taphra key:generate [--force]`
 *
 * Generates a cryptographically random APP_SECRET_KEY and writes it to .env.
 */
#[AsCommand(name: 'key:generate')]
class KeyGenerateCommand extends Command
{
    protected static $defaultName = 'key:generate';

    /**
     * Declare the --force option.
     */
    protected function configure(): void
    {
        $this
            ->setDescription('Generate a new application secret key and write it to .env')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Overwrite existing key without prompting');
    }

    /**
     * Write a new random APP_SECRET_KEY (64 hex characters) to .env in ROOT_PATH,
     * or in the working directory when ROOT_PATH is not defined. An existing key is
     * kept unless --force is given. Warns when .gitignore does not mention .env.
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $key = bin2hex(random_bytes(32)); // 64-char hex string

        $envPath = defined('ROOT_PATH') ? ROOT_PATH . DIRECTORY_SEPARATOR . '.env' : '.env';

        $content = '';
        $keyExists = false;

        if (file_exists($envPath)) {
            $content = file_get_contents($envPath);
            $keyExists = (bool) preg_match('/^APP_SECRET_KEY=/m', $content);
        }

        if ($keyExists && !$input->getOption('force')) {
            $output->writeln('<comment>APP_SECRET_KEY already exists in .env. Use --force to overwrite.</comment>');
            return Command::SUCCESS;
        }

        if ($keyExists) {
            $content = preg_replace('/^APP_SECRET_KEY=.*/m', "APP_SECRET_KEY=$key", $content);
        } else {
            $content .= (str_ends_with($content, "\n") || $content === '' ? '' : "\n")
                . "APP_SECRET_KEY=$key\n";
        }

        file_put_contents($envPath, $content);

        $output->writeln("<info>Application key generated.</info>");
        $output->writeln("  Key: <comment>$key</comment>");
        $output->writeln("  Written to: <comment>$envPath</comment>");

        // Warn if .env is not in .gitignore
        $gitignorePath = defined('ROOT_PATH')
            ? ROOT_PATH . DIRECTORY_SEPARATOR . '.gitignore'
            : '.gitignore';

        if (file_exists($gitignorePath)) {
            $gitignore = file_get_contents($gitignorePath);
            if (strpos($gitignore, '.env') === false) {
                $output->writeln('<error>Warning: .env is not in .gitignore: do not commit your secret key!</error>');
            }
        }

        return Command::SUCCESS;
    }
}
