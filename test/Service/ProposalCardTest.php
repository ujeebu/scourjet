<?php
namespace Test\Service;

use App\Lib\Harvester\Service\ProposalCard;
use PHPUnit\Framework\TestCase;

/**
 * The proposal card (spec item 2): the planner's changes after a run as one card, "Suggested for run N", each with Apply,
 * Edit and Skip, all at once too with two or more; its view (ProposalCard) and the one partial that renders it
 * (_proposal_card.tpl.php).
 */
final class ProposalCardTest extends TestCase
{
    private const ADD = ['id' => 'a1b2c3d4e5f6', 'kind' => 'add_query', 'query' => 'dentists maarif', 'label' => "Search also: 'dentists maarif'",
        'why' => 'Most rows came from searches naming a district', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];
    private const LOWER = ['id' => '0f1e2d3c4b5a', 'kind' => 'lower_host', 'host' => 'example.org', 'label' => 'Read last: example.org',
        'why' => '', 'source' => 'self_check', 'state' => 'open', 'at' => '2026-11-21T09:00:00Z'];

    public function test_two_proposals_each_with_apply_edit_and_skip_and_both_at_once(): void
    {
        $card = ProposalCard::betweenRuns('ds 1', [self::ADD, self::LOWER], 2, 1);
        $this->assertSame('Suggested for run 2', $card['title']);
        $this->assertSame('The planner suggests these changes after run 1. Nothing changes until you apply them.', $card['hint']);
        $this->assertSame(['a1b2c3d4e5f6', '0f1e2d3c4b5a'], array_column($card['items'], 'key'));
        $this->assertSame(["Search also: 'dentists maarif'", 'Read last: example.org'], array_column($card['items'], 'label'));
        [$apply, $edit, $skip] = $card['items'][1]['actions'];
        $this->assertSame(['Apply', 'Apply: Read last: example.org', '/datasets/ds%201/proposals', ['accept[]' => '0f1e2d3c4b5a'], '#wb-state'],
            [$apply['label'], $apply['name'], $apply['post'], $apply['fields'], $apply['target']]);
        $this->assertSame(['Edit', 'Edit: Read last: example.org', 'Read last: example.org'], [$edit['label'], $edit['name'], $edit['fill']]);
        $this->assertSame(['Skip', ['skip[]' => '0f1e2d3c4b5a']], [$skip['label'], $skip['fields']]);
        $this->assertSame([['Apply all', ['accept[]' => 'all']], ['Skip all', ['skip[]' => 'all']]],
            array_map(static fn(array $a): array => [$a['label'], $a['fields']], $card['actions']));
    }

    public function test_one_proposal_is_said_as_one_and_has_no_all(): void
    {
        $card = ProposalCard::betweenRuns('d', [self::LOWER, ['state' => 'accepted'] + self::ADD], 3, 1);
        $this->assertSame('Suggested for run 3', $card['title']);
        $this->assertSame('The planner suggests this change after run 1. Nothing changes until you apply it.', $card['hint']);
        $this->assertCount(1, $card['items'], 'an answered proposal is not on the card');
        $this->assertSame([], $card['actions']);
    }

    public function test_a_run_not_known_is_not_named(): void
    {
        // A change made while a run went on, or one whose run is gone: "after run N - 1" would not be true.
        $this->assertSame('The planner suggests these changes. Nothing changes until you apply them.',
            ProposalCard::betweenRuns('d', [self::ADD, self::LOWER], 3)['hint']);
    }

    public function test_no_proposal_leaves_the_card_hidden_and_empty_for_the_regions_to_put_back(): void
    {
        $card = ProposalCard::betweenRuns('d', [['state' => 'skipped'] + self::ADD], 2, 1);
        $this->assertSame([], $card['items']);
        $this->assertSame('<section id="wb-proposals" class="proposals cc-card" data-proposal-card hidden></section>', trim(self::render($card, false)));
        $this->assertSame('<section id="wb-proposals" class="proposals cc-card" data-proposal-card hx-swap-oob="true" hidden></section>', trim(self::render($card, true)));
    }

