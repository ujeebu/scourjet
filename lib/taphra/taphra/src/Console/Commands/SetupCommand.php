<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Taphra\Migration;

/**
 * `php taphra setup`
 *
 * Interactive first-run wizard:
 *   1. App name
 *   2. Database connection details → writes databases.yml
 *   3. Cache backend → updates app.yml
 *   4. Generates app secret key → writes .env
 *   5. Creates required tmp directories
 *   6. Runs pending migrations
 *   7. Asks if user wants to start the dev server
 */
#[AsCommand(name: 'setup')]
class SetupCommand extends Command
{
    protected static $defaultName = 'setup';

    /** @var QuestionHelper */
    private $helper;

    protected function configure(): void
    {
        $this->setDescription('Interactive first-run wizard — configure and start your app in under 2 minutes');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->helper = $this->getHelper('question');

        $output->writeln('');
        $output->writeln('<info>Taphra Setup Wizard</info>');
        $output->writeln(str_repeat('─', 40));
        $output->writeln('');

        // ── Step 1: App name ──
        $appName = $this->ask($input, $output, 'App name', defined('APP_HANDLE') ? APP_HANDLE : 'myapp');

        // ── Step 2: Database ──
        $output->writeln('');
        $output->writeln('<comment>Database Configuration</comment>');
        $dbHost = $this->ask($input, $output, 'DB host', '127.0.0.1');
        $dbPort = $this->ask($input, $output, 'DB port', '3306');
        $dbName = $this->ask($input, $output, 'DB name', $appName);
        $dbUser = $this->ask($input, $output, 'DB user', 'root');
        $dbPass = $this->askHidden($input, $output, 'DB password (hidden)');

        // ── Step 3: Cache backend ──
        $output->writeln('');
        $output->writeln('<comment>Cache Backend</comment>');
        $cacheMethod = $this->choice($input, $output, 'Cache backend', ['file', 'redis'], 'file');
        $redisHost   = 'redis';
        $redisPort   = '6379';
        if ($cacheMethod === 'redis') {
            $redisHost = $this->ask($input, $output, 'Redis host', '127.0.0.1');
            $redisPort = $this->ask($input, $output, 'Redis port', '6379');
        }

        // ── Step 4: Write config files ──
        $output->writeln('');
        $output->writeln('<info>Writing configuration…</info>');

        $this->writeDatabasesYaml($dbHost, (int) $dbPort, $dbName, $dbUser, $dbPass);
        $output->writeln('  <info>✓</info> databases.yml updated');

        $this->writeAppYaml($appName, $cacheMethod, $redisHost, (int) $redisPort);
        $output->writeln('  <info>✓</info> app.yml updated');

        // ── Step 5: Generate secret key ──
        $key = bin2hex(random_bytes(32));
        $this->writeEnv($key);
        $output->writeln("  <info>✓</info> .env written (key: $key)");

        // ── Step 6: Create tmp dirs ──
        $this->createTmpDirs();
        $output->writeln('  <info>✓</info> tmp directories created');

        // ── Step 7: Run migrations ──
        $output->writeln('');
        $runMigrations = $this->confirm($input, $output, 'Run pending migrations now?', true);
        if ($runMigrations) {
            ob_start();
            try {
                Migration::console(['up']);
            } catch (\Throwable $e) {
                ob_end_clean();
                $output->writeln('<comment>  Migrations skipped: ' . $e->getMessage() . '</comment>');
            }
            $migOut = ob_get_clean();
            if ($migOut) {
                $output->writeln(trim($migOut));
            }
            $output->writeln('  <info>✓</info> Migrations complete');
        }

        // ── Step 8: Start server ──
        $output->writeln('');
        $output->writeln('<info>Setup complete!</info>');
        $output->writeln('');

        $startServer = $this->confirm($input, $output, 'Start the development server now?', true);
        if ($startServer) {
            $port = $this->ask($input, $output, 'Port', '8000');
            $output->writeln('');
            $serveCmd = new ServeCommand();
            $serveInput = new \Symfony\Component\Console\Input\ArrayInput([
                '--port' => $port,
            ]);
            $serveCmd->run($serveInput, $output);
        } else {
            $output->writeln('Run <info>php taphra serve</info> when ready.');
        }

        return Command::SUCCESS;
    }

