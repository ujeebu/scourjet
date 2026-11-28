<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Clock;
use App\Lib\Harvester\Provider\ScriptedScrape;

/**
 * A reveal through the scrape API's own page actions (proposal:
 * docs/proposals/ujeebu-page-actions-and-reveal.md): the recipe's clicks become `actions`
 * (click, then wait_for), its kinds and max_clicks the `reveal` block, its capture_glob
 * `capture_network`. The request carries the same rules the script follows: the deny list, the
 * per-action and whole-phase limits, the capture caps (same origin only). A text pattern is
 * matched as the script matches it (`text_match: folded_words`: lower case, accents and
 * punctuation dropped, whole words). The answer is the JSON wrapper (json=1): the page `html`,
 * per-action statuses, the reveal's per-control decisions, the captured `network` responses,
 * `usage`; its network entries are checked again (same origin, redacted) and its barrier codes
 * read as the script's (RevealResult::BARRIERS).
 *
 * Used only when harvester.yml reveal.driver says so (RevealDrivers).
 */
final class ActionsRevealDriver implements RevealDriver
{
    /** The scrape fields this driver needs the API to take. */
    public const FIELDS = ['actions', 'reveal', 'capture_network'];

    /** The API's barrier codes, as the script's barriers. */
    private const BARRIER_CODES = ['CAPTCHA' => 'captcha', 'LOGIN_WALL' => 'login', 'PAYWALL' => 'barrier_text', 'POLICY_BLOCKED' => 'barrier_text'];

    public function __construct(
        private readonly ScriptedScrape $scrape,
        private readonly RevealVocabulary $vocabulary,
    ) {}

    public function name(): string
    {
        return 'actions';
    }

    /** The scrape parameters of a reveal (but the url). @return array<string,mixed> */
    public function params(?RevealRecipe $recipe, RevealOptions $options): array
    {
        return $this->request($options->recipe($recipe), $options)[0];
    }

    /**
     * The request, and per action index the phrase its control is named by (a learned recipe
     * repeats it).
     *
     * @return array{0: array<string,mixed>, 1: array<int,string>}
     */
    private function request(RevealRecipe $recipe, RevealOptions $options): array
    {
        $limits = $options->limits + RevealScript::LIMITS;
        $actions = [];
        $phrases = [];
        foreach ($recipe->click as $c) {
            $a = ['type' => 'click'];
            if (isset($c['selector'])) { $a['selector'] = $c['selector']; }
            if (isset($c['role'])) { $a['role'] = $c['role']; }
            if (isset($c['text_pattern'])) {
                $a['text'] = $c['text_pattern'];
                $a['text_match'] = 'folded_words';
                $phrases[count($actions)] = RevealVocabulary::fold($c['text_pattern']);
            }
            $actions[] = $a;
            if ($recipe->waitFor !== null) {
                $actions[] = ['type' => 'wait_for', 'selector' => $recipe->waitFor];
            }
        }
        $params = array_merge($options->settings, ['js' => 1, 'json' => 1]);
        if ($actions !== []) {
            $params['actions'] = $actions;
        }
        // A recipe naming its clicks adds no auto clicks; the deny list and limits hold for both.
        $params['reveal'] = [
            'kinds' => $recipe->kinds,
            'max_clicks' => $recipe->isAuto() ? $recipe->maxClicks : 0,
            'deny' => $this->vocabulary->deny,
            'limits' => ['per_action_ms' => (int) $limits['per_click_ms'], 'total_ms' => (int) $limits['total_ms']],
        ];
        $params['capture_network'] = ['url_glob' => $recipe->captureGlob ?? '*', 'max_responses' => (int) $limits['capture_max'],
            'max_bytes' => (int) $limits['capture_chars'], 'same_origin' => true];
        return [$params, $phrases];
    }

    public function reveal(string $url, ?RevealRecipe $recipe, RevealOptions $options): RevealResult
    {
        $start = Clock::micro();
        [$params, $phrases] = $this->request($options->recipe($recipe), $options);
        $got = $this->scrape->scrapeScripted($url, $params);
        $json = json_decode($got['body'], true);
        if (!is_array($json)) {
            throw new \RuntimeException('the scrape answered page actions without its JSON wrapper');
        }
        $log = [];
        $barrier = null;
        foreach ((array) ($json['actions'] ?? []) as $i => $a) {
            if (!is_array($a)) { continue; }
            $code = strtoupper((string) ($a['code'] ?? ''));
            $barrier ??= self::BARRIER_CODES[$code] ?? null;
            $index = (int) ($a['index'] ?? $i);
            if (($a['type'] ?? 'click') === 'wait_for') { continue; }
            $ok = ($a['status'] ?? '') === 'ok';
            $log[] = array_filter(['label' => (string) ($a['label'] ?? ''), 'path' => (string) ($a['selector'] ?? ''), 'action' => $index,
                'phrase' => $phrases[$index] ?? null, 'decision' => $ok ? 'clicked' : 'skipped', 'reason' => $ok ? null : strtolower($code !== '' ? $code : (string) ($a['status'] ?? 'failed')),
                'changed' => $ok ? true : null], static fn($v): bool => $v !== null);
        }
        foreach ((array) ($json['reveal']['controls'] ?? []) as $c) {
            if (!is_array($c)) { continue; }
            $clicked = ($c['decision'] ?? '') === 'clicked';
            $reason = (string) ($c['reason'] ?? '');
            $log[] = array_filter(['label' => (string) ($c['label'] ?? ''), 'path' => (string) ($c['selector'] ?? ''),
                'phrase' => is_string($c['phrase'] ?? null) ? RevealVocabulary::fold($c['phrase']) : null, 'decision' => $clicked ? 'clicked' : 'skipped',
                'reason' => $clicked ? null : ($reason === 'priced_contact' ? 'priced' : $reason), 'changed' => $clicked ? true : null],
                static fn($v): bool => $v !== null);
        }
        $origin = self::origin($url);
        $captured = [];
        foreach ((array) ($json['network'] ?? []) as $n) {
            if (is_array($n) && is_string($n['url'] ?? null) && self::origin($n['url']) === $origin) {
                $captured[] = array_intersect_key($n, array_flip(['url', 'status', 'json', 'text', 'truncated']));
            }
        }
        $html = (string) ($json['html'] ?? $json['body'] ?? '');
        return new RevealResult($html, $log, Redaction::captured($captured), (int) $got['credits'],
            (float) ($json['usage']['browser_seconds'] ?? (Clock::micro() - $start)),
            !empty($json['reveal']['possible_premium_relay']), $barrier, ($json['status'] ?? 'ok') !== 'error', $this->name());
    }

    /** Scheme, host and port of a url, lower case. */
    private static function origin(string $url): string
    {
        $p = parse_url($url);
        if (!is_array($p) || empty($p['host'])) {
            return '';
        }
        $scheme = strtolower((string) ($p['scheme'] ?? ''));
        $port = $p['port'] ?? ($scheme === 'https' ? 443 : ($scheme === 'http' ? 80 : 0));
        return $scheme . '://' . strtolower((string) $p['host']) . ':' . $port;
    }
}