    public function test_the_card_is_named_by_its_title_and_each_action_by_what_it_acts_on(): void
    {
        $html = self::render(ProposalCard::betweenRuns('d', [self::ADD, self::LOWER], 2, 1), true);
        $this->assertStringStartsWith('<section id="wb-proposals" class="proposals cc-card" data-proposal-card hx-swap-oob="true" aria-labelledby="wb-proposals-title">', trim($html));
        $this->assertStringContainsString('<h3 class="cc-card-t" id="wb-proposals-title">Suggested for run 2</h3>', $html);
        $this->assertStringContainsString('<li data-proposal="a1b2c3d4e5f6">', $html);
        // Apply posts the id to the route, whose answer is the state's regions.
        $this->assertStringContainsString('<form class="inline" method="post" action="/datasets/d/proposals" hx-post="/datasets/d/proposals" hx-target="#wb-state" hx-swap="outerHTML">'
            . '<input type="hidden" name="accept[]" value="a1b2c3d4e5f6"><button class="btn sm" type="submit" data-busy="Applying…" aria-label="Apply: Search also: &#039;dentists maarif&#039;">Apply</button></form>', $html);
        // Edit puts the words in the prompt (cc.js); without a script it is a link to the prompt.
        $this->assertStringContainsString('<a class="btn ghost sm" href="#cmp-text" data-cc-fill="Read last: example.org" aria-label="Edit: Read last: example.org">Edit</a>', $html);
        $this->assertStringContainsString('<input type="hidden" name="skip[]" value="all"><button class="btn ghost sm" type="submit" data-busy="Skipping…">Skip all</button>', $html);
        $this->assertStringContainsString('<small class="pr-why" dir="auto">Most rows came from searches naming a district</small>', $html);
        $this->assertSame(1, substr_count($html, 'class="pr-why"'), 'no empty reason');
    }

    public function test_a_before_and_after_line_reads_as_one_change(): void
    {
        // The change card (Task 10) says a change as what, before and after, in the same partial.
        $html = self::render(['id' => 'cc-p-x', 'class' => 'cc-proposal', 'tag' => 'div', 'title' => 'How I read your change', 'hint' => '', 'actions' => [],
            'items' => [['key' => 'where', 'label' => 'Where', 'from' => 'Casablanca', 'to' => 'Maarif, Casablanca', 'why' => '', 'actions' => []]]], false);
        $this->assertStringStartsWith('<div id="cc-p-x" class="cc-proposal cc-card" data-proposal-card role="group" aria-labelledby="cc-p-x-title">', trim($html));
        $this->assertStringContainsString('<span class="pr-l" dir="auto">Where</span> <span class="pr-ch" dir="auto"><s>Casablanca</s><span aria-hidden="true"> → </span>'
            . '<span class="sr-only"> changes to </span>Maarif, Casablanca</span>', $html);
    }

    public function test_the_run_named_is_the_self_checks_only_when_every_proposal_is_its_own(): void
    {
        $this->assertSame(1, ProposalCard::after([self::ADD, self::LOWER], 1));
        $this->assertNull(ProposalCard::after([self::ADD, ['source' => 'note'] + self::LOWER], 1), 'another source\'s may have come later');
        $this->assertNull(ProposalCard::after([], 1));
        $this->assertNull(ProposalCard::after([self::ADD], null), 'the run is not there');
    }

