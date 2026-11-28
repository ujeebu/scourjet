<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Account\Edition;
use App\Lib\Harvester\Llm\Llm;

/**
 * The installed content check (ContentCheck) as ScourJet's content policy (ContentPolicy): the person's
 * fields read as one text (PersonText); a refusal thrown as ContentRefused with its verdict, a check that
 * cannot decide as PolicyUnavailable. The policy is built on the first check, so a request that checks
 * nothing pays nothing for it. When there is none ($policy gives null: no AI configured, or a self-hosted
 * install that turned the check off), a required check (hosted) fails closed and an optional one
 * (self-hosted) lets the text through: with no AI, nothing can be planned either.
 */
final class PolicyCheck implements ContentCheck
{
    private ?ContentPolicy $resolved = null;
    private bool $tried = false;

    /** @param \Closure(): ?ContentPolicy $policy */
    public function __construct(private readonly \Closure $policy, private readonly bool $required) {}

    /** One with $policy already built (tests, scripts). */
    public static function of(ContentPolicy $policy, bool $required = true): self
    {
        return new self(static fn(): ContentPolicy => $policy, $required);
    }

    /** What Settings says when a self-hosted install's check is off for its AI (review item 3). */
    public const OFF_NOTE = 'The content check needs an Anthropic key, so it is off.';

    /**
     * The app's: hosted, always on and required, on ScourJet's own AI key. Self-hosted, on by default only when the install's AI
     * is Anthropic's (the pinned model is an Anthropic one) and content-policy.yml's self_hosted_enabled is not false (decision 7,
     * the operator's ruling of 18 November): with OpenAI or a local model it is off, and Settings says so (OFF_NOTE).
     */
    public static function forApp(): self
    {
        $hosted = Edition::isHosted();
        return new self(static function () use ($hosted): ?ContentPolicy {
            $rules = PolicyRules::load();
            if (!$hosted && !self::enabled()) { return null; }
            $llm = self::appLlm($hosted, (string) $rules->setting('model', 'claude-haiku-4-5-20251001'));
            return $llm !== null ? new ContentPolicy($llm, ContentPolicy::storageDir(), $rules) : null;
        }, $hosted);
    }

    /** True when this install runs the check: hosted always; self-hosted when it is not turned off and its AI is Anthropic's. */
    public static function enabled(): bool
    {
        if (Edition::isHosted()) { return true; }
        return PolicyRules::load()->setting('self_hosted_enabled', true) !== false && self::selfHostedProvider() === 'anthropic';
    }

    /** Self-hosted: the note Settings shows when the check is off for want of an Anthropic key, else ''. */
    public static function offNote(): string
    {
        if (Edition::isHosted() || PolicyRules::load()->setting('self_hosted_enabled', true) === false) { return ''; }
        return self::selfHostedProvider() === 'anthropic' ? '' : self::OFF_NOTE;
    }

    /**
     * The self-hosted install's AI, as it plans with it (RunServiceProvider): 'anthropic' (an Anthropic key, in Settings or the
     * environment), 'openai', 'local' (an Ollama or compatible server), or '' (none). The primary model decides.
     */
    public static function selfHostedProvider(): string
    {
        try {
            $stored = (new \App\Lib\Settings\SettingsStore())->stored('default');
        } catch (\Throwable) {
            $stored = [];
        }
        // The install's AI as its processes run on it (Settings\Routing: Settings, else the environment's keys): the check asks
        // an Anthropic connection when the install has one, whatever its roles.
        $routing = \App\Lib\Settings\Routing::fromSettings($stored, getenv() ?: []);
        if ($routing->firstOf('anthropic') !== null) { return 'anthropic'; }
        $reader = $routing->attempts('reader')[0][0] ?? null;
        return match ($reader?->adapter) { 'openai' => 'openai', 'compatible' => 'local', default => '' };
    }

    public function check(string $surface, array $text, array $context = []): ?Verdict
    {
        $t = new PersonText($text);
        if (trim($t->ownText()) === '') { return null; }   // nothing the person wrote: nothing to check
        $policy = $this->policy();
        if ($policy === null) {
            if ($this->required) { throw new PolicyUnavailable($surface, 'no AI is configured for the content check'); }
            return null;
        }
        // Longer than the check reads (max_chars, review item 11): refused before any AI, on every surface, said plainly.
        $max = (int) $policy->rules()->setting('max_chars', 12000);
        if (mb_strlen($t->ownText()) > $max) {
            throw new ContentRefused($surface, ContentRefused::TOO_LONG, null, $max);
        }
        $v = $policy->check($t, $surface, $context);
        if ($v->refused()) { throw new ContentRefused($surface, $v->category, $v); }
        return $v;
    }

    /**
     * The model call checking $text would make now ({model, prompt as text, output room}), or null when none would be made:
     * nothing the person wrote, no check configured, or the verdict is cached. Read before the call, to ask whether it can be
     * paid for (RunService). $context: the check's, as check() is given it (hosted, its workspace's verdicts alone are reused).
     * @param array<string, mixed> $text @param array<string, string> $context @return array{model: string, prompt: string, room: int}|null
     */
    public function callFor(array $text, array $context = []): ?array
    {
        $t = new PersonText($text);
        $policy = $this->policy();
        if (trim($t->ownText()) === '' || $policy === null || mb_strlen($t->ownText()) > (int) $policy->rules()->setting('max_chars', 12000)) { return null; }
        return $policy->callFor($t, $context);
    }

    private function policy(): ?ContentPolicy
    {
        if (!$this->tried) {
            $this->tried = true;
            try {
                $this->resolved = ($this->policy)();
            } catch (\Throwable $e) {
                error_log('SJ policy: the content check could not be set up: ' . $e::class . ' (code ' . $e->getCode() . ')');
                $this->resolved = null;
            }
        }
        return $this->resolved;
    }

    /**
     * The AI the check asks: the pinned model on Anthropic's client. Hosted, ScourJet's key from the server's environment;
     * self-hosted, the install's Anthropic key (Settings or the environment), as RunServiceProvider configures it.
     */
    private static function appLlm(bool $hosted, string $model): ?Llm
    {
        try {
            \App\Lib\Harvester\Service\RunServiceProvider::resolve();   // configures the AI layer with the install's keys
        } catch (\Throwable) {}
        if ($hosted) {
            $key = getenv('SCOURJET_HOSTED_ANTHROPIC_KEY') ?: (getenv('ANTHROPIC_API_KEY') ?: '');
            if ($key === '') { return null; }
            putenv('ANTHROPIC_API_KEY=' . $key);
            \App\Lib\Harvester\HarvesterFactory::configureAi(\App\Lib\Harvester\HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml'));
            // The pinned model is the one asked (sendsModel), whatever model the provider is configured with.
            return new \App\Lib\Harvester\Llm\TaphraLlm($model, null, PolicyClassifier::PURPOSE, null, true);
        }
        if (self::selfHostedProvider() !== 'anthropic') { return null; }
        return new \App\Lib\Harvester\Llm\TaphraLlm($model, null, PolicyClassifier::PURPOSE, 'anthropic', true);
    }
}
