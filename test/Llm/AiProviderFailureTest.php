<?php
namespace App\Test\Llm;

use App\Lib\Account\AiRefused;
use App\Lib\Harvester\Llm\{AiProviderFailure, LlmReplayedError};
use PHPUnit\Framework\TestCase;
use Taphra\Ai\{AiException, AiRateLimitException};

/**
 * A failure that is the AI provider's (it could not serve ScourJet: a refusal, a rate limit, an outage, no connection, an
 * account it cannot bill) told apart from every other one, wherever it sits in what the read threw (its causes), and in the
 * words a source's last error kept before it was told apart (prod, 2026-12-10).
 */
final class AiProviderFailureTest extends TestCase
{
    private const BILLING = 'Your credit balance is too low to access the Anthropic API. Please go to Plans & Billing to upgrade or purchase credits.';

    public function test_the_providers_own_failures_are_told_apart_from_the_pages_and_the_requests(): void
    {
        foreach ([
            new AiRefused(401, 'invalid x-api-key'),
            new AiRefused(400, self::BILLING),
            new AiRateLimitException('Rate limit exceeded'),
            new AiException('AI provider error (HTTP 529): Overloaded'),
            new AiException('AI provider error (HTTP 500): Internal server error'),
            new AiException('Invalid JSON response from AI provider (status 502)'),
            new AiException('cURL error: Operation timed out after 120001 milliseconds with 0 bytes received'),
            new AiException('cURL could not start a request to https://api.anthropic.com/v1/messages'),
            new AiException('AI provider stream error: Overloaded'),
            // A self-hosted key (Taphra's client) whose account has no credit left.
            new AiException('AI provider error (HTTP 400): ' . self::BILLING),
        ] as $e) {
            $this->assertSame($e, AiProviderFailure::of($e), $e->getMessage());
        }
        foreach ([
            new AiException('AI provider error: max_tokens: too large'),
            new AiException('AI provider error (HTTP 400): prompt is too long'),
            new \RuntimeException('HTTP 503'),
            new \RuntimeException('timeout'),
            new \RuntimeException('cURL error 28: Operation timed out'),   // a page fetch's, not the AI provider's
            new \RuntimeException('Ujeebu /markdown returned HTTP 429: {"message":"API rate limit exceeded"}'),
            new \RuntimeException('Ujeebu /markdown returned HTTP 402: {"message":"Payment required: not enough credits"}'),
            new \RuntimeException('LLM extraction failed after a retry: malformed structured output: {"x":1}'),
        ] as $e) {
            $this->assertNull(AiProviderFailure::of($e), $e->getMessage());
        }
    }

    public function test_it_is_found_among_the_causes_of_what_a_read_threw_and_in_a_replay(): void
    {
        $refused = new AiRefused(400, self::BILLING);
        $read = new \RuntimeException('markdown: x; LLM extraction failed', 0, new \RuntimeException('LLM extraction failed after a retry: ' . $refused->getMessage(), 0, $refused));
        $this->assertSame($refused, AiProviderFailure::of($read));
        $this->assertNull(AiProviderFailure::of(new \RuntimeException('read failed', 0, new \RuntimeException('HTTP 503'))));
        // A replay fails as the run failed, with the class it recorded.
        $this->assertNotNull(AiProviderFailure::of(new LlmReplayedError('AI provider refused the key (401): invalid x-api-key', AiRefused::class)));
        $this->assertNotNull(AiProviderFailure::of(new LlmReplayedError('AI provider error (HTTP 529): Overloaded', AiException::class)));
        $this->assertNull(AiProviderFailure::of(new LlmReplayedError('AI provider error: max_tokens: too large', AiException::class)));
        $this->assertNull(AiProviderFailure::of(new LlmReplayedError('AI provider error (HTTP 529): Overloaded', \RuntimeException::class)));
    }

