<?php
namespace Test\Reveal;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Reveal\{RevealDiscovery, RevealVocabulary};
use PHPUnit\Framework\TestCase;

/** The reading LLM proposes a recipe as data, validated; the host knowledge keeps what worked per layout. */
final class RevealDiscoveryTest extends TestCase
{
    private static function page(): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/fixtures/reveal/modal.html');
    }

    public function test_the_llm_gets_the_pages_elements_and_its_answer_becomes_a_recipe(): void
    {
        $llm = (new FakeLlm())->pushExtract(['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'role' => 'button', 'text_pattern' => 'view phone'],
            ['text_pattern' => 'get the number']], 'wait_for' => '', 'max_clicks' => 40]);
        $r = (new RevealDiscovery($llm, RevealVocabulary::installed()))->discover(self::page(), ['phone (phone)']);

        $this->assertNotNull($r);
        $this->assertSame('learned', $r->source);
        $this->assertSame([['selector' => 'a.viewphone', 'role' => 'button', 'text_pattern' => 'view phone'], ['text_pattern' => 'get the number']], $r->click);
        $this->assertNull($r->waitFor);
        $this->assertSame(12, $r->maxClicks, 'clamped to the most clicks a recipe takes');
        $prompt = $llm->promptText(0);
        $this->assertStringContainsString('Missing fields: phone (phone)', $prompt);
        $this->assertStringContainsString('a | ', $prompt);
        $this->assertStringContainsString('View Phone', $prompt);
        $this->assertStringNotContainsString('Send message', $prompt, 'a denied control is not even shown to the LLM');
    }

    public function test_a_dangerous_or_invalid_answer_gives_no_recipe(): void
    {
        $v = RevealVocabulary::installed();
        foreach ([
            ['click' => [['text_pattern' => 'Book Now']]],
            ['click' => [['selector' => 'button.subscribe']]],
            ['click' => [['selector' => '<img src=x onerror=alert(1)>']]],
            ['click' => []],
            [],
        ] as $answer) {
            $llm = (new FakeLlm())->pushExtract($answer);
            $this->assertNull((new RevealDiscovery($llm, $v))->discover(self::page(), ['phone (phone)']), json_encode($answer));
        }
        $this->assertNull((new RevealDiscovery(new FakeLlm(), $v))->discover('<html><body>nothing to click</body></html>', ['phone (phone)']));
    }

    public function test_the_host_knowledge_keeps_a_working_recipe_per_layout_and_unlearns_it(): void
    {
        $k = new HostKnowledge(null);
        $day = 86400;
        $t0 = 1_800_000_000;
        $recipe = ['kinds' => ['contact'], 'click' => [['selector' => 'a.viewphone', 'text_pattern' => 'view phone']], 'max_clicks' => 8, 'source' => 'learned'];

        $this->assertNull($k->reveal('x.test', '/doctor/a/*', 30 * $day, $t0));
        $k->noteRevealWorked('www.x.test', '/doctor/a/*', $recipe, ['phone'], 3, 2, $t0);

        $this->assertSame($recipe, $k->reveal('x.test', '/doctor/a/*', 30 * $day, $t0)['recipe']);
        $this->assertNull($k->reveal('x.test', '/doctor/b/*', 30 * $day, $t0), 'never replayed on another layout');
        $this->assertSame(['phone'], $k->reveal('x.test', '/doctor/a/*', 30 * $day, $t0)['keys']);
        $this->assertNull($k->reveal('x.test', '/doctor/a/*', 30 * $day, $t0 + 31 * $day), 'older than 30 days: not used');
        $this->assertSame(['x.test'], $k->revealHosts(30 * $day, $t0));
        $this->assertFalse($k->revealFailed('x.test', 30 * $day, $t0));

        // Later pages read with it seldom fill anything: it is unlearned, and the host has failed.
        $this->assertFalse($k->noteRevealYield('x.test', '/doctor/a/*', 1, 0, 5, 0.1, $t0 + $day));
        $this->assertTrue($k->noteRevealYield('x.test', '/doctor/a/*', 20, 0, 5, 0.1, $t0 + $day));
        $this->assertNull($k->reveal('x.test', '/doctor/a/*', 30 * $day, $t0 + $day));
        $this->assertTrue($k->revealFailed('x.test', 30 * $day, $t0 + $day));
        $this->assertFalse($k->revealFailed('x.test', 30 * $day, $t0 + 32 * $day), 'a failure older than 30 days is forgotten');

        $this->assertFalse($k->revealDiscovered('x.test', '/doctor/a/*', 30 * $day, $t0));
        $k->noteRevealDiscovery('x.test', '/doctor/a/*', $t0);
        $this->assertTrue($k->revealDiscovered('x.test', '/doctor/a/*', 30 * $day, $t0 + $day));
        $this->assertFalse($k->revealDiscovered('x.test', '/doctor/a/*', 30 * $day, $t0 + 31 * $day));

        $this->assertNull($k->revealCreditsPerPage());
        $k->noteRevealSpend('x.test', 30.0, 3);
        $this->assertEqualsWithDelta(10.0, $k->revealCreditsPerPage(), 0.001);
    }
}
