<?php
namespace Taphra\Console;

use Composer\Script\Event;

/**
 * Composer post-create-project-cmd handler.
 *
 * Runs automatically after `composer create-project taphra/<template> <name>`.
 * Referenced in each template's composer.json:
 *
 *   "scripts": {
 *       "post-create-project-cmd": "Taphra\\Console\\PostInstall::run"
 *   }
 */
class PostInstall
{
    /**
     * Write a new APP_SECRET_KEY to .env (replacing any existing one, creating the
     * file if needed), create app/tmp/Log and app/tmp/Filecache with mode 0777,
     * and print the next steps. Paths are relative to the current directory,
     * which Composer sets to the new project's root.
     */
    public static function run(Event $event): void
    {
        $io   = $event->getIO();
        $root = getcwd();

        $io->write('');
        $io->write('<info>Taphra</info> post-install setup');
        $io->write(str_repeat('─', 40));

        // ── Secret key ────────────────────────────────────────────────────────
        $envPath = $root . '/.env';
        $key     = bin2hex(random_bytes(32));
        $content = file_exists($envPath) ? (string) file_get_contents($envPath) : '';
        file_put_contents($envPath, self::withSecretKey($content, $key));
        $io->write('  <info>✓</info> Secret key written to .env');

        // ── Tmp directories ───────────────────────────────────────────────────
        // 0777 so the web process can write regardless of which user ran Composer
        foreach (['app/tmp/Log', 'app/tmp/Filecache'] as $dir) {
            $path = $root . '/' . $dir;
            if (!is_dir($path)) {
                mkdir($path, 0777, true);
            } else {
                chmod($path, 0777);
            }
        }
        $io->write('  <info>✓</info> Temporary directories created (writable)');

        // ── Next steps ────────────────────────────────────────────────────────
        $io->write('');
        $io->write('<info>Done!</info> Next steps:');
        $io->write('');
        $io->write('  Run <comment>php taphra serve</comment>    development server on http://127.0.0.1:8000');
        $io->write('  Run <comment>php taphra setup</comment>    optional wizard: database, cache, migrations');
        $io->write('  Databases and Redis are opt-in: see <comment>app/Config/databases.yml</comment> and <comment>app/Config/app.yml</comment>');
        $io->write('');
    }

    /**
     * $envContent with APP_SECRET_KEY set to $key. Every APP_SECRET_KEY= line
     * gets the new value; when there is no such line (a comment that only
     * mentions the name does not count), one is added at the end.
     */
    public static function withSecretKey(string $envContent, string $key): string
    {
        $line = 'APP_SECRET_KEY=' . $key;
        if (preg_match('/^APP_SECRET_KEY=/m', $envContent) === 1) {
            return (string) preg_replace_callback('/^APP_SECRET_KEY=.*/m', static fn (): string => $line, $envContent);
        }
        $separator = $envContent === '' || str_ends_with($envContent, "\n") ? '' : "\n";
        return $envContent . $separator . $line . "\n";
    }
}
