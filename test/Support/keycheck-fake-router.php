<?php
/**
 * A stand-in for the two providers the setup's key checks ask (KeyChecks), on php -S, for LocalSetupBrowserTest: Anthropic's
 * models list (GET /v1/models: 200 for a key that starts with sk-ant-good, else 401 with Anthropic's error shape, which
 * echoes the key as a provider may) and Ujeebu's /account (GET /account: 4,800 credits left on any key). Reached only
 * through SJ_TEST_KEYCHECK_BASE, which KeyChecks reads only while the test suite's network guard is on.
 */
$path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/v1/models') {
    $key = (string) ($_SERVER['HTTP_X_API_KEY'] ?? '');
    if (str_starts_with($key, 'sk-ant-good')) {
        echo json_encode(['data' => [['id' => 'claude-stand-in']], 'has_more' => false]);
        return;
    }
    http_response_code(401);
    echo json_encode(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key ' . $key]]);
    return;
}
if ($path === '/account') {
    echo json_encode(['plan' => 'Starter', 'used' => 200, 'quota' => 5000, 'used_percent' => 4]);
    return;
}
http_response_code(404);
echo json_encode(['error' => 'not found']);
