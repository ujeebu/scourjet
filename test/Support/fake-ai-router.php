<?php
/**
 * A stand-in for the three AI APIs a self-hosted install can use, on php -S (test/Support/FakeAi.php starts it), each answered
 * in its own wire format, as the real API answers:
 *  - Anthropic Messages (POST /v1/messages): a structured answer as the __json_output__ tool's call, a completion as text;
 *    usage in input_tokens and output_tokens; the model named;
 *  - OpenAI Chat Completions (POST /v1/chat/completions): the answer as the message's content, finish_reason stop; usage in
 *    prompt_tokens and completion_tokens (with a cached part); the model named;
 *  - Ollama chat (POST /api/chat): the answer as message.content, done with done_reason stop; prompt_eval_count and
 *    eval_count; and GET /api/tags, the models it has.
 *
 * What it answers comes from the answer book (the JSON file SJ_FAKE_AI_BOOK names): a list of rules, the first whose `has`
 * strings all appear in the request's text (its system prompt and messages) and whose `keys` are all top-level properties
 * of the answer's schema, when it names them; its `answer` (an object for a structured answer, a string for a completion).
 * No rule: a structured request gets an answer of its schema's shape that says nothing (empty lists and strings, false, 0,
 * null where the schema allows it), a completion "OK". Every request is kept, one JSON line each, in SJ_FAKE_AI_LOG: the
 * API, the model, the schema's top-level properties, the text's first 300 characters and the rule that answered.
 */
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
header('Content-Type: application/json');
$api = match (true) {
    str_ends_with($path, '/v1/messages') => 'anthropic',
    str_ends_with($path, '/v1/chat/completions') => 'openai',
    str_ends_with($path, '/api/chat') => 'ollama',
    str_ends_with($path, '/api/tags') => 'tags',
    default => '',
};
if ($api === 'tags') {
    echo json_encode(['models' => [['name' => 'fake-local:latest'], ['name' => (string) (getenv('SJ_FAKE_AI_LOCAL_MODEL') ?: 'qwen3.5:9b')]]]);
    return;
}
if ($api === '' || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(404);
    echo json_encode(['error' => ['message' => 'not found']]);
    return;
}
$req = json_decode((string) file_get_contents('php://input'), true);
$req = is_array($req) ? $req : [];

// The request's text and its answer's schema, as each API carries them.
$text = $api === 'anthropic' ? (is_string($req['system'] ?? null) ? $req['system'] : json_encode($req['system'] ?? '')) . "\n" : '';
foreach ((array) ($req['messages'] ?? []) as $m) {
    $text .= (is_string($m['content'] ?? null) ? $m['content'] : json_encode($m['content'] ?? '')) . "\n";
}
$schema = null;
if ($api === 'anthropic') {
    foreach ((array) ($req['tools'] ?? []) as $t) {
        if (($t['name'] ?? '') === '__json_output__') { $schema = (array) ($t['input_schema'] ?? []); }
    }
} elseif ($api === 'openai') {
    $schema = isset($req['response_format']['json_schema']['schema']) ? (array) $req['response_format']['json_schema']['schema'] : null;
} else {
    $schema = is_array($req['format'] ?? null) ? $req['format'] : null;
}
$keys = $schema !== null ? array_map('strval', array_keys((array) ($schema['properties'] ?? []))) : [];

/** An answer of $s's shape that says nothing. */
$shape = static function (array $s) use (&$shape) {
    $type = $s['type'] ?? null;
    if (is_array($type)) { return in_array('null', $type, true) ? null : $shape(['type' => $type[0]] + $s); }
    if (isset($s['enum']) && is_array($s['enum']) && $s['enum'] !== []) { return $s['enum'][0]; }
    if (isset($s['anyOf'][0]) && is_array($s['anyOf'][0])) { return $shape($s['anyOf'][0]); }
    if ($type === 'object' || isset($s['properties'])) {
        $o = [];
        foreach ((array) ($s['properties'] ?? []) as $k => $p) {
            if (in_array($k, (array) ($s['required'] ?? array_keys((array) $s['properties'])), true)) { $o[$k] = $shape((array) $p); }
        }
        return (object) $o;
    }
    return match ($type) { 'array' => [], 'string' => '', 'integer', 'number' => 0, 'boolean' => false, default => null };
};

$answer = null;
$rule = -1;
$book = json_decode((string) @file_get_contents((string) getenv('SJ_FAKE_AI_BOOK')), true);
foreach (is_array($book) ? $book : [] as $i => $r) {
    $has = (array) ($r['has'] ?? []);
    $want = (array) ($r['keys'] ?? []);
    if ($schema === null && is_array($r['answer'] ?? null)) { continue; }
    if ($schema !== null && !is_array($r['answer'] ?? null)) { continue; }
    $ok = array_reduce($has, static fn(bool $c, $h): bool => $c && str_contains($text, (string) $h), true)
        && array_diff(array_map('strval', $want), $keys) === [];
    if ($ok) { $answer = $r['answer']; $rule = $i; break; }
}
$answer ??= $schema !== null ? $shape($schema) : 'OK';
$content = is_string($answer) ? $answer : (string) json_encode($answer, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$model = (string) ($req['model'] ?? '');
$in = max(1, intdiv(strlen($text), 4));
$out = max(1, intdiv(strlen($content), 4));

if (($log = (string) getenv('SJ_FAKE_AI_LOG')) !== '') {
    file_put_contents($log, json_encode(['api' => $api, 'path' => $path, 'model' => $model, 'keys' => $keys, 'rule' => $rule, 'text' => mb_substr($text, 0, 300),
        'sent' => array_keys($req), 'auth' => isset($_SERVER['HTTP_AUTHORIZATION']) || isset($_SERVER['HTTP_X_API_KEY']),
        'response_format' => $req['response_format']['type'] ?? null]) . "\n", FILE_APPEND | LOCK_EX);
}

echo json_encode(match ($api) {
    'anthropic' => ['id' => 'msg_fake', 'type' => 'message', 'role' => 'assistant', 'model' => $model,
        'content' => $schema !== null ? [['type' => 'tool_use', 'id' => 'toolu_fake', 'name' => '__json_output__', 'input' => is_string($answer) ? new stdClass() : $answer]]
            : [['type' => 'text', 'text' => $content]],
        'stop_reason' => $schema !== null ? 'tool_use' : 'end_turn', 'usage' => ['input_tokens' => $in, 'output_tokens' => $out]],
    'openai' => ['id' => 'chatcmpl-fake', 'object' => 'chat.completion', 'model' => $model,
        'choices' => [['index' => 0, 'message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'stop']],
        'usage' => ['prompt_tokens' => $in, 'completion_tokens' => $out, 'prompt_tokens_details' => ['cached_tokens' => 0]]],
    default => ['model' => $model, 'message' => ['role' => 'assistant', 'content' => $content], 'done' => true, 'done_reason' => 'stop',
        'prompt_eval_count' => $in, 'eval_count' => $out],
}, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
