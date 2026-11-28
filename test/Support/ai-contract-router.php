<?php
/**
 * Stand-ins of the AI APIs for the adapters' contract tests (test/SelfHosted/Contract), on php -S: the first path segment
 * names the scenario, the rest is the API's own path (Anthropic /v1/messages, OpenAI and an OpenAI-compatible endpoint
 * /v1/chat/completions, /v1/models). Scenarios: ok (a JSON answer of the request's schema: {"answer": "ok"}), empty (no
 * content), prose (text that is no JSON), auth (401), throttle1 (429 with Retry-After: 1 once, then ok), throttle (429
 * always), server (500), slow (answers after 3 seconds), invalid (400), refusal (a declined answer), newparams (OpenAI's
 * current models: max_tokens and a non-default temperature refused with a 400 each). Each request is
 * counted (SJ_CONTRACT_DIR/hits-<scenario>) and kept (SJ_CONTRACT_DIR/requests.jsonl: scenario, path, model, auth).
 */
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
$parts = explode('/', ltrim($path, '/'), 2);
$scenario = $parts[0] ?? '';
$api = '/' . ($parts[1] ?? '');
$dir = (string) getenv('SJ_CONTRACT_DIR');
$req = json_decode((string) file_get_contents('php://input'), true);
$req = is_array($req) ? $req : [];
$hits = (int) @file_get_contents($dir . '/hits-' . $scenario) + 1;
@file_put_contents($dir . '/hits-' . $scenario, (string) $hits);
@file_put_contents($dir . '/requests.jsonl', json_encode(['scenario' => $scenario, 'path' => $api, 'model' => $req['model'] ?? null,
    'auth' => isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['HTTP_X_API_KEY']), 'format' => $req['response_format']['type'] ?? null]) . "\n", FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');

$anthropic = str_ends_with($api, '/messages');
if (str_ends_with($api, '/models')) {
    echo json_encode(['object' => 'list', 'data' => [['id' => 'model-a'], ['id' => 'model-b']]]);
    return;
}
$fail = static function (int $status, string $message, array $headers = []): void {
    http_response_code($status);
    foreach ($headers as $h) { header($h); }
    echo json_encode(['error' => ['type' => 'error', 'message' => $message]]);
};
switch ($scenario) {
    case 'auth': $fail(401, 'invalid api key'); return;
    case 'invalid': $fail(400, 'model not found'); return;
    case 'server': $fail(500, 'internal error'); return;
    case 'throttle': $fail(429, 'rate limited', ['Retry-After: 30']); return;
    case 'throttle1': if ($hits === 1) { $fail(429, 'rate limited', ['Retry-After: 1']); return; } break;
    case 'slow': sleep(3); break;
    // Like OpenAI's API on its current models: max_tokens is refused for max_completion_tokens, and a temperature other than
    // the default is refused, each with its own 400 (the client must adapt, once an address has said so, never loop).
    case 'newparams':
        if (array_key_exists('max_tokens', $req)) { $fail(400, "Unsupported parameter: 'max_tokens' is not supported with this model. Use 'max_completion_tokens' instead."); return; }
        if (isset($req['temperature']) && (float) $req['temperature'] !== 1.0) { $fail(400, "Unsupported value: 'temperature' does not support " . $req['temperature'] . " with this model. Only the default (1) value is supported."); return; }
        break;
}
$content = match ($scenario) { 'empty' => '', 'prose' => 'Sure! Here are the rows you asked for.', 'refusal' => '', default => '{"answer":"ok"}' };
$model = (string) ($req['model'] ?? 'model-a');
if ($anthropic) {
    $schema = null;
    foreach ((array) ($req['tools'] ?? []) as $t) { if (($t['name'] ?? '') === '__json_output__') { $schema = true; } }
    $blocks = $scenario === 'refusal' ? [] : ($schema && $content !== '' && $content[0] === '{'
        ? [['type' => 'tool_use', 'id' => 'toolu_1', 'name' => '__json_output__', 'input' => json_decode($content, true)]] : [['type' => 'text', 'text' => $content]]);
    echo json_encode(['id' => 'msg_1', 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'content' => $blocks,
        'stop_reason' => $scenario === 'refusal' ? 'refusal' : ($schema && $blocks !== [] && $blocks[0]['type'] === 'tool_use' ? 'tool_use' : 'end_turn'),
        'usage' => ['input_tokens' => 1000, 'output_tokens' => 100]]);
    return;
}
echo json_encode(['id' => 'chatcmpl-1', 'object' => 'chat.completion', 'model' => $model,
    'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content] + ($scenario === 'refusal' ? ['refusal' => 'I cannot help with that.'] : []),
        'finish_reason' => 'stop']],
    'usage' => ['prompt_tokens' => 1000, 'completion_tokens' => 100]]);
