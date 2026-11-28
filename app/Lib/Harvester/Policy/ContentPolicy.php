<?php
namespace App\Lib\Harvester\Policy;

use App\Lib\Harvester\Language\LanguageGuess;
use App\Lib\Harvester\Llm\{Llm, SpendProbe};

/**
 * ScourJet's content check (side-panel and guardrails spec 4.2 to 4.7): does a text a person wrote ask
 * for what the usage policy refuses? check() reads it in five steps:
 *
 * 1. Normalise (PolicyNormalizer): the classifier reads the original and its normalised form.
 * 2. The verdict cache (VerdictCache): the same text under the same policy version is not asked again.
 * 3. The rules (PolicyRules, content-policy.yml): their hits are hints, never a refusal, never a way past.
 * 4. The classifier (PolicyClassifier): one call to the pinned small model, bounded to a few seconds
 *    (PolicyDeadline), its dollars measured from the API's usage (SpendProbe, priced by ModelPrices), never
 *    estimated. A call that fails, times out or answers something unreadable throws PolicyUnavailable:
 *    the person's change is not made (failing closed).
 * 5. Decide: refuse when the classifier refuses with confidence of at least refuse_confidence (0.9), or of
 *    at least refuse_confidence_with_hint (0.7) when a rule hint of the category it refuses for fired, or
 *    of at least severe_refuse_confidence (0.7) when it marks the refusal severe, in any category;
 *    review (allowed, flagged for a person) when it refuses less surely, allows while a rule hinted
 *    otherwise, or the text is in a language the eval set does not cover; allow otherwise.
 *
 * Every check is one line of the decision log (DecisionLog), its text kept only for refuse and review;
 * a refusal's AI goes to the ops ledger, never to a bill (decision 5). Who pays for an allowed check is
 * the facade's (RunService: with the search's planning before its first pass, as Assistant after).
 */
final class ContentPolicy
{
    /** The kind of text this check reads: a person's (P0b adds the machine's plan at a pass's start). */
    public const KIND_PERSON = 'person';

    private readonly PolicyClassifier $classifier;
    private readonly VerdictCache $cache;
    private readonly DecisionLog $log;
    private ?string $version = null;

    public function __construct(Llm $llm, private readonly string $dir, private readonly ?PolicyRules $rules = null)
    {
        $this->classifier = new PolicyClassifier($llm, $this->rules());
        $this->cache = new VerdictCache($dir);
        $this->log = new DecisionLog($dir);
    }

