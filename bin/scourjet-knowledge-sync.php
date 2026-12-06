<?php
/**
 * Sync Ujeebu's site/recipe knowledge base: the public feeds (no credentials), or, with UJEEBU_RECIPES_FEED_SECRET in the
 * environment or the SCOURJET_ENV_FILE file, Ujeebu's internal feeds that carry the recipe URL patterns and search
 * templates (KnowledgeSync::INTERNAL_FEEDS).
 *
 * Usage: php bin/scourjet-knowledge-sync.php <storageDir>   write a new versioned copy under <storageDir>/knowledge/ujeebu
 *        php bin/scourjet-knowledge-sync.php --bundle       refresh the bundled snapshot in app/Config/knowledge/ujeebu
 */
require __DIR__ . '/../vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/scourjet-knowledge-sync.php');   // SCOURJET_ENV_FILE, when set (on the server: the feed secret)

use App\Lib\Harvester\Http\CurlHttpTransport;
use App\Lib\Harvester\Knowledge\KnowledgeSync;

$bundleDir = __DIR__ . '/../app/Config/knowledge/ujeebu';
$arg = $argv[1] ?? '';
if ($arg === '') {
    fwrite(STDERR, "usage: php bin/scourjet-knowledge-sync.php <storageDir> | --bundle\n");
    exit(1);
}
$http = new CurlHttpTransport(120);

if ($arg === '--bundle') {
    try {
        $id = KnowledgeSync::writeBundle($bundleDir, $http);
    } catch (\Throwable $e) {
        fwrite(STDERR, 'bundle failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
    fwrite(STDOUT, "bundled snapshot {$id} written to {$bundleDir}\n");
    exit(0);
}

$res = KnowledgeSync::run(rtrim($arg, '/') . '/knowledge/ujeebu', $http, $bundleDir);
if (!$res['ok']) {
    fwrite(STDERR, 'knowledge sync failed (previous copy kept): ' . $res['error'] . "\n");
    exit(1);
}
fwrite(STDOUT, 'knowledge synced: ' . $res['version'] . ' (' . (KnowledgeSync::secret() !== '' ? 'internal' : 'public') . ' feeds) ' . json_encode($res['changes']) . "\n");
