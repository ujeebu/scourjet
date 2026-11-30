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
 * Adds a MySQL service when a databases.yml connection is of type mysql, and
 * a Redis service when app.yml caches or keeps sessions in Redis.
 *
 * The pair is for development: the app is published on 127.0.0.1 only, the
 * database and Redis are reachable from the app container only, and the
 * database password is DB_PASSWORD in .env (written with a random value when
 * missing), which docker compose reads; it never goes in docker-compose.yml.
 */
#[AsCommand(name: 'make:dockerfile')]
class MakeDockerfileCommand extends Command
{
    protected static $defaultName = 'make:dockerfile';

    /**
     * Set the command description.
     */
    protected function configure(): void
    {
        $this->setDescription('Generate Dockerfile and docker-compose.yml for this app');
    }

    /**
     * Write Dockerfile and docker-compose.yml in ROOT_PATH (and .dockerignore when
     * it is missing) for local development, based on what the app config uses.
     * When MySQL is used, .env first gets a DB_PASSWORD if it has none. Fails when
     * ROOT_PATH is not defined or either file already exists.
     */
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
        $appName   = defined('APP_HANDLE') ? APP_HANDLE : 'taphra-app';

        if ($useMySQL && !$this->ensureDatabasePassword(ROOT_PATH . DIRECTORY_SEPARATOR . '.env', $output)) {
            return Command::FAILURE;
        }

        // Write Dockerfile
        file_put_contents($dockerfile, $this->buildDockerfile($useMySQL));
        $output->writeln("<info>Created:</info> $dockerfile");

        // Write docker-compose.yml
        file_put_contents($composeFile, $this->buildCompose($appName, $useMySQL, $useRedis));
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

    /**
     * Whether to add a MySQL service: true when a databases.yml connection is of
     * type mysql (MySQL or MariaDB). No database config, a config error, or no
     * connection of that type gives false.
     *
     * @param array<mixed>|null $databases  Connections to look at (name to config, or mode
     *                                      sections holding them); null reads the databases config.
     */
    private function detectMySQL(?array $databases = null): bool
    {
        $dbs = $databases;
        if ($dbs === null) {
            try {
                $dbs = Config::get('databases');
            } catch (\Throwable $e) {
                return false;
            }
        }
        if (!is_array($dbs)) {
            return false;
        }
        foreach ($dbs as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            // A connection, or a mode section (dev:, prod:) that holds connections.
            $connections = isset($entry['type']) || isset($entry['driver']) ? [$entry] : $entry;
            foreach ($connections as $conn) {
                $type = is_array($conn) ? strtolower((string) ($conn['type'] ?? $conn['driver'] ?? '')) : '';
                if (str_contains($type, 'mysql') || str_contains($type, 'mariadb')) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * Whether the cache or the session uses Redis (app.caching.method or
     * app.session.method is 'redis').
     */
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

    /**
     * Make sure .env has a DB_PASSWORD: keep the one it has, else write a
     * random one (the file is created when missing, readable by its owner
     * only).
     */
    private function ensureDatabasePassword(string $envFile, OutputInterface $output): bool
    {
        $content = is_file($envFile) ? (string) file_get_contents($envFile) : '';
        if (preg_match('/^DB_PASSWORD=\S/m', $content) === 1) {
            $output->writeln('<info>Database password:</info> DB_PASSWORD from .env');
            return true;
        }
        $line = 'DB_PASSWORD=' . bin2hex(random_bytes(16));
        if (preg_match('/^DB_PASSWORD=.*$/m', $content) === 1) {
            $content = (string) preg_replace('/^DB_PASSWORD=.*$/m', $line, $content, 1);
        } else {
            $content .= ($content !== '' && !str_ends_with($content, "\n") ? "\n" : '') . $line . "\n";
        }
        if (file_put_contents($envFile, $content) === false) {
            $output->writeln("<error>Could not write DB_PASSWORD to $envFile</error>");
            return false;
        }
        @chmod($envFile, 0600);
        $output->writeln("<info>Database password:</info> a random DB_PASSWORD written to $envFile");
        return true;
    }

    /**
     * Development Dockerfile: PHP 8.2 CLI with Composer, serving app/Static/ on
     * port 8080, with the pdo_mysql extension when $useMySQL is true.
     */
    private function buildDockerfile(bool $useMySQL): string
    {
        $extensions = $useMySQL ? "\n    && docker-php-ext-install pdo pdo_mysql \\" : '';

        return <<<DOCKER
# Development image. Without APP_ENV the app runs in production mode; the
# docker-compose.yml next to it sets APP_ENV=dev and publishes the port on
# 127.0.0.1 only. In production serve app/Static/ with Apache, nginx +
# PHP-FPM or FrankenPHP.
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

    /**
     * docker-compose.yml for development: the app on 127.0.0.1:8080 (composer
     * install, then migrations when MySQL is used, then the PHP server), plus the
     * MySQL and Redis services when used, neither with a published port.
     */
    private function buildCompose(string $appName, bool $useMySQL, bool $useRedis): string
    {
        $services     = '';
        $dependsLines = '';
        $volumeNames  = "  vendor:\n";

        if ($useMySQL) {
            // No published port: the app reaches it as host "db". The root
            // password is random and unused; the app's user takes
            // DB_PASSWORD from .env (docker compose reads that file).
            $services .= <<<YAML

  db:
    image: mysql:8.0
    environment:
      MYSQL_RANDOM_ROOT_PASSWORD: "yes"
      MYSQL_DATABASE: {$appName}
      MYSQL_USER: app
      MYSQL_PASSWORD: "\${DB_PASSWORD:?set DB_PASSWORD in .env}"
    volumes:
      - db_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "localhost"]
      interval: 5s
      timeout: 5s
      retries: 10
YAML;
            $dependsLines .= "\n      db:\n        condition: service_healthy";
            $volumeNames  .= "  db_data:\n";
        }

        if ($useRedis) {
            // No published port: Redis has no password here.
            $services .= <<<YAML

  redis:
    image: redis:7-alpine
YAML;
            $dependsLines .= "\n      redis:\n        condition: service_started";
        }

        $dependsBlock = $dependsLines
            ? "\n    depends_on:{$dependsLines}"
            : '';

        $migrateStep = $useMySQL ? "\n             php taphra migrate &&" : '';

        return <<<YAML
# Development setup: http://127.0.0.1:8080 (published on this machine only).
services:
  app:
    build: .
    working_dir: /app
    volumes:
      - .:/app
      - vendor:/app/vendor
    # Inside the container the server listens on all interfaces so this
    # mapping can reach it.
    ports:
      - "127.0.0.1:8080:8080"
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

    /**
     * Contents of .dockerignore: git data, .env, vendor/, logs, caches and
     * node_modules.
     */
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
