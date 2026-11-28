<?php
namespace App\Test\Llm;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Llm\{AnswerRefused, Llm, LlmReplayedError};
use App\Lib\Harvester\Service\{PlanWorkflow, SearchCopy};
use PHPUnit\Framework\TestCase;

/**
 * An answer the model declined (AnswerRefused) is told apart where it is met: a search whose planning was declined stops
 * with a reason of its own that asks for another wording (not "the planning service is unavailable", which invites a
 * paid retry of the same request), and a page read that was declined is not asked again the same way (it would be billed
 * twice for the same refusal).
 */
final class AnswerRefusedHandlingTest extends TestCase
{
    public function test_a_declined_planning_stops_with_its_own_reason_and_plain_copy(): void
    {
        $this->assertSame('request_declined', PlanWorkflow::failureReason(new AnswerRefused('cyber')));
        $this->assertSame('request_declined', PlanWorkflow::failureReason(new \RuntimeException('drafting failed', 0, new AnswerRefused())), 'wrapped');
        $this->assertSame('request_declined', PlanWorkflow::failureReason(new LlmReplayedError((new AnswerRefused('bio'))->getMessage(), AnswerRefused::class)), 'replayed');
        $this->assertSame('llm_unavailable', PlanWorkflow::failureReason(new \Taphra\Ai\AiException('AI provider error: overloaded')), 'an outage is still one');
        $copy = SearchCopy::stopReason('request_declined');
        $this->assertSame('This request was declined. Try rewording it', $copy);
        $this->assertDoesNotMatchRegularExpression('/\b(AI|model|Claude|Anthropic|Haiku|Sonnet|LLM)\b/i', $copy, 'no vendor, model or AI named');
    }

    public function test_a_declined_page_read_is_not_asked_again_the_same_way(): void
    {
        $llm = new class implements Llm {
            public int $calls = 0;
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->calls++; throw new AnswerRefused('general_harms'); }
        };
        $x = new LlmExtractor($llm, 'claude-haiku-5-5');
        try {
            $x->rows('A page of entries: Dr. Amal, +212 600 000 001', ['name'], 'https://dir.test/list');
            $this->fail('a declined read is an error');
        } catch (\Throwable $e) {
            $this->assertTrue(AnswerRefused::is($e), 'the refusal is kept in the error: ' . $e->getMessage());
        }
        $this->assertSame(1, $llm->calls, 'asked once: the same request would be declined and billed again');

        // Any other failure is still asked once more, as before.
        $flaky = new class implements Llm {
            public int $calls = 0;
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->calls++; throw new \RuntimeException('unreadable'); }
        };
        try { (new LlmExtractor($flaky, 'claude-haiku-5-5'))->rows('x', ['name']); } catch (\Throwable) {}
        $this->assertSame(2, $flaky->calls);
    }
}
