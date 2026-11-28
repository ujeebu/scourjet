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
    public static function run(Event $event): void
    {
        $io   = $event->getIO();
        $root = getcwd();

        $io->write('');
        $io->write('<info>Taphra</info> — post-install setup');
        $io->write(str_repeat('─', 40));

        // ── Secret key ────────────────────────────────────────────────────────
        $envPath = $root . '/.env';
        $key     = bin2hex(random_bytes(32));
        $content = file_exists($envPath) ? file_get_contents($envPath) : '';

        if (str_contains($content, 'APP_SECRET_KEY')) {
            $content = preg_replace('/^APP_SECRET_KEY=.*/m', "APP_SECRET_KEY=$key", $content);
        } else {
            $content .= "APP_SECRET_KEY=$key\n";
        }
        file_put_contents($envPath, $content);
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
        $io->write('  Configure your database in <comment>app/Config/databases.yml</comment>');
        $io->write('  Run <comment>php taphra setup</comment>    — first-run wizard (DB, cache, migrations)');
        $io->write('  Run <comment>php taphra serve</comment>    — development server on :8080');
        $io->write('');
    }
}
