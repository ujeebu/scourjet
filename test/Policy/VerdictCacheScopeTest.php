<?php
namespace App\Test\Policy;

use App\Lib\Harvester\Policy\{ContentPolicy, PersonText, PolicyCheck};
use App\Test\Production\TempDir;
use App\Test\Support\FakePolicyLlm;
use PHPUnit\Framework\TestCase;

/**
 * The content check's verdict cache is keyed by the text a person wrote. Hosted, it is each workspace's own: a text one
 * account had checked is checked again for another (a verdict found in the cache costs nothing and says so, which would
 * tell another account that someone asked the same). Self-hosted, the install's, as before.
 */
final class VerdictCacheScopeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_r63_policy_'); }

    protected function tearDown(): void
    {
        putenv('SCOURJET_EDITION');
        TempDir::remove($this->dir, 'sj_r63_policy_');
    }

    public function test_hosted_a_verdict_is_reused_only_within_the_workspace_it_was_given_in(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        $llm = new FakePolicyLlm();
        $p = new ContentPolicy($llm, $this->dir . '/policy');
        $text = static fn(): PersonText => new PersonText(['prompt' => 'Dentists in Lyon', 'columns' => ['name']]);
        $a = $p->check($text(), 'create', ['workspace' => 'ws_a']);
        $this->assertFalse($a->cached);
        $this->assertNull($p->callFor($text(), ['workspace' => 'ws_a']), 'its own workspace: the verdict is cached');
        $this->assertNotNull($p->callFor($text(), ['workspace' => 'ws_b']), 'another workspace: a call to make (and pay for)');
        $b = $p->check($text(), 'create', ['workspace' => 'ws_b']);
        $this->assertFalse($b->cached, "another workspace never gets the first one's verdict");
        $this->assertGreaterThan(0.0, $b->usd);
        $this->assertCount(2, $llm->calls);
        $this->assertTrue($p->check($text(), 'retry', ['workspace' => 'ws_b'])->cached, 'each workspace keeps its own');
        $this->assertCount(2, $llm->calls);
    }

    public function test_self_hosted_the_install_keeps_one_cache_as_before(): void
    {
        putenv('SCOURJET_EDITION=self-hosted');
        $llm = new FakePolicyLlm();
        $p = new ContentPolicy($llm, $this->dir . '/policy');
        $p->check(new PersonText(['prompt' => 'Dentists in Lyon']), 'create', ['workspace' => 'default']);
        $this->assertTrue($p->check(new PersonText(['prompt' => 'Dentists in Lyon']), 'create', ['workspace' => 'other'])->cached);
        $this->assertNull($p->callFor(new PersonText(['prompt' => 'Dentists in Lyon'])));
        $this->assertCount(1, $llm->calls);
        // Its keys are the ones it always had: the verdicts cached before this release still answer.
        $this->assertFileExists($this->dir . '/policy/verdicts/' . \App\Lib\Harvester\Policy\VerdictCache::key($p->version(), ContentPolicy::KIND_PERSON,
            \App\Lib\Harvester\Policy\PolicyNormalizer::forClassifier((new PersonText(['prompt' => 'Dentists in Lyon']))->render())) . '.json');
    }

    public function test_the_facade_check_asks_for_the_call_of_the_workspace_it_checks_for(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        $llm = new FakePolicyLlm();
        $check = PolicyCheck::of(new ContentPolicy($llm, $this->dir . '/policy'));
        $check->check('create', ['prompt' => 'Dentists in Lyon'], ['workspace' => 'ws_a']);
        $this->assertNull($check->callFor(['prompt' => 'Dentists in Lyon'], ['workspace' => 'ws_a']));
        $this->assertNotNull($check->callFor(['prompt' => 'Dentists in Lyon'], ['workspace' => 'ws_b']));
    }
}
