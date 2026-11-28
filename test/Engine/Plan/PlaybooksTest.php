<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\Plan\Playbook\Playbooks;
use App\Lib\Engine\Run\{ActionModel, PlanPriors};
use App\Lib\Harvester\Discovery\DiscoveryInput;
use App\Lib\Harvester\Frontier\{Cursor, FrontierStore};
use PHPUnit\Framework\TestCase;

/**
 * The playbook as data: parts and patterns with an owner and a version, composed per request, checked when loaded; generic
 * (no site, no country); preferences, never a prohibition without its justification and evidence.
 */
final class PlaybooksTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    /** @return array{parts: array<string, mixed>, patterns: array<string, mixed>} */
    private static function data(): array
    {
        $dir = dirname(__DIR__, 3) . '/app/Config/engine/playbooks';
        return ['parts' => json_decode((string) file_get_contents("$dir/parts.json"), true)['parts'],
            'patterns' => json_decode((string) file_get_contents("$dir/patterns.json"), true)['patterns']];
    }

    public function test_the_installed_playbook_loads_five_patterns_and_a_generic_path_each_part_owned_and_versioned(): void
    {
        $book = Playbooks::installed();
        $this->assertSame(['places', 'organisations_by_attribute', 'event_editions', 'members_of_named_source', 'open_postings', 'generic'], $book->patternIds());
        foreach (self::data()['parts'] as $id => $p) {
            $this->assertNotSame('', $p['owner'], $id);
            $this->assertIsInt($p['version'], $id);
            $this->assertArrayNotHasKey('prohibit', $p, "$id: preferences only today");
        }
    }

    public function test_the_data_names_no_site_and_no_country(): void
    {
        // What reaches the engine and the prompt; the supporting cases are the battery's case ids, references for the reviewer.
        $d = self::data();
        foreach (['parts', 'patterns'] as $k) {
            foreach ($d[$k] as $id => $x) { unset($d[$k][$id]['supporting_cases']); }
        }
        $text = strtolower(json_encode($d, JSON_UNESCAPED_UNICODE) . Playbooks::installed()->promptText());
        $countries = array_values(array_filter(array_map('trim', file(dirname(__DIR__) . '/fixtures/countries.txt'))));
        foreach ($countries as $c) {
            $this->assertDoesNotMatchRegularExpression('/(?<![\p{L}\p{N}])' . preg_quote(strtolower($c), '/') . '(?![\p{L}\p{N}])/u', $text, "names $c");
        }
        // The supporting cases name battery cases by their ids; a site would be a host with a dot.
        $this->assertDoesNotMatchRegularExpression('/[a-z0-9-]+\.(?:com|fr|de|es|pt|org|net|io|tech|eu)\b/', $text);
    }

    public function test_patterns_compose_a_request_that_combines_two(): void
    {
        $book = Playbooks::installed()->compose(['organisations_by_attribute', 'members_of_named_source', 'no_such_pattern']);
        $this->assertSame(['organisations_by_attribute', 'members_of_named_source'], $book->patterns);
        $this->assertArrayHasKey('discover.named_source_first', $book->parts);
        $this->assertArrayHasKey('qualify.attribute_on_own_page', $book->parts);
        $this->assertSame(['access.no_guessed_addresses'], array_values(array_filter(array_keys($book->parts), static fn(string $k): bool => $k === 'access.no_guessed_addresses')), 'a part shared by two patterns is there once');
        $this->assertSame(0.25, $book->factor('maps_search'));
        $this->assertSame('verification', $book->role('maps_search'));
        $this->assertSame(1.5, $book->factor('site_search'));
        $this->assertSame(1.0, $book->factor('videos_search'));
        $places = Playbooks::installed()->compose(['places', 'organisations_by_attribute']);
        $this->assertSame('discovery', $places->role('maps_search'), 'a preference never stacks into a ban: places keep Maps for discovery');
        $this->assertSame(1.0, $places->factor('maps_search'));
        $generic = Playbooks::installed()->compose([]);
        $this->assertSame(['generic'], $generic->patterns);
        $this->assertTrue($generic->generic);
    }

    public function test_a_playbook_that_breaks_its_rules_does_not_load(): void
    {
        $d = self::data();
        $bad = $d['parts'];
        unset($bad['entity.place']['owner']);
        $bad['discover.generic']['families'] = ['maps_search' => ['role' => 'finding', 'prior_factor' => 9]];
        $bad['detail.event_page']['prohibit'] = [['tool' => 'maps_search']];
        $patterns = $d['patterns'];
        $patterns['places']['parts'][] = 'detail.nowhere';
        try {
            Playbooks::fromArrays($bad, $patterns);
            $this->fail('loaded');
        } catch (\InvalidArgumentException $e) {
            foreach (['part entity.place: owner is required', "maps_search's role is one of", "maps_search's prior_factor is above 0 and at most 4",
                      'part detail.event_page: prohibition 0 needs a justification and its evidence', 'pattern places: no part detail.nowhere'] as $why) {
                $this->assertStringContainsString($why, $e->getMessage());
            }
        }
    }

    public function test_the_prompt_text_lists_the_patterns_and_the_parts_guidance(): void
    {
        $text = Playbooks::installed()->promptText();
        $this->assertStringContainsString('- organisations_by_attribute: when rows are organisations chosen by what they are', $text);
        $this->assertStringContainsString('- none fits: discover.generic', $text);
        $this->assertStringContainsString('- discover.lists_then_own_sites: Find organisations through web searches', $text);
    }

    public function test_with_the_switch_on_the_plans_patterns_weigh_its_families_and_maps_gets_no_cold_start_turn(): void
    {
        $body = ['v2' => ['patterns' => ['organisations_by_attribute'], 'actions' => [
            ['tool' => 'maps_search', 'query' => 'ai startup'], ['tool' => 'web_search', 'query' => 'ai startups list']]]];
        $this->parked([], ['playbook_parts']);   // on as committed: off first
        $off = PlanPriors::fromPlanBody($body);
        $this->assertSame([1.0, false], [$off->factor('search:maps'), $off->verifies('search:maps')]);
        $this->parked(['playbook_parts']);
        $on = PlanPriors::fromPlanBody($body);
        $this->assertSame([0.25, true, 1.0], [$on->factor('search:maps:fr'), $on->verifies('search:maps'), $on->factor('search:search')]);

        $frontier = FrontierStore::inMemory('s')->load();
        $frontier->add(Cursor::forInput(new DiscoveryInput('query', 'ai startup', ['search_type' => 'maps']), [], Cursor::FROM_PLAN));
        $frontier->add(Cursor::forInput(new DiscoveryInput('query', 'ai startups list'), [], Cursor::FROM_PLAN));
        $first = static fn(PlanPriors $p): string => (new ActionModel($p))->next($frontier, static fn(): bool => true)[0]->value;
        $this->assertSame('ai startup', $first($off), 'off: the plan put Maps first, and it runs first');
        $this->assertSame('ai startups list', $first($on), 'on: the web search runs first');
    }
}
