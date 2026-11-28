<?php
/**
 * A stand-in for the models sidecar (deploy/models) on php -S, for HttpModelsClientTest: canned answers in the sidecar's
 * shapes. A text "__busy__" answers 503 busy, "__bad__" 400, "__slow__" waits 3 seconds first. Each request's body is
 * written to the file SJ_MODELS_ECHO names, for the test to read what it was sent.
 */
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$body = json_decode((string) file_get_contents('php://input'), true) ?: [];
$texts = array_values((array) ($body['texts'] ?? $body['documents'] ?? []));
if (is_string(getenv('SJ_MODELS_ECHO')) && getenv('SJ_MODELS_ECHO') !== '') { file_put_contents((string) getenv('SJ_MODELS_ECHO'), json_encode($body)); }
header('Content-Type: application/json');
$answer = static function (int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data);
};
if (in_array('__slow__', $texts, true)) { sleep(3); }
if (in_array('__busy__', $texts, true)) { $answer(503, ['error' => 'busy', 'message' => '17 requests in line']); return; }
if (in_array('__bad__', $texts, true)) { $answer(400, ['error' => 'too_many', 'message' => 'at most 2 texts a request']); return; }
$echo = ['model' => 'stand-in', 'ms' => 1.0];
switch ($path) {
    case '/health':
        $answer(200, ['ready' => true]);
        return;
    case '/embed':
        $answer(200, $echo + ['dim' => 2, 'vectors' => array_map(static fn(int $i): array => [$i % 2 === 0 ? 1.0 : 0.0, $i % 2 === 0 ? 0.0 : 1.0], array_keys($texts))]);
        return;
    case '/rerank':
        $answer(200, $echo + ['scores' => array_map(static fn(int $i): float => 1 / ($i + 1), array_keys($texts))]);
        return;
    case '/gliner':
        $answer(200, $echo + ['results' => array_map(static fn(string $t): array => ['entities' => ['company' => [['text' => strtok($t, ' '), 'start' => 0, 'end' => strlen((string) strtok($t, ' ')), 'confidence' => 0.9]]]], $texts)]);
        return;
}
$answer(404, ['error' => 'not_found']);
