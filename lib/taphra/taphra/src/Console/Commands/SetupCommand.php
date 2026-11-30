<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ChoiceQuestion;
use Symfony\Component\Console\Question\Question;
use Symfony\Component\Yaml\Yaml;
use Taphra\Console\PostInstall;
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

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('Interactive first-run wizard: configure and start your app in under 2 minutes');
    }

    /**
     * Ask for the app name, database details and cache backend, write
     * databases.yml, app.yml and a new APP_SECRET_KEY in .env, and create the tmp
     * folders. Then offer to run the migrations and to start the dev server.
     * Always returns SUCCESS; a failed migration is only reported.
     */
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
            $this->migrateStep($output);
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

    /**
     * Ask for a value without echoing it (for passwords); '' when nothing is
     * typed. When the terminal cannot hide input, the question throws instead of
     * showing what is typed.
     */
    private function askHidden(InputInterface $input, OutputInterface $output, string $label): string
    {
        $q = new Question("  <info>$label</info>: ", '');
        $q->setHidden(true);
        $q->setHiddenFallback(false);
        return (string) $this->helper->ask($input, $output, $q);
    }

    /**
     * Ask the user to pick one of $choices; $default is the answer when the user
     * just presses Enter.
     */
    private function choice(InputInterface $input, OutputInterface $output, string $label, array $choices, string $default): string
    {
        $q = new ChoiceQuestion("  <info>$label</info>", $choices, $default);
        return (string) $this->helper->ask($input, $output, $q);
    }

    /**
     * Ask a yes/no question; $default is the answer when the user just presses
     * Enter.
     */
    private function confirm(InputInterface $input, OutputInterface $output, string $label, bool $default): bool
    {
        $hint = $default ? '[Y/n]' : '[y/N]';
        $q    = new \Symfony\Component\Console\Question\ConfirmationQuestion(
            "  <info>$label</info> $hint: ",
            $default
        );
        return (bool) $this->helper->ask($input, $output, $q);
    }

    /**
     * Replace databases.yml with databasesYaml() built from the given details.
     * Does nothing when APP_CONFIG_PATH is not defined.
     */
    private function writeDatabasesYaml(string $host, int $port, string $dbName, string $user, string $pass): void
    {
        if (!defined('APP_CONFIG_PATH')) {
            return;
        }
        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'databases.yml';
        file_put_contents($file, self::databasesYaml($host, $port, $dbName, $user, $pass));
    }

    /**
     * databases.yml with one MySQL connection, app_master, in the all: section
     * (every mode). Each value is quoted as YAML needs, so a password with # or
     * ": " in it is kept as typed.
     */
    private static function databasesYaml(string $host, int $port, string $dbName, string $user, string $pass): string
    {
        [$host, $dbName, $user, $pass] = array_map(static fn (string $v): string => Yaml::dump($v), [$host, $dbName, $user, $pass]);

        return <<<YAML
# Written by php taphra setup.
all:
  app_master:
    type:     mysql
    host:     $host
    port:     $port
    name:     $dbName
    user:     $user
    password: $pass
    charset:  utf8mb4

YAML;
    }

    /**
     * Write appYaml() of the current app.yml back to the file. Does nothing when
     * APP_CONFIG_PATH is not defined.
     */
    private function writeAppYaml(string $appName, string $cacheMethod, string $redisHost, int $redisPort): void
    {
        if (!defined('APP_CONFIG_PATH')) {
            return;
        }
        $file = APP_CONFIG_PATH . DIRECTORY_SEPARATOR . 'app.yml';

        $existing = file_exists($file) ? (string) file_get_contents($file) : '';
        file_put_contents($file, self::appYaml($existing, $appName, $cacheMethod, $redisHost, $redisPort));
    }

    /**
     * $existing (the text of app.yml) with the top-level app_name and the
     * caching settings set: caching.method, and for Redis caching.servers with
     * the given host and port. No other key changes, comments are kept, and a
     * missing caching block is added to the all: section (made when missing).
     * Values are quoted as YAML needs.
     */
    private static function appYaml(string $existing, string $appName, string $cacheMethod, string $redisHost, int $redisPort): string
    {
        $lines = $existing === '' ? [] : explode("\n", rtrim($existing, "\n"));

        $nameLine = 'app_name: ' . Yaml::dump($appName);
        $at = self::findLine($lines, '/^app_name:/');
        if ($at === null) {
            array_unshift($lines, $nameLine);
        } else {
            $lines[$at] = $nameLine;
        }

        $settings = ['method: ' . Yaml::dump($cacheMethod)];
        if ($cacheMethod === 'redis') {
            array_push($settings, 'servers:', '  main:', '    host: ' . Yaml::dump($redisHost), '    port: ' . $redisPort);
        }

        $c = self::findLine($lines, '/^\s*caching:\s*(#.*)?$/');
        if ($c === null) {
            $block = array_merge(['  caching:'], array_map(static fn (string $l): string => '    ' . $l, $settings));
            $all   = self::findLine($lines, '/^all:\s*(#.*)?$/');
            if ($all === null) {
                array_push($lines, 'all:', ...$block);
            } else {
                array_splice($lines, $all + 1, 0, $block);
            }
            return implode("\n", $lines) . "\n";
        }

        // The caching block runs until the next line indented no deeper than
        // "caching:". Its method: and (for Redis) servers: entries are replaced;
        // every other line of it is kept as it is.
        $indent = strlen($lines[$c]) - strlen(ltrim($lines[$c]));
        $child  = null;
        $skip   = null;
        $keep   = [];
        for ($j = $c + 1; $j < count($lines); $j++) {
            $line = $lines[$j];
            if (trim($line) === '') {
                $keep[] = $line;
                continue;
            }
            $ind = strlen($line) - strlen(ltrim($line));
            if ($ind <= $indent) {
                break;
            }
            if ($skip !== null && $ind > $skip) {
                continue; // inside a replaced entry
            }
            $skip      = null;
            $isComment = str_starts_with(ltrim($line), '#');
            if (!$isComment) {
                $child ??= $ind;
            }
            if (!$isComment && $ind === $child && preg_match('/^\s*(method|servers):/', $line, $m) === 1
                && ($m[1] === 'method' || $cacheMethod === 'redis')) {
                $skip = $ind;
                continue;
            }
            $keep[] = $line;
        }
        $pad   = str_repeat(' ', $child ?? $indent + 2);
        $block = array_merge(array_map(static fn (string $l): string => $pad . $l, $settings), $keep);
        array_splice($lines, $c + 1, $j - $c - 1, $block);

        return implode("\n", $lines) . "\n";
    }

    /**
     * Index of the first line matching $pattern, or null when none does.
     *
     * @param array<int, string> $lines
     */
    private static function findLine(array $lines, string $pattern): ?int
    {
        foreach ($lines as $i => $line) {
            if (preg_match($pattern, $line) === 1) {
                return $i;
            }
        }
        return null;
    }

    /**
     * Set APP_SECRET_KEY in .env (in ROOT_PATH, else the working directory):
     * the APP_SECRET_KEY= line gets the new value, or one is added when there
     * is none (see PostInstall::withSecretKey()).
     */
    private function writeEnv(string $key): void
    {
        $envPath = defined('ROOT_PATH') ? ROOT_PATH . DIRECTORY_SEPARATOR . '.env' : '.env';
        $content = file_exists($envPath) ? (string) file_get_contents($envPath) : '';

        file_put_contents($envPath, PostInstall::withSecretKey($content, $key));
    }

    /**
     * Run the pending migrations and print what they printed, then either that
     * they are complete or why they were skipped. Only the output buffers opened
     * from here are closed, so a buffer the caller holds stays open.
     *
     * @return bool true when the migrations ran without an exception.
     */
    private function migrateStep(OutputInterface $output): bool
    {
        $level = ob_get_level();
        ob_start();
        $error = null;
        try {
            $this->runMigrations();
        } catch (\Throwable $e) {
            $error = $e;
        }
        $printed = '';
        while (ob_get_level() > $level) {
            $printed = (string) ob_get_clean() . $printed;
        }

        if (trim($printed) !== '') {
            $output->writeln(trim($printed));
        }
        if ($error !== null) {
            $output->writeln('<comment>  Migrations skipped: ' . $error->getMessage() . '</comment>');
            return false;
        }
        $output->writeln('  <info>✓</info> Migrations complete');
        return true;
    }

    /**
     * Run the pending migrations (Migration::console up). Tests replace it.
     */
    protected function runMigrations(): void
    {
        Migration::console(['up']);
    }

    /**
     * Create the Log and Filecache folders in APP_TMP_PATH, or make existing ones
     * writable by everyone (0777). Does nothing when APP_TMP_PATH is not defined.
     */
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
