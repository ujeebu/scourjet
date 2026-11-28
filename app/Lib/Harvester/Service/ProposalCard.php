<?php
namespace App\Lib\Harvester\Service;

/**
 * A proposal card's view: changes the person answers before they apply, as one titled card (the one partial,
 * app/Views/dataset/_proposal_card.tpl.php). Each item is a change (its label, or what it changes from and to, and why)
 * with its own actions; the card has its own actions too.
 *
 * An action is a post (`post` the url, `fields` its hidden fields, `target` what the answer replaces, `busy` the label
 * while it is sent) or a fill (`fill`: the words put in the command center's prompt, cc.js; a link to the prompt without
 * a script). Each has its `label`, the name a screen reader says (`name`: the label and what it acts on, '' for the
 * label alone) and its `style` (primary or ghost).
 *
 * The view: {id, class, tag (section | div), title ('' for a card with nothing to say: kept hidden), hint, effect (what it
 * affects, '' for none), items [{key, label, from?, to?, why, detail?: list<string>, detailLabel?, actions}], actions,
 * answered (what the person's answer said, in place of the actions; '' while open), data (data-* attributes)}.
 *
 * - betweenRuns() is the planner's changes after a run (spec item 2: StrategyProposals' open ones, #wb-proposals), after()
 *   the run it names.
 * - forReply() is a proposal in the command center's feed (spec item 3: a change in words read by PlanChange, or the engine's
 *   assistant's), answered in place.
 */
final class ProposalCard
{
    /** The states a stored proposal is still open in: StrategyProposals::OPEN, and the names an older card took. */
    private const OPEN = ['', StrategyProposals::OPEN, 'pending', 'proposed'];

    /** A proposal's words when it has none of its own (its label, or its summary): the card is never left without a title. */
    public const UNTITLED = 'A change to the plan';

    /** What a change's folded detail is under (the searches it removes, adds or skips). */
    public const DETAIL_LABEL = 'See the searches';

    /** The answers a change card posts (PlanChange's: apply, again, skip), and the ones the engine's assistant takes. */
    private const CHANGE_ANSWERS = ['apply', 'again', 'skip'];
    private const ASSISTANT_ANSWERS = ['apply', 'skip'];

    /**
     * "Suggested for run N": each open proposal with Apply (accept[] its id), Edit (its words in the prompt) and Skip
     * (skip[] its id), posted to /datasets/{id}/proposals, whose answer is the state's regions; "Apply all" and "Skip all"
     * where there are two or more. Nothing changes until Apply. With none open the card has no item: the page keeps it
     * hidden, for an answer's regions to put back.
     *
     * @param list<array<string, mixed>> $proposals the search's proposals (Workbook::state()['proposals'])
     * @param int $nextRun the run they are for
     * @param ?int $after the run they followed, said when known (the self-check's, Workbook); never guessed, since a run
     *   may have gone on since
     * @return array{id: string, class: string, tag: string, title: string, hint: string, items: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     */
    public static function betweenRuns(string $datasetId, array $proposals, int $nextRun, ?int $after = null): array
    {
        $open = array_values(array_filter($proposals, static fn($p): bool => is_array($p) && is_string($p['id'] ?? null) && $p['id'] !== ''
            && in_array((string) ($p['state'] ?? ''), self::OPEN, true)));
        $card = ['id' => 'wb-proposals', 'class' => 'proposals', 'tag' => 'section', 'title' => '', 'hint' => '', 'items' => [], 'actions' => []];
        if ($open === []) { return $card; }

        $url = '/datasets/' . rawurlencode($datasetId) . '/proposals';
        $post = static fn(string $label, string $name, string $style, string $field, string $value, string $busy): array =>
            ['label' => $label, 'name' => $name, 'style' => $style, 'post' => $url, 'fields' => [$field . '[]' => $value], 'target' => '#wb-state', 'busy' => $busy];
        foreach ($open as $p) {
            $label = trim((string) ($p['label'] ?? ''));
            $label = $label !== '' ? $label : self::UNTITLED;
            $id = (string) $p['id'];
            $card['items'][] = ['key' => $id, 'label' => $label, 'why' => trim((string) ($p['why'] ?? '')), 'actions' => [
                $post('Apply', 'Apply: ' . $label, 'primary', 'accept', $id, 'Applying…'),
                ['label' => 'Edit', 'name' => 'Edit: ' . $label, 'style' => 'ghost', 'fill' => $label],
                $post('Skip', 'Skip: ' . $label, 'ghost', 'skip', $id, 'Skipping…'),
            ]];
        }
        $one = count($open) === 1;
        if (!$one) {
            $card['actions'] = [$post('Apply all', '', 'primary', 'accept', 'all', 'Applying…'), $post('Skip all', '', 'ghost', 'skip', 'all', 'Skipping…')];
        }
        $card['title'] = 'Suggested for run ' . $nextRun;
        $card['hint'] = 'The planner suggests ' . ($one ? 'this change' : 'these changes') . ($after !== null && $after > 0 ? ' after run ' . $after : '')
            . '. Nothing changes until you apply ' . ($one ? 'it' : 'them') . '.';
        return $card;
    }

