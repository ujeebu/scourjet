<?php
namespace Taphra\Console;

/**
 * Composer post-install script for the taphra/skeleton package.
 *
 * Invoked automatically by Composer after `composer create-project taphra/skeleton`:
 *
 *   "scripts": {
 *       "post-create-project-cmd": ["Taphra\\Console\\PostInstallScript::run"]
 *   }
 *
 * Steps performed:
 *   1. Copy .env.example → .env (if .env absent)
 *   2. Generate APP_SECRET_KEY and write to .env
 *   3. Create app/tmp/Log and app/tmp/Filecache directories
 *   4. Print getting-started instructions
 */
class PostInstallScript
{
    /**
     * Copy .env.example to .env when .env is missing, write a new APP_SECRET_KEY
     * (replacing any existing one), and create Log and Filecache in each existing
     * <folder>/tmp next to vendor/. Then print how to start the app.
     */
    public static function run(\Composer\Script\Event $event): void
    {
        $io      = $event->getIO();
        $rootDir = dirname($event->getComposer()->getConfig()->get('vendor-dir'));

        $io->write('');
        $io->write('<info>Taphra post-install setup…</info>');

        // 1. Copy .env.example → .env
        $envExample = $rootDir . DIRECTORY_SEPARATOR . '.env.example';
        $envFile    = $rootDir . DIRECTORY_SEPARATOR . '.env';

        if (!file_exists($envFile) && file_exists($envExample)) {
            copy($envExample, $envFile);
            $io->write('  ✓ .env created from .env.example');
        }

        // 2. Generate APP_SECRET_KEY
        $key     = bin2hex(random_bytes(32));
        $content = file_exists($envFile) ? (string) file_get_contents($envFile) : '';
        file_put_contents($envFile, PostInstall::withSecretKey($content, $key));
        $io->write('  ✓ APP_SECRET_KEY generated');

        // 3. Create tmp directories
        // Determine app dir (assumes single-app layout: app/ next to vendor/)
        foreach (glob($rootDir . DIRECTORY_SEPARATOR . '*/tmp') as $tmpDir) {
            foreach (['Log', 'Filecache'] as $sub) {
                $path = $tmpDir . DIRECTORY_SEPARATOR . $sub;
                if (!is_dir($path)) {
                    mkdir($path, 0755, true);
                }
            }
        }
        $io->write('  ✓ tmp directories created');

        // 4. Done
        $io->write('');
        $io->write('<info>Setup complete!</info>');
        $io->write('  Run: <comment>php taphra serve</comment> to start your app.');
        $io->write('  Or:  <comment>php taphra setup</comment> for the interactive wizard.');
        $io->write('');
    }
}
