<?php
/**
 * A child process of NoNetworkTest and GuardFixtureCases: a script a test starts, as a worker or a
 * bin script would be, that calls out three ways. Each call is caught here; the guard refuses it
 * before it leaves the process and writes it to the run's refusal log. Prints what each call met.
 *
 *   php child.php <app root>
 */
require $argv[1] . '/vendor/autoload.php';

$met = [];
$try = static function (string $kind, callable $call) use (&$met): void {
    try { $call(); $met[$kind] = 'no refusal'; } catch (\Throwable $e) { $met[$kind] = get_class($e); }
};
// A provider client's transport (Ujeebu's, Serper's, ScraperAPI's).
$try('transport', static fn() => (new \App\Lib\Harvester\Http\CurlHttpTransport(5, 5))->get('https://api.ujeebu.com/scrape?url=https%3A%2F%2Fexample.com'));
// Taphra's AI client (self-hosted ScourJet's): its curl_exec, guarded from the process's start (prepend.php).
$try('ai_client', static fn() => (new \Taphra\Ai\AnthropicProvider(['api_key' => 'sk-ant-api03-not-a-real-key', 'model' => 'claude-haiku-4-5']))
    ->complete([['role' => 'user', 'content' => 'hi']]));
// A URL read through PHP's stream wrappers.
$try('stream', static fn() => file_get_contents('https://api.openai.com/v1/models'));
echo json_encode(['met' => $met, 'guard' => getenv('SJ_NO_NETWORK') === '1']), "\n";