    /**
     * One of an engine v2 search's reconsideration suggestions (Engine\Run\Suggestions, the parked reconsider_cards) as a card
     * of its own in the command center's feed: what it changes (the title), why (the hint) and its expected effect, with
     * Accept and Reject, each posted to /datasets/{id}/suggestions/{sid}/{answer}, whose answer is the state's regions. A note
     * (a column, a criterion: words code cannot apply) has Edit (its words in the prompt) in place of Accept. Accepted, it
     * says when it applies (from the next round while a run goes on, else to run $nextRun), with Undo until then.
     *
     * @param array<string, mixed> $s a suggestion as stored (open or accepted)
     * @return array<string, mixed>
     */
    public static function forSuggestion(string $datasetId, array $s, bool $runLive, int $nextRun): array
    {
        $sid = (string) ($s['id'] ?? '');
        $label = trim((string) ($s['label'] ?? '')) ?: self::UNTITLED;
        $url = '/datasets/' . rawurlencode($datasetId) . '/suggestions/' . rawurlencode($sid) . '/';
        $post = static fn(string $answer, string $text, string $style, string $busy): array =>
            ['label' => $text, 'name' => $text . ': ' . $label, 'style' => $style, 'post' => $url . $answer, 'fields' => [], 'target' => '#wb-state', 'busy' => $busy];
        $accepted = ($s['state'] ?? '') === \App\Lib\Engine\Run\Suggestions::ACCEPTED;
        $note = ($s['kind'] ?? '') === \App\Lib\Engine\Run\Suggestion::NOTE;
        $actions = $accepted ? [] : [
            $note ? ['label' => 'Edit', 'name' => 'Edit: ' . $label, 'style' => 'primary', 'fill' => $label] : $post('accept', 'Accept', 'primary', 'Accepting…'),
            $post('reject', 'Reject', 'ghost', 'Rejecting…'),
        ];
        return ['id' => 'cc-s-' . $sid, 'class' => 'cc-proposal cc-suggestion', 'tag' => 'div', 'title' => $label, 'hint' => (string) ($s['why'] ?? ''),
            'effect' => (string) ($s['effect'] ?? ''), 'items' => [], 'actions' => $actions,
            'answered' => $accepted ? 'Accepted. It applies ' . ($runLive ? 'from the next round.' : 'to run ' . $nextRun . '.') : '',
            'answeredActions' => $accepted ? [$post('undo', 'Undo', 'ghost', 'Undoing…')] : [], 'data' => ['suggestion' => $sid]];
    }

    /**
     * The run the open proposals followed, for betweenRuns() to say: the self-check's ($selfCheckRun, the run it followed by its
     * number on screen) when they are all its own (it proposes after its search's first run), else null (not said: another
     * source's may have come later). @param list<array<string, mixed>> $proposals
     */
    public static function after(array $proposals, ?int $selfCheckRun): ?int
    {
        if ($proposals === [] || array_filter($proposals, static fn(array $p): bool => ($p['source'] ?? '') !== 'self_check') !== []) { return null; }
        return $selfCheckRun;
    }

