<?php
namespace App\Test\Policy;

use App\Lib\Account\Edition;
use App\Lib\Harvester\Policy\{ContentChecks, PolicyCheck, PolicyUnavailable};
use App\Lib\Harvester\Service\RunServiceProvider;
use PHPUnit\Framework\TestCase;

/**
 * Where the content check runs (spec 4.3, decision 7): the app's front controller installs it for every request
 * it serves (the UI, the API, MCP); the operator's scripts and the workers never come through there and keep the
 * check that allows everything. Hosted it is required: with no AI key it fails closed. Self-hosted it runs on the
 * install's own AI, and a person with no AI configured is not stopped by it (nothing can be planned either).
 */
final class PolicyCheckWiringTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $env = [];
    private string $dir;

    protected function setUp(): void
    {
        foreach (['SCOURJET_EDITION', 'SCOURJET_HOSTED_ANTHROPIC_KEY', 'ANTHROPIC_API_KEY', 'SCOURJET_STORAGE'] as $k) { $this->env[$k] = getenv($k); }
        $this->dir = \App\Test\Production\TempDir::make('sj_wiring_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        putenv('ANTHROPIC_API_KEY');
        putenv('SCOURJET_HOSTED_ANTHROPIC_KEY');
        RunServiceProvider::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->env as $k => $v) { $v === false ? putenv($k) : putenv($k . '=' . $v); }
        Edition::setConfig(null);
        RunServiceProvider::reset();
        ContentChecks::install(null);
        \App\Test\Production\TempDir::remove($this->dir, 'sj_wiring_');
    }

    public function test_the_front_controller_installs_it_before_the_pipeline_and_nothing_else_does(): void
    {
        $root = dirname(__DIR__, 2);
        $front = (string) file_get_contents($root . '/app/Static/indexcommon.php');
        $at = strpos($front, 'ContentChecks::install(\App\Lib\Harvester\Policy\PolicyCheck::forApp());');
        $this->assertNotFalse($at);
        $this->assertLessThan(strpos($front, '$pipeline->handle('), $at, 'installed before any request is handled');
        // No script of bin/ installs it: the operator's console commands are trusted (spec 4.3, out of scope).
        foreach (glob($root . '/bin/*.php') ?: [] as $f) {
            $this->assertStringNotContainsString('PolicyCheck::forApp', (string) file_get_contents($f), basename($f));
        }
        $this->assertNull(ContentChecks::installed()->check('create', ['prompt' => 'anything']), 'elsewhere: the check that allows everything');
    }

    /**
     * The model pin (re-review): the content check's client asks the provider for its pinned model by name (an extract of any
     * other client sends no model, as before); the app's client and the eval's both pin it.
     */
    public function test_the_content_checks_client_asks_its_pinned_model_by_name(): void
    {
        $this->assertSame(['max_tokens' => 120, 'temperature' => 0, 'model' => 'claude-haiku-4-5-20251001'],
            \App\Lib\Harvester\Llm\TaphraLlm::extractSettings(['model' => 'claude-haiku-4-5-20251001', 'max_tokens' => 120, 'temperature' => 0], 120, 'claude-haiku-4-5-20251001', true));
        $this->assertSame(['max_tokens' => 120, 'temperature' => 0],
            \App\Lib\Harvester\Llm\TaphraLlm::extractSettings(['model' => 'claude-haiku-4-5-20251001', 'max_tokens' => 120, 'temperature' => 0], 120, 'claude-haiku-4-5-20251001', false), 'other clients: as before');
        $sends = static fn(object $llm): bool => (bool) (new \ReflectionProperty($llm, 'sendsModel'))->getValue($llm);
        $this->assertTrue($sends(\App\Test\Eval\ContentPolicy\PolicyEval::llm()), 'the eval');
        \App\Test\Support\HostedEdition::required($this);   // the app's client below is the hosted edition's
        putenv('SCOURJET_EDITION=hosted');
        putenv('SCOURJET_HOSTED_ANTHROPIC_KEY=sk-ant-api03-wiring-pin-0123456789');
        $check = PolicyCheck::forApp();
        $policy = (new \ReflectionMethod($check, 'policy'))->invoke($check);
        $this->assertNotNull($policy);
        $classifier = $policy->classifier();
        $this->assertTrue($sends((new \ReflectionProperty($classifier, 'llm'))->getValue($classifier)), 'the app');
        $this->assertFalse($sends(new \App\Lib\Harvester\Llm\TaphraLlm('claude-haiku-4-5-20251001', null, 'planner')), 'any other client');
    }

    public function test_hosted_with_no_ai_key_it_fails_closed(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        $this->expectException(PolicyUnavailable::class);
        PolicyCheck::forApp()->check('create', ['prompt' => 'Dentists in Lyon']);
    }

    public function test_self_hosted_with_no_ai_configured_it_lets_text_through(): void
    {
        putenv('SCOURJET_EDITION=self-hosted');
        $this->assertFalse(PolicyCheck::enabled(), 'no Anthropic key: off');
        $this->assertSame(PolicyCheck::OFF_NOTE, PolicyCheck::offNote());
        $this->assertNull(PolicyCheck::forApp()->check('create', ['prompt' => 'Dentists in Lyon']));
    }

    /** The operator's ruling (review item 3): self-hosted, on by default only on Anthropic, where the pinned model applies. */
    public function test_self_hosted_it_is_on_only_with_an_anthropic_key(): void
    {
        putenv('SCOURJET_EDITION=self-hosted');
        $settings = new \App\Lib\Settings\SettingsStore($this->dir);
        $settings->save('default', ['llm' => ['mode' => 'hosted', 'provider' => 'Anthropic', 'key' => 'sk-ant-api03-wiring-test-0123456789']]);
        $this->assertSame('anthropic', PolicyCheck::selfHostedProvider());
        $this->assertTrue(PolicyCheck::enabled(), 'on by default (decision 7)');
        $this->assertSame('', PolicyCheck::offNote());
        $settings->save('default', ['llm' => ['mode' => 'hosted', 'provider' => 'OpenAI', 'key' => 'sk-proj-wiring-test-0123456789']]);
        $this->assertSame('openai', PolicyCheck::selfHostedProvider());
        $this->assertFalse(PolicyCheck::enabled());
        $this->assertSame('The content check needs an Anthropic key, so it is off.', PolicyCheck::offNote());
        $this->assertNull(PolicyCheck::forApp()->check('create', ['prompt' => 'Dentists in Lyon']), 'off: no AI asked, the text goes through');
        $settings->save('default', ['llm' => ['mode' => 'local', 'endpoint' => 'http://localhost:11434', 'localModel' => 'llama3.1']]);
        $this->assertSame('local', PolicyCheck::selfHostedProvider());
        $this->assertFalse(PolicyCheck::enabled());
        // An Anthropic key from the environment counts as Settings' does.
        $settings->save('default', ['llm' => ['mode' => 'hosted', 'provider' => '', 'key' => '']]);
        putenv('ANTHROPIC_API_KEY=sk-ant-api03-wiring-env-0123456789');
        $this->assertTrue(PolicyCheck::enabled());
    }
}
