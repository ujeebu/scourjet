<?php
namespace App\Lib\Harvester\Llm;

use Taphra\Ai\AiConfig;

/**
 * How ScourJet's own AI clients send a request (AnthropicClient, OpenAiClient, CompatibleClient), self-hosted: one JSON POST,
 * its answer decoded, the one place retries happen. A 429 is waited out and sent again at most RETRIES times, after the
 * API's Retry-After when it names one (at most MAX_WAIT seconds; longer, it is not waited for) or 1 then 2 seconds; any
 * other failure is not retried here. What went wrong is an AiCallError of its kind (auth, invalid, throttled, server,
 * network, timeout), which the routing reads to decide the next connection (TaphraLlm). The time limit is the AI layer's
 * (agent.timeout_seconds, the content check's own deadline included), the retries at most its rate_limiting.retry_attempts.
 * Tests: every request asks the network guard first.
 */
final class AiTransport
{
    public const RETRIES = 2;
    public const MAX_WAIT = 20;

    /** @var (\Closure(float): void)|null tests: how a wait is waited */
    private static ?\Closure $sleep = null;

    public static function sleepWith(?\Closure $sleep): void
    {
        self::$sleep = $sleep;
    }

    /** @param array<string, mixed> $payload @param array<string, string> $headers @return array<string, mixed> the decoded answer */
    public static function post(string $url, array $payload, array $headers): array
    {
        $retries = max(0, min(self::RETRIES, (int) AiConfig::get('rate_limiting.retry_attempts', self::RETRIES + 1) - 1));
        for ($try = 0; ; $try++) {
            [$status, $body, $retryAfter, $error] = self::once($url, $payload, $headers);
            if ($error !== null) { throw $error; }
            if ($status === 429 && $try < $retries) {
                $wait = $retryAfter ?? (float) (2 ** $try);
                if ($wait <= self::MAX_WAIT) { (self::$sleep ?? static function (float $s): void { usleep((int) round($s * 1_000_000)); })($wait); continue; }
            }
            $data = json_decode($body, true);
            if ($status >= 400 || $status === 0) {
                $msg = is_array($data) ? ($data['error']['message'] ?? $data['error'] ?? $data['message'] ?? null) : null;
                $msg = is_string($msg) && trim($msg) !== '' ? $msg : 'HTTP ' . $status;
                throw new AiCallError(AiCallError::kindOf($status), 'AI provider error (' . $status . '): ' . mb_substr(trim($msg), 0, 300), $status);
            }
            if (!is_array($data)) {
                throw new AiCallError(AiCallError::SERVER, 'Invalid JSON response from AI provider (status ' . $status . '): ' . mb_substr($body, 0, 200), $status);
            }
            return $data;
        }
    }

    /** @return array{0: int, 1: string, 2: ?float, 3: ?AiCallError} status, body, Retry-After seconds, a transport error */
    private static function once(string $url, array $payload, array $headers): array
    {
        $hdr = ['Content-Type: application/json'];
        foreach ($headers as $k => $v) { $hdr[] = "$k: $v"; }
        $retryAfter = null;
        \App\Lib\Net\NoNetwork::check($url, 'the AI client');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            CURLOPT_HTTPHEADER => $hdr,
            CURLOPT_TIMEOUT => max(1, (int) AiConfig::get('agent.timeout_seconds', 120)),
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$retryAfter): int {
                if (stripos($line, 'retry-after:') === 0) {
                    $v = trim(substr($line, 12));
                    $now = \App\Lib\Clock::now();
                    $retryAfter = is_numeric($v) ? (float) $v : (($t = strtotime($v, $now)) !== false ? max(0.0, (float) ($t - $now)) : null);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false || $errno !== 0) {
            $kind = $errno === CURLE_OPERATION_TIMEDOUT ? AiCallError::TIMEOUT : AiCallError::NETWORK;
            return [0, '', null, new AiCallError($kind, 'AI provider unreachable: ' . $err)];
        }
        return [$status, (string) $body, $retryAfter, null];
    }
}