    /**
     * A change (a line of PlanChange's or AppliedChange's: what, from, to, detail) as a line of a card (_change_line): its
     * label, from and to, and its detail folded under DETAIL_LABEL; no reason, no action of its own.
     * @param array<string, mixed> $c @return array<string, mixed>
     */
    public static function line(array $c, string $key): array
    {
        return ['key' => $key, 'label' => (string) ($c['what'] ?? ''), 'from' => (string) ($c['from'] ?? ''), 'to' => (string) ($c['to'] ?? ''), 'why' => '',
            'detail' => array_values(array_map('strval', (array) ($c['detail'] ?? []))), 'detailLabel' => self::DETAIL_LABEL, 'actions' => []];
    }

    /**
     * A proposal reply (AssistReply, cleaned) as a card in the command center's feed: its summary the title, its note the hint
     * and what it affects (rows, credits) under it, each change a line of what, from and to with its detail folded (DETAIL_LABEL),
     * then the answers it offers, each posted to /datasets/{id}/assist/{pid}/{action}, whose answer is the exchange again (it
     * replaces the closest exchange): Apply, labelled as the reply says (Apply, or Save as a note), Read it again (a change
     * card's), Edit (the reply's words back in the prompt) and Skip. Once answered ($reply['answered']: what the answer said),
     * that line in their place. A change card (PlanChange's id) carries data-change with its id. A reply with no summary is
     * titled UNTITLED, so it is shown with its answers as release 63 showed it (a card with no title is kept hidden). Null for
     * any other reply.
     * The changes are told by their place on the card (a cleaned reply keeps no key).
     *
     * @param array<string, mixed> $reply
     */
    public static function forReply(string $datasetId, array $reply): ?array
    {
        if (($reply['kind'] ?? '') !== 'proposal') { return null; }
        $pid = (string) ($reply['id'] ?? '');
        $change = str_starts_with($pid, PlanChange::ID_PREFIX);
        $url = '/datasets/' . rawurlencode($datasetId) . '/assist/' . rawurlencode($pid) . '/';
        $post = static fn(string $action, string $label, string $style, string $busy): array =>
            ['label' => $label, 'name' => '', 'style' => $style, 'post' => $url . $action, 'fields' => [], 'target' => 'closest .cc-x', 'busy' => $busy];
        $answers = $change ? self::CHANGE_ANSWERS : self::ASSISTANT_ANSWERS;
        $note = (string) ($reply['apply_label'] ?? 'Apply') === PlanChange::NOTE_LABEL;
        $actions = [];
        foreach ((array) ($reply['actions'] ?? []) as $a) {
            $actions[] = match (true) {
                $a === 'apply' && in_array($a, $answers, true) => $post('apply', $note ? PlanChange::NOTE_LABEL : 'Apply', 'primary', $note ? 'Saving…' : 'Applying…'),
                $a === 'again' && in_array($a, $answers, true) => $post('again', 'Read it again', 'primary', 'Reading…'),
                $a === 'edit' && (string) ($reply['fill'] ?? '') !== '' => ['label' => 'Edit', 'name' => '', 'style' => 'ghost', 'fill' => (string) $reply['fill']],
                $a === 'skip' => $post('skip', 'Skip', 'ghost', 'Skipping…'),
                default => null,
            };
        }
        $items = [];
        foreach (array_values((array) ($reply['changes'] ?? [])) as $i => $c) { $items[] = self::line((array) $c, (string) $i); }
        $eff = (array) ($reply['effect'] ?? []);
        $effect = array_filter([($eff['rows'] ?? null) !== null ? number_format((int) $eff['rows']) . ((int) $eff['rows'] === 1 ? ' row' : ' rows') . ' affected' : '',
            ($eff['credits'] ?? null) !== null ? 'about ' . number_format((int) ceil((float) $eff['credits'])) . ' credits' : '']);
        $title = trim((string) ($reply['summary'] ?? ''));
        return ['id' => 'cc-p-' . $pid, 'class' => 'cc-proposal', 'tag' => 'div', 'title' => $title !== '' ? $title : self::UNTITLED, 'hint' => (string) ($reply['note'] ?? ''),
            'effect' => implode(' · ', $effect), 'items' => $items, 'actions' => array_values(array_filter($actions)),
            'answered' => (string) ($reply['answered'] ?? ''), 'data' => $change ? ['change' => $pid] : []];
    }
}