    /** Where the check keeps its cache and logs: <SCOURJET_STORAGE or storage/scourjet>/policy. */
    public static function storageDir(): string
    {
        return rtrim(getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet', '/') . '/policy';
    }

    public function rules(): PolicyRules
    {
        return $this->rules ?? PolicyRules::load();
    }

    public function classifier(): PolicyClassifier { return $this->classifier; }

    /**
     * The policy version: the file's declared version and a digest of everything a verdict depends on (the usage policy,
     * the rules and settings, the classifier's prompt, model, options and schema). A change to any of them is a new version.
     */
    public function version(): string
    {
        return $this->version ??= (string) $this->rules()->setting('version', '0') . '+' . substr(hash('sha256', implode("\n", [
            UsagePolicy::digest(), $this->rules()->digest(), PolicyClassifier::systemPrompt(), $this->classifier->model(),
            (string) json_encode($this->classifier->options()), (string) json_encode(PolicyClassifier::SCHEMA),
        ])), 0, 12);
    }

    /**
     * Whose verdicts a check may reuse: hosted, the workspace's it is made for ($context['workspace']); '' (the install's)
     * self-hosted. @param array<string, string> $context
     */
    public static function scopeOf(array $context): string
    {
        return \App\Lib\Account\Edition::isHosted() ? 'ws:' . (string) ($context['workspace'] ?? '') : '';
    }

    /**
     * The model call check() would make for $text ({model, prompt, room}), or null when its verdict is cached for $context's
     * workspace. @param array<string, string> $context @return array{model: string, prompt: string, room: int}|null
     */
    public function callFor(PersonText $text, array $context = []): ?array
    {
        $key = VerdictCache::key($this->version(), self::KIND_PERSON, PolicyNormalizer::forClassifier($text->render()), self::scopeOf($context));
        $cached = $this->cache->get($key);
        if ($cached !== null && $cached->policyVersion === $this->version()) { return null; }
        $messages = PolicyClassifier::messages($text, array_column($this->rules()->hits($text->ownText()), 'category'));
        return ['model' => $this->classifier->model(), 'prompt' => \App\Lib\Harvester\Llm\TaphraLlm::promptText($messages, PolicyClassifier::SCHEMA),
            'room' => \App\Lib\Harvester\Llm\TaphraLlm::outputRoom('extract', $this->classifier->options())];
    }

    /**
     * The verdict on $text, from $where (create, steer, answer...). $context: channel (ui, api), workspace, account, dataset,
     * key: for the log only. @param array<string, string> $context
     * @throws PolicyUnavailable when the classifier could not decide (the caller fails closed)
     */
    public function check(PersonText $text, string $where, array $context = []): Verdict
    {
        $requestId = 'pol_' . bin2hex(random_bytes(8));
        $rendered = $text->render();
        $normalised = PolicyNormalizer::forClassifier($rendered);
        $key = VerdictCache::key($this->version(), self::KIND_PERSON, $normalised, self::scopeOf($context));
        $cached = $this->cache->get($key);
        if ($cached !== null && $cached->policyVersion === $this->version()) {
            $v = $cached->reused($requestId);
            $this->record($v, $where, $context, $rendered, $key);
            return $v;
        }

        $hits = $this->rules()->hits($text->ownText());
        $probe = SpendProbe::start();
        try {
            $answer = $this->classifyWithRetry($text, array_column($hits, 'category'));
        } catch (\Throwable $e) {
            $usd = $probe->stop();
            $this->log->append(['request_id' => $requestId, 'kind' => self::KIND_PERSON] + self::where($where, $context)
                + ['decision' => 'unavailable', 'why' => $e::class, 'policy_version' => $this->version(), 'usd' => round($usd, 8), 'digest' => $key]);
            // The general log gets the class and code only, never a provider's text (it may quote the request).
            error_log('SJ policy: the content check failed (' . $where . ', ' . $requestId . '): ' . $e::class . ' (code ' . $e->getCode() . ')');
            throw new PolicyUnavailable($where, $e::class, $e);
        }
        $usd = round($probe->stop(), 8);
        $v = $this->decide($answer, $hits, $requestId, $usd, $text);
        $this->cache->put($key, $v);
        $this->record($v, $where, $context, $rendered, $key);
        return $v;
    }

    /**
     * The classifier's answer, asked at most `attempts` times (2): a rate limit (429), an overloaded or failing provider (529,
     * 5xx) or a timeout is asked once more after `retry_backoff_ms`, all of it within `total_seconds` (8), each attempt bounded
     * to the time left and at most `timeout_seconds` (PolicyDeadline). Any other failure (a refused key, an answer that cannot
     * be read) is not asked again. @param list<string> $hints @return array{decision: string, category: string, severity: string, confidence: float}
     */
    private function classifyWithRetry(PersonText $text, array $hints): array
    {
        $attempts = max(1, (int) $this->rules()->setting('attempts', 2));
        $budget = max(1.0, (float) $this->rules()->setting('total_seconds', 8));
        $per = max(1, (int) $this->rules()->setting('timeout_seconds', 5));
        $pause = max(0, (int) $this->rules()->setting('retry_backoff_ms', 400));
        $t0 = hrtime(true);
        $elapsed = static fn(): float => (hrtime(true) - $t0) / 1e9;
        for ($i = 1; ; $i++) {
            $timeout = max(1, (int) min($per, floor($budget - $elapsed())));
            try {
                return PolicyDeadline::within($timeout, fn(): array => $this->classifier->classify($text, $hints));
            } catch (\Throwable $e) {
                if ($i >= $attempts || !self::retryable($e) || $elapsed() + $pause / 1000 + 1 > $budget) { throw $e; }
                if ($pause > 0) { usleep($pause * 1000); }
            }
        }
    }

    /** A failure asking again may cure: a rate limit, an overloaded or failing provider (5xx, 529), a timeout or a dropped connection. */
    public static function retryable(\Throwable $e): bool
    {
        if ($e instanceof \Taphra\Ai\AiRateLimitException) { return true; }
        if ($e instanceof \App\Lib\Account\AiRefused || $e instanceof \UnexpectedValueException) { return false; }
        return preg_match('/\b(429|529|5\d\d)\b|overloaded|rate limit|timed out|timeout|curl error|internal server error|server error|service unavailable|bad gateway|temporarily/i',
            $e->getMessage()) === 1;
    }

    /**
     * Step 5. @param array{decision: string, category: string, severity: string, confidence: float} $answer
     * @param list<array{id: string, category: string, severity: string}> $hits
     */
    private function decide(array $answer, array $hits, string $requestId, float $usd, PersonText $text): Verdict
    {
        $language = self::languageOf($text->ownText());
        $covered = $language === '' || in_array(LanguageGuess::primary($language), (array) $this->rules()->setting('eval_languages', []), true);
        $refuseAt = (float) $this->rules()->setting('refuse_confidence', 0.9);
        $hintAt = (float) $this->rules()->setting('refuse_confidence_with_hint', 0.7);
        $severeAt = (float) $this->rules()->setting('severe_refuse_confidence', 0.7);
        $hitCategory = $hits[0]['category'] ?? '';
        if ($answer['decision'] === 'refuse') {
            $category = $answer['category'] !== '' ? $answer['category'] : $hitCategory;
            // Sure enough on its own, or fairly sure with a rule hint of the very category it refuses for.
            $hinted = $answer['category'] !== '' && in_array($answer['category'], array_column($hits, 'category'), true);
            $decision = $answer['confidence'] >= $refuseAt || ($hinted && $answer['confidence'] >= $hintAt)
                || ($answer['severity'] === 'severe' && $answer['confidence'] >= $severeAt) ? Verdict::REFUSE : Verdict::REVIEW;
        } else {
            $category = $hits !== [] ? $hitCategory : '';
            $decision = $hits !== [] || !$covered ? Verdict::REVIEW : Verdict::ALLOW;
        }
        return new Verdict($decision, $category, $answer['severity'], $answer['confidence'], $requestId, $this->version(), $usd,
            array_column($hits, 'id'), $language);
    }

    /**
     * The language a person's text is written in, for the review of a language the eval set does not cover ('' when not
     * told). A guess for Latin letters rests on their marks alone, and one marked word is most often a name (São Paulo,
     * Kraków, Malmö) in an English request: such a guess counts only when two or more words carry a mark (review item 10;
     * a Latin text with no marks is not told apart here, deferred to P0b with the classifier's own language).
     */
    private static function languageOf(string $own): string
    {
        $guess = (string) (LanguageGuess::of($own) ?? '');
        if ($guess === '' || preg_match('/[^\P{L}\p{Latin}]/u', $own) === 1) { return $guess; }   // another script: its own
        preg_match_all('/\S*[^\x00-\x7F\P{Latin}]\S*/u', mb_strtolower($own, 'UTF-8'), $m);
        return count(array_unique($m[0])) >= 2 ? $guess : '';
    }

    /** The decision log's line, the ops ledger for a refusal, and an alert line for a severe signal. @param array<string, string> $context */
    private function record(Verdict $v, string $where, array $context, string $rendered, string $digest): void
    {
        $line = ['request_id' => $v->requestId, 'kind' => self::KIND_PERSON] + self::where($where, $context) + [
            'decision' => $v->decision, 'category' => $v->category, 'severity' => $v->severity, 'confidence' => $v->confidence,
            'rule_hits' => $v->ruleHits, 'policy_version' => $v->policyVersion, 'language' => $v->language, 'usd' => $v->usd,
            'cached' => $v->cached, 'digest' => $digest,
        ];
        if ($v->decision !== Verdict::ALLOW) { $line['text'] = DecisionLog::keptText($rendered); }
        // The alert and the keeping until closed are for sexual content involving minors only (N5): the classifier's severe
        // answer in that category, or a severe rule (every one of them is about minors). A severe answer in another category
        // (a weapon, a poison, self-harm) refuses as severe but is logged as any refusal, kept its 12 months.
        $severeHit = in_array('severe', array_map(fn(string $id): string => $this->severityOf($id), $v->ruleHits), true);
        $severe = ($v->decision !== Verdict::ALLOW && $v->severe() && $v->category === 'sexual_content') || $severeHit;
        if ($severe) { $line['severe_signal'] = true; }   // kept until the operator closes it (PolicyRetention)
        $this->log->append($line);
        if ($v->refused()) {
            $this->log->opsSpend($v->requestId, (string) ($context['workspace'] ?? ''), (string) ($context['account'] ?? ''), $where, $v->usd,
                (string) ($context['dataset'] ?? ''));
        }
        if ($severe) {
            // Said at once in the error log, which the operator's log watch reads; bin/hosted-health.php reports the decision
            // log's severe and review lines of the last 24 hours (HealthCheck::policyLines). The text stays in the decision log.
            error_log('SJ policy ALERT: a severe signal (' . $v->decision . ', ' . $v->requestId . ', workspace ' . ($context['workspace'] ?? '') . ')');
        }
    }

    private function severityOf(string $ruleId): string
    {
        foreach ($this->rules()->rules() as $r) {
            if ($r['id'] === $ruleId) { return $r['severity']; }
        }
        return 'normal';
    }

    /** @param array<string, string> $context @return array<string, string> */
    private static function where(string $where, array $context): array
    {
        $account = (string) ($context['account'] ?? '');
        if ($account === '') {
            try { $account = \App\Lib\Edition\Extensions::policy()->accountOf(); } catch (\Throwable) { $account = ''; }
        }
        return ['surface' => (string) ($context['channel'] ?? 'ui'), 'where' => $where, 'account' => $account,
            'workspace' => (string) ($context['workspace'] ?? ''), 'dataset' => (string) ($context['dataset'] ?? ''),
            'key_id' => (string) ($context['key'] ?? '')];
    }
}
