<?php
/**
 * Child process of PageMemoryTest: reads every page named on the command line the way a pass
 * checks it (trace check, stub check, the page's layout for attribution) and prints what it took:
 * the peak memory and what the per-page memos keep.
 *
 *   php -d memory_limit=128M read_pages.php <autoload> <page file> [<page file>...]
 *
 * A page file is the page's HTML; its first line is its address.
 */
require $argv[1];

use App\Lib\Harvester\Attribution\PageLayout;
use App\Lib\Harvester\Read\Traceability;

$types = ['name' => 'string', 'phone' => 'phone', 'email' => 'email', 'site' => 'url'];
$traced = [];
foreach (array_slice($argv, 2) as $file) {
    $raw = (string) file_get_contents($file);
    $nl = strpos($raw, "\n");
    $url = substr($raw, 0, (int) $nl);
    $body = substr($raw, (int) $nl + 1);
    unset($raw);
    $values = ['name' => 'Northwind Ledger Channel', 'phone' => '+1 415 555 0199', 'email' => 'hello@northwind.example', 'site' => 'https://northwind.example'];
    $traced[basename($file)] = Traceability::untraced($values, $types, 'name', $body);
    Traceability::isStub($body);
    $layout = PageLayout::of($body, $url);
    $layout->positions('phone', $values['phone']);
    $layout->nameSpans($values['name']);
    unset($layout, $body);
}
echo json_encode([
    'peak' => memory_get_peak_usage(),
    'trace_kept' => Traceability::keptBytes(),
    'layout_kept' => PageLayout::keptBytes(),
    'untraced' => $traced,
]), "\n";