    public function test_a_change_card_answers_in_place_with_its_label_edit_and_its_searches_folded(): void
    {
        $reply = ['kind' => 'proposal', 'id' => 'chg_0123456789ab', 'summary' => 'How I read your change', 'note' => 'Company stays: the search needs it to tell rows apart.',
            'changes' => [['what' => 'Where', 'from' => 'Casablanca', 'to' => 'Maarif, Casablanca', 'detail' => []],
                ['what' => 'Searches', 'from' => '', 'to' => '2 removed', 'detail' => ['Removed: a', 'Removed: b']]],
            'effect' => ['rows' => null, 'credits' => null], 'actions' => ['apply', 'edit', 'skip'], 'apply_label' => 'Apply', 'fill' => 'only Maarif'];
        $card = ProposalCard::forReply('d 1', $reply);
        $this->assertSame(['cc-p-chg_0123456789ab', 'cc-proposal', 'div', ['change' => 'chg_0123456789ab'], ''], [$card['id'], $card['class'], $card['tag'], $card['data'], $card['effect']]);
        $this->assertSame(['Apply', 'Edit', 'Skip'], array_column($card['actions'], 'label'));
        $this->assertSame(['/datasets/d%201/assist/chg_0123456789ab/apply', 'closest .cc-x'], [$card['actions'][0]['post'], $card['actions'][0]['target']]);
        $this->assertSame('only Maarif', $card['actions'][1]['fill']);
        $html = self::render($card, false);
        $this->assertStringStartsWith('<div id="cc-p-chg_0123456789ab" class="cc-proposal cc-card" data-proposal-card data-change="chg_0123456789ab" role="group" aria-labelledby="cc-p-chg_0123456789ab-title">', trim($html));
        $this->assertStringContainsString('<p class="hint" dir="auto">Company stays: the search needs it to tell rows apart.</p>', $html);
        $this->assertStringContainsString('<li class="pr-change" data-proposal="1">', $html);
        $this->assertStringContainsString('<details class="pr-more"><summary>See the searches</summary><ul class="pr-detail"><li dir="auto">Removed: a</li><li dir="auto">Removed: b</li></ul></details>', $html);
        $this->assertSame(1, substr_count($html, '<details'), 'no fold for a line with no detail');

        // Nothing in the plan changes: no line, Apply says what it does; a card read against a plan that changed since: Read it again.
        $note = ProposalCard::forReply('d', ['changes' => [], 'apply_label' => 'Save as a note', 'summary' => 'Your change does not change the plan'] + $reply);
        $this->assertSame([[], ['Save as a note', 'Edit', 'Skip'], 'Saving…'], [$note['items'], array_column($note['actions'], 'label'), $note['actions'][0]['busy']]);
        $this->assertStringNotContainsString('pr-list', self::render($note, false), 'shown, with no empty list');
        $this->assertStringNotContainsString(' hidden', self::render($note, false));
        $again = ProposalCard::forReply('d', ['actions' => ['again', 'edit', 'skip']] + $reply);
        $this->assertSame(['Read it again', '/datasets/d/assist/chg_0123456789ab/again'], [$again['actions'][0]['label'], $again['actions'][0]['post']]);

        // Answered: what the answer said in place of the answers.
        $html = self::render(ProposalCard::forReply('d', ['answered' => 'Skipped. The plan is as it was.'] + $reply), false);
        $this->assertStringContainsString('<p class="cc-sys cc-answered" role="status"><span class="dot" aria-hidden="true"></span><span dir="auto">Skipped. The plan is as it was.</span></p>', $html);
        $this->assertStringNotContainsString('<form', $html);
    }

    public function test_the_engines_assistant_proposal_is_the_same_card_with_its_own_answers(): void
    {
        $card = ProposalCard::forReply('d', ['kind' => 'proposal', 'id' => 'p1', 'summary' => 'Leave out agencies', 'note' => '', 'changes' => [['what' => 'Keep', 'from' => '', 'to' => 'product companies only', 'detail' => []]],
            'effect' => ['rows' => 6, 'credits' => 12.0], 'actions' => ['apply', 'again', 'edit', 'skip'], 'apply_label' => 'Apply', 'fill' => '']);
        $this->assertSame([[], ['Apply', 'Skip'], '6 rows affected · about 12 credits'], [$card['data'], array_column($card['actions'], 'label'), $card['effect']],
            'no Read it again (its route has none), no Edit without words');
        $this->assertStringContainsString('<p class="hint pr-effect">6 rows affected · about 12 credits</p>', self::render($card, false));
        $this->assertNull(ProposalCard::forReply('d', ['kind' => 'command', 'name' => 'x', 'result' => 'y']));
        // No summary: titled all the same, so it is never left hidden with its answers.
        $untitled = ProposalCard::forReply('d', ['kind' => 'proposal', 'id' => 'p2', 'summary' => ' ', 'changes' => [], 'actions' => ['apply', 'skip']]);
        $this->assertSame(['A change to the plan', ['Apply', 'Skip']], [$untitled['title'], array_column($untitled['actions'], 'label')]);
        $this->assertStringNotContainsString(' hidden', self::render($untitled, false));
    }

    /** @param array<string, mixed> $card */
    private static function render(array $card, bool $oob): string
    {
        $h = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $oob = $oob ? ' hx-swap-oob="true"' : '';
        ob_start();
        include APP_VIEW_PATH . '/dataset/_proposal_card.tpl.php';
        return (string) ob_get_clean();
    }
}
