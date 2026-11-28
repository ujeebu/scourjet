<?php
namespace App\Lib\Harvester\Reveal;

use App\Lib\Harvester\Llm\Llm;

/**
 * Asks the reading LLM, once per host and page layout, which of a page's controls reveal the
 * fields the page lacks: it gets the page's interactive elements as a compact list
 * (RevealControls::interactive: tag, role, accessible name, text, a short CSS path; at most 150)
 * and the missing fields, and answers with a recipe as data. The answer is validated like any
 * recipe (RevealRecipe::fromArray: plain selectors and words, nothing on the deny list); an
 * invalid or dangerous one gives no recipe. The LLM never writes code: the reveal script is
 * static and only takes the recipe as a JSON value.
 */
final class RevealDiscovery
{
    private const SCHEMA = [
        'type' => 'object',
        'properties' => [
            'kinds' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => RevealVocabulary::KINDS]],
            'click' => [
                'type' => 'array',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'selector' => ['type' => 'string'],
                        'role' => ['type' => 'string'],
                        'text_pattern' => ['type' => 'string'],
                    ],
                ],
            ],
            'wait_for' => ['type' => 'string'],
            'capture_glob' => ['type' => 'string'],
            'max_clicks' => ['type' => 'integer'],
        ],
        'required' => ['click'],
    ];

    private const SYSTEM = <<<'TXT'
You choose which controls of a web page a visitor clicks to see values the page hides behind a
user action (a button that shows a phone number or an email, "read more", a tab, an accordion,
"load more"). You get the page's interactive elements, one per line as
`[n] tag | role | accessible name | text | css path`, and the fields the page lacks.

Answer with a recipe:
- click: the controls to click, in order, each with a `text_pattern` (a few plain words of its
  name or text), and optionally a `selector` (the css path given, or a shorter CSS selector that
  names the same element) and its `role`. A control without text may be named by a selector with
  an id or an attribute (`#id`, `[data-...]`) instead. A second step that appears only after the
  first click (a dialog's own button) may be named by its text_pattern alone.
- kinds: contact (it shows contact details), expand (it shows more text), load_more (it adds
  more entries).
- wait_for: a CSS selector of what appears once the value is shown, when you can tell.
- max_clicks: how many clicks it takes (at most 12).

Never name a control that logs in, signs up, subscribes, buys, pays, orders, deletes, sends,
books, accepts or rejects cookies, leaves the page, or shows a surcharged or premium number.
Selectors are plain CSS: no script. When no element reveals the missing fields, answer with an
empty click list.
TXT;

    public function __construct(
        private readonly Llm $llm,
        private readonly RevealVocabulary $vocabulary,
        private readonly string $model = '',
    ) {}

    /**
     * The recipe the LLM proposes for the page, validated, as source `learned` (it becomes one
     * once a probe page filled a field with it); null when it proposes none or an invalid one.
     *
     * @param list<string> $missing the fields the page lacks (names, with their type)
     * @param list<string> $kinds the kinds wanted
     */
    public function discover(string $html, array $missing, array $kinds = ['contact']): ?RevealRecipe
    {
        $elements = (new RevealControls($this->vocabulary))->interactive($html);
        if ($elements === []) {
            return null;
        }
        $lines = [];
        foreach ($elements as $i => $e) {
            $lines[] = '[' . $i . '] ' . implode(' | ', [$e['tag'], $e['role'], $e['name'], $e['text'], $e['path']]);
        }
        $user = "Missing fields: " . implode(', ', $missing) . "\nWanted kinds: " . implode(', ', $kinds)
            . "\n\nInteractive elements:\n" . implode("\n", $lines);
        try {
            $out = $this->llm->extract(self::SCHEMA, [['role' => 'system', 'content' => self::SYSTEM], ['role' => 'user', 'content' => $user]],
                $this->model !== '' ? ['model' => $this->model] : []);
        } catch (\Throwable) {
            return null;
        }
        if (!is_array($out) || !is_array($out['click'] ?? null) || $out['click'] === []) {
            return null;
        }
        $out['kinds'] = array_values(array_intersect((array) ($out['kinds'] ?? $kinds), RevealVocabulary::KINDS)) ?: $kinds;
        $out['source'] = 'learned';
        unset($out['verified_at'], $out['success_rate']);
        foreach (['wait_for', 'capture_glob'] as $k) {
            if (($out[$k] ?? null) === '') {
                unset($out[$k]);
            }
        }
        if (isset($out['max_clicks'])) {
            $out['max_clicks'] = max(1, min(RevealRecipe::MAX_CLICKS, (int) $out['max_clicks']));
        }
        return RevealRecipe::tryFrom($out, $this->vocabulary);
    }
}
