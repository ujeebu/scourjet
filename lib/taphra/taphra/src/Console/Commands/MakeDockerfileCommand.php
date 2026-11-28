<?php
namespace Taphra\Console\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Config;

/**
 * `php taphra make:dockerfile`
 *
 * Generates a Dockerfile + docker-compose.yml tailored to the app config.
 * Detects DB type, Redis usage, and queue type from databases.yml / app.yml.
 */
#[AsCommand(name: 'make:dockerfile')]
class MakeDockerfileCommand extends Command
{
    protected static $defaultName = 'make:dockerfile';

    protected function configure(): void
    {
        $this->setDescription('Generate Dockerfile and docker-compose.yml for this app');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!defined('ROOT_PATH')) {
            $output->writeln('<error>ROOT_PATH is not defined.</error>');
            return Command::FAILURE;
        }

        $dockerfile      = ROOT_PATH . DIRECTORY_SEPARATOR . 'Dockerfile';
        $composeFile     = ROOT_PATH . DIRECTORY_SEPARATOR . 'docker-compose.yml';
        $dockerignore    = ROOT_PATH . DIRECTORY_SEPARATOR . '.dockerignore';

        foreach ([$dockerfile, $composeFile] as $f) {
            if (file_exists($f)) {
                $output->writeln("<error>File already exists: $f</error>");
                $output->writeln('Delete existing Docker files first, then re-run.');
                return Command::FAILURE;
            }
        }

        // Detect stack from config
        $useMySQL  = $this->detectMySQL();
        $useRedis  = $this->detectRedis();
        $useQueue  = $this->detectQueue();
        $appName   = defined('APP_HANDLE') ? APP_HANDLE : 'taphra-app';

        // Write Dockerfile
        file_put_contents($dockerfile, $this->buildDockerfile($useMySQL));
        $output->writeln("<info>Created:</info> $dockerfile");

        // Write docker-compose.yml
        file_put_contents($composeFile, $this->buildCompose($appName, $useMySQL, $useRedis, $useQueue));
        $output->writeln("<info>Created:</info> $composeFile");

        // Write .dockerignore
        if (!file_exists($dockerignore)) {
            file_put_contents($dockerignore, $this->buildDockerignore());
            $output->writeln("<info>Created:</info> $dockerignore");
        }

        $output->writeln('');
        $output->writeln('Start with: <info>docker-compose up --build</info>');

        return Command::SUCCESS;
    }

    private function detectMySQL(): bool
    {
        try {
            $dbs = Config::get('databases');
            if (!is_array($dbs)) {
                return true; // assume MySQL if no config
            }
            foreach ($dbs as $env => $connections) {
                if (!is_array($connections)) {
                    continue;
                }
                foreach ($connections as $conn) {
                    if (isset($conn['driver']) && strpos($conn['driver'], 'mysql') !== false) {
                        return true;
                    }
                }
            }
        } catch (\Throwable $e) {
            // silently skip
        }
        return true;
    }

    private function detectRedis(): bool
    {
        try {
            $cache = Config::get('app.caching.method');
            if ($cache === 'redis') {
                return true;
            }
            $session = Config::get('app.session.method');
            if ($session === 'redis') {
                return true;
            }
        } catch (\Throwable $e) {
            // silently skip
        }
        return false;
    }

    private function detectQueue(): bool
    {
        try {
            $q = Config::get('app.queue.type');
            return !empty($q);
        } catch (\Throwable $e) {
            return false;
        }
    }

    private function buildDockerfile(bool $useMySQL): string
    {
        $extensions = $useMySQL ? "\n    && docker-php-ext-install pdo pdo_mysql \\" : '';

        return <<<DOCKER
FROM php:8.2-cli

WORKDIR /app

RUN apt-get update \\
    && apt-get install -y --no-install-recommends unzip git \\{$extensions}
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

EXPOSE 8080

CMD ["php", "-S", "0.0.0.0:8080", "-t", "app/Static"]
DOCKER;
    }

    private function buildCompose(string $appName, bool $useMySQL, bool $useRedis, bool $useQueue): string
    {
        $services     = '';
        $dependsLines = '';
        $volumeNames  = "  vendor:\n";

        if ($useMySQL) {
            $services .= <<<YAML

  db:
    image: mysql:8.0
    environment:
      MYSQL_ROOT_PASSWORD: secret
      MYSQL_DATABASE: {$appName}
      MYSQL_USER: app
      MYSQL_PASSWORD: secret
    ports:
      - "3306:3306"
    volumes:
      - db_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "localhost", "-psecret"]
      interval: 5s
      timeout: 5s
      retries: 10
YAML;
            $dependsLines .= "\n      db:\n        condition: service_healthy";
            $volumeNames  .= "  db_data:\n";
        }

        if ($useRedis) {
            $services .= <<<YAML

  redis:
    image: redis:7-alpine
    ports:
      - "6379:6379"
YAML;
            $dependsLines .= "\n      - redis";
        }

        $dependsBlock = $dependsLines
            ? "\n    depends_on:{$dependsLines}"
            : '';

        $migrateStep = $useMySQL ? "\n             php taphra migrate &&" : '';

        return <<<YAML
services:
  app:
    build: .
    working_dir: /app
    volumes:
      - .:/app
      - vendor:/app/vendor
    ports:
      - "8080:8080"
    environment:
      APP_ENV: dev
    command: >
      sh -c "composer install --no-interaction --prefer-dist &&{$migrateStep}
             php -S 0.0.0.0:8080 -t app/Static"{$dependsBlock}
{$services}

volumes:
{$volumeNames}
YAML;
    }

    private function buildDockerignore(): string
    {
        return <<<TXT
.git
.env
vendor/
app/tmp/logs/
app/tmp/cache/
app/tmp/Filecache/
node_modules/
*.log
TXT;
    }
}