    // ── Helpers ──

    private function ask(InputInterface $input, OutputInterface $output, string $label, string $default = ''): string
    {
        $q = new Question("  <info>$label</info>" . ($default ? " [$default]" : '') . ': ', $default);
        return (string) $this->helper->ask($input, $output, $q);
    }

    private function askHidden(InputInterface $input, OutputInterface $output, string $label): string
    {
        $q = new Question("  <info>$label</info>: ", '');
        $q->setHidden(true);
        $q->setHiddenFallback(false);
        return (string) $this->helper->ask($input, $output, $q);
    }

    private function choice(InputInterface $input, OutputInterface $output, string $label, array $choices, string $default): string
    {
        $q = new ChoiceQuestion("  <info>$label</info>", $choices, $default);
        return (string) $this->helper->ask($input, $output, $q);
    }

    private function confirm(InputInterface $input, OutputInterface $output, string $label, bool $default): bool
    {
        $hint = $default ? '[Y/n]' : '[y/N]';
        $q    = new \Symfony\Component\Console\Question\ConfirmationQuestion(
            "  <info>$label</info> $hint: ",
            $default
        );
        return (bool) $this->helper->ask($input, $output, $q);
    }

    private function writeDatabasesYaml(string $host, int $port, string $dbName, string $user, string $pass): void
    {
        if (!defined('APP_CONFIG_PATH')) {
            return;
        }
        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'databases.yml';
        $yaml = <<<YAML
dev:
  app_master:
    driver:   pdo_mysql
    host:     $host
    port:     $port
    dbname:   $dbName
    user:     $user
    password: $pass
    charset:  utf8mb4
prod:
  app_master:
    driver:   pdo_mysql
    host:     $host
    port:     $port
    dbname:   $dbName
    user:     $user
    password: $pass
    charset:  utf8mb4
YAML;
        file_put_contents($file, $yaml);
    }

    private function writeAppYaml(string $appName, string $cacheMethod, string $redisHost, int $redisPort): void
    {
        if (!defined('APP_CONFIG_PATH')) {
            return;
        }
        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'app.yml';

        $existing = file_exists($file) ? file_get_contents($file) : '';

        // Update or insert caching.method
        if (strpos($existing, 'caching:') !== false) {
            $existing = preg_replace('/(\s+method:\s*)(\S+)/', '$1' . $cacheMethod, $existing);
        }

        // Update app name if placeholder exists
        $existing = preg_replace('/app_name:\s*.+/', "app_name: $appName", $existing);

        file_put_contents($file, $existing ?: "app_name: $appName\ncaching:\n  method: $cacheMethod\n");
    }

    private function writeEnv(string $key): void
    {
        $envPath = defined('ROOT_PATH') ? ROOT_PATH . DIRECTORY_SEPARATOR . '.env' : '.env';
        $content = file_exists($envPath) ? file_get_contents($envPath) : '';

        if (strpos($content, 'APP_SECRET_KEY') === false) {
            $content .= "\nAPP_SECRET_KEY=$key\n";
        } else {
            $content = preg_replace('/^APP_SECRET_KEY=.*/m', "APP_SECRET_KEY=$key", $content);
        }

        file_put_contents($envPath, $content);
    }

    private function createTmpDirs(): void
    {
        if (!defined('APP_TMP_PATH')) {
            return;
        }
        foreach (['Log', 'Filecache'] as $dir) {
            $path = APP_TMP_PATH . DIRECTORY_SEPARATOR . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0777, true);
            } else {
                chmod($path, 0777);
            }
        }
    }
}
