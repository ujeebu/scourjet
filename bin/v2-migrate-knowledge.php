<?php
/**
 * Imports what v1 learned per site into the engine's database (read-only on v1's file), or, with --source-memory, the
 * engine v2 file memory of a storage into the source map (read-only on its files; Engine\Store\SourceMapImport).
 *
 *   php bin/v2-migrate-knowledge.php [--dry-run] [--rules=<path>]
 *   php bin/v2-migrate-knowledge.php --source-memory [--dry-run] [--storage=<dir>]
 *
 * --rules defaults to storage/scourjet/knowledge/rules.json under the repo root; --storage to SCOURJET_STORAGE, else
 * storage/scourjet under the repo root. The target database is SCOURJET_V2_DB, else the one of the app's mode (db.json);
 * it is created when missing (Db::ensure: its name must start with scourjet_) and its schema migrated, also with
 * --dry-run. --dry-run counts and writes no rows. A family the source map holds already is left as it is, so a second
 * run changes nothing.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
\App\Lib\Production\EnvFile::loadOrExit('bin/v2-migrate-knowledge.php');   // SCOURJET_ENV_FILE, when set (a server keeps the database password there)

use App\Lib\Engine\Store\Db;
use App\Lib\Engine\Store\KnowledgeStore;
use App\Lib\Engine\Store\Schema;
use App\Lib\Engine\Store\SourceMapImport;
use App\Lib\Engine\Store\V1KnowledgeImport;

$opt = getopt('', ['dry-run', 'rules:', 'source-memory', 'storage:']);
$rules = is_string($opt['rules'] ?? null) && $opt['rules'] !== '' ? $opt['rules'] : dirname(__DIR__) . '/storage/scourjet/knowledge/rules.json';
$storage = is_string($opt['storage'] ?? null) && $opt['storage'] !== '' ? $opt['storage']
    : ((is_string(getenv('SCOURJET_STORAGE')) && getenv('SCOURJET_STORAGE') !== '') ? (string) getenv('SCOURJET_STORAGE') : dirname(__DIR__) . '/storage/scourjet');
$dry = array_key_exists('dry-run', $opt);
$memory = array_key_exists('source-memory', $opt);

try {
    if (($problem = Db::problem()) !== null) {
        throw new RuntimeException($problem);
    }
    $db = Db::ensure(Db::databaseName());
    Schema::migrate($db);
    $r = $memory ? SourceMapImport::run($storage, $db, $dry) : V1KnowledgeImport::run($rules, new KnowledgeStore($db), $dry);
} catch (Throwable $e) {
    fwrite(STDERR, 'Import failed: ' . $e->getMessage() . "\n");
    exit(1);
}

if ($memory) {
    echo ($dry ? 'Dry run, nothing written. ' : '') . "Files {$r['files']} · families {$r['families']} · already in the map {$r['kept']} · skipped {$r['skipped']}\n";
    exit(0);
}
echo ($dry ? 'Dry run, nothing written. ' : '') . "Hosts {$r['hosts']} · extractors {$r['extractors']} · source rows {$r['source_rows']} · skipped {$r['skipped']}\n";
echo 'Not imported: ' . implode(', ', V1KnowledgeImport::NOT_IMPORTED) . "\n";