    public function test_each_failure_is_of_its_kind_and_only_an_outage_may_be_the_pages_own(): void
    {
        foreach ([
            [new AiRefused(401, 'invalid x-api-key'), AiProviderFailure::REFUSED],
            [new AiRateLimitException('Rate limit exceeded'), AiProviderFailure::RATE_LIMIT],
            [new AiException('AI provider error (HTTP 529): Overloaded'), AiProviderFailure::OUTAGE],
            [new AiException('cURL error: Operation timed out after 120001 milliseconds with 0 bytes received'), AiProviderFailure::OUTAGE],
        ] as [$e, $kind]) {
            $this->assertSame($kind, AiProviderFailure::kind($e));
            $this->assertSame($kind !== AiProviderFailure::OUTAGE, AiProviderFailure::excused($e), 'a refusal and a rate limit are everyone\'s');
        }
    }

    public function test_a_self_hosted_keys_refusal_said_by_taphras_client_is_a_refusal(): void
    {
        // Taphra's own client (self-hosted) says the provider's answer as "AI provider error (HTTP NNN): <message>".
        $client = static fn(int $status, array $body): \Throwable => self::thrown(static fn() => (new \Taphra\Ai\AnthropicProvider(['api_key' => 'sk-ant-api03-fixture']))
            ->withTransport((new \Taphra\Ai\Http\FakeTransport())->queueJson($body, $status))->complete([['role' => 'user', 'content' => 'hi']]));
        foreach ([
            [401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']]],
            [403, ['type' => 'error', 'error' => ['type' => 'permission_error', 'message' => 'Your API key does not have permission to use the specified resource.']]],
            [402, ['type' => 'error', 'error' => ['type' => 'billing_error', 'message' => 'Payment required']]],
            [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => self::BILLING]]],
            [400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'This API key is not scoped to a workspace, so this request must include the anthropic-workspace-id header.']]],
        ] as [$status, $body]) {
            $e = $client($status, $body);
            $this->assertNotInstanceOf(AiRefused::class, $e, 'Taphra\'s own exception');
            $this->assertStringStartsWith('AI provider error (HTTP ' . $status . '): ', $e->getMessage());
            $this->assertSame(AiProviderFailure::REFUSED, AiProviderFailure::kind($e), $status . ': ' . $e->getMessage());
            $this->assertNotNull(AiProviderFailure::of(new \RuntimeException('LLM extraction failed after a retry: ' . $e->getMessage(), 0, $e)));
        }
        $this->assertSame(AiProviderFailure::OUTAGE, AiProviderFailure::kind($client(529, ['type' => 'error', 'error' => ['type' => 'overloaded_error', 'message' => 'Overloaded']])));
        $this->assertNull(AiProviderFailure::kind($client(400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'prompt is too long']])),
            'a request of ours the provider could not take is the read\'s');
        $this->assertNull(AiProviderFailure::kind($client(404, ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: x']])));
    }

    private static function thrown(callable $f): \Throwable
    {
        try {
            $f();
        } catch (\Throwable $e) {
            return $e;
        }
        throw new \LogicException('nothing thrown');
    }

    public function test_a_sources_last_error_says_it_in_the_words_kept_before_it_was_told_apart(): void
    {
        foreach ([
            'LLM extraction failed after a retry: AI provider error: ' . self::BILLING,   // as prod kept it, 2026-12-10
            'LLM extraction failed after a retry: AI provider error: Overloaded',
            'markdown: x; LLM extraction failed after a retry: AI provider refused the key (401): invalid x-api-key',
            'LLM extraction failed after a retry: Rate limit exceeded',
            'LLM EXTRACTION FAILED AFTER A RETRY: CREDIT BALANCE IS TOO LOW',
        ] as $text) {
            $this->assertTrue(AiProviderFailure::said($text), $text);
        }
        foreach (['timeout', 'HTTP 503', 'blocked for scraping', 'not found: HTTP 404', 'pages added nothing new', ''] as $text) {
            $this->assertFalse(AiProviderFailure::said($text), $text);
        }
    }
}
