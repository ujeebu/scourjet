<?php
/**
 * A pass ending, for a browser test with its page open: after $delayMs, two rows of one clinic (one name, one phone, read on
 * two sites) are saved as a pass saves rows, then the look for duplicates after a pass is made (DuplicateCheck), as the
 * worker makes it before the pass is folded.
 *
 *   php test/Support/dupes-writer.php <storage> <datasetId> <delayMs>
 */
[$_, $storage, $datasetId, $delayMs] = $argv + [null, '', '', '500'];
require dirname(__DIR__) . '/bootstrap.php';

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory};

usleep(max(0, (int) $delayMs) * 1000);
$repo = new FileRowRepository($storage . '/rows');
foreach (['dir-a.example', 'dir-b.example'] as $host) {
    $id = RunService::newRowId();
    $repo->saveWithNextRev(new DatasetRow($id, $datasetId, 2, ['name' => 'Clinique Atlas', 'phone' => '+212 522 12 34 56'],
        ['host' => $host, 'url' => 'https://' . $host . '/c/' . $id], [], 80, 'pending', null, $id));
}
RunServiceFactory::fileBacked($storage)->duplicateCheck()->afterPass($datasetId);
