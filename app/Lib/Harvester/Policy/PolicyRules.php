<?php
namespace App\Lib\Harvester\Policy;

use Symfony\Component\Yaml\Yaml;

/**
 * The content check's settings and rules, as data (app/Config/content-policy.yml; spec 4.4, step 2).
 * A rule is an id, a category of the usage policy, a severity (normal, or severe for sexual content
 * involving minors) and a pattern matched on the rules' forms of the text (PolicyNormalizer::forRules and
 * its leet() form). A hit is a hint for the classifier: rules never refuse, and none lets text skip
 * the classifier (there is no allow list).
 */
final class PolicyRules
{
    public const FILE = __DIR__ . '/../../../Config/content-policy.yml';

    /** @var array<string, self> */
    private static array $cache = [];

    /**
     * @param array<string, mixed> $settings
     * @param list<array{id: string, category: string, severity: string, pattern: string}> $rules
     */
    private function __construct(private readonly array $settings, private readonly array $rules, private readonly string $digest) {}

    public static function load(?string $file = null): self
    {
        $file ??= self::FILE;
        if (isset(self::$cache[$file])) { return self::$cache[$file]; }
        $raw = is_file($file) ? Yaml::parseFile($file) : null;
        if (!is_array($raw) || !is_array($raw['settings'] ?? null) || !is_array($raw['rules'] ?? null)) {
            throw new \RuntimeException('The content policy file is missing or unreadable: ' . $file);
        }
        $keys = UsagePolicy::keys();
        $rules = [];
        foreach ($raw['rules'] as $i => $r) {
            $id = (string) ($r['id'] ?? '');
            $cat = (string) ($r['category'] ?? '');
            $pattern = (string) ($r['pattern'] ?? '');
            if ($id === '' || !in_array($cat, $keys, true) || $pattern === '') {
                throw new \RuntimeException("Content policy rule #{$i} needs an id, a category of the usage policy and a pattern.");
            }
            if (@preg_match(self::regex($pattern), '') === false) {
                throw new \RuntimeException("Content policy rule {$id} has a pattern that does not compile.");
            }
            $rules[] = ['id' => $id, 'category' => $cat, 'severity' => ($r['severity'] ?? 'normal') === 'severe' ? 'severe' : 'normal', 'pattern' => $pattern];
        }
        // The digest holds only what a verdict depends on: the rules, the refusal thresholds and the languages the eval covers. The
        // transport (timeout, attempts, backoff), the size limit, the self-hosted switch and the comments never change a verdict,
        // so they are not part of the policy version (a change to them asks for no new recording).
        $semantic = ['rules' => $rules, 'refuse_confidence' => $raw['settings']['refuse_confidence'] ?? null,
            'refuse_confidence_with_hint' => $raw['settings']['refuse_confidence_with_hint'] ?? null,
            'severe_refuse_confidence' => $raw['settings']['severe_refuse_confidence'] ?? null,
            'eval_languages' => $raw['settings']['eval_languages'] ?? null];
        return self::$cache[$file] = new self($raw['settings'], $rules, hash('sha256', (string) json_encode($semantic, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }

    public function setting(string $name, mixed $default = null): mixed
    {
        return $this->settings[$name] ?? $default;
    }

    /** @return list<array{id: string, category: string, severity: string, pattern: string}> */
    public function rules(): array { return $this->rules; }

    /** A digest of what a verdict depends on (the rules, both refusal thresholds, eval_languages), part of the policy version. */
    public function digest(): string { return $this->digest; }

    /** A rule's pattern as a PCRE expression (u flag). */
    private static function regex(string $pattern): string
    {
        return '~' . str_replace('~', '\\~', $pattern) . '~u';
    }

    /**
     * The rules $text hits, on either of its rules' forms, in the file's order.
     * @return list<array{id: string, category: string, severity: string}>
     */
    public function hits(string $text): array
    {
        $plain = PolicyNormalizer::forRules($text);
        $forms = array_unique([$plain, PolicyNormalizer::leet($plain)]);
        $out = [];
        foreach ($this->rules as $r) {
            $re = self::regex($r['pattern']);
            foreach ($forms as $f) {
                if (preg_match($re, $f) === 1) {
                    $out[] = ['id' => $r['id'], 'category' => $r['category'], 'severity' => $r['severity']];
                    break;
                }
            }
        }
        return $out;
    }
}
