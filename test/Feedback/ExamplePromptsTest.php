<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Extract\LlmExtractor;
use App\Lib\Harvester\Judge\RowJudge;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Row;
use PHPUnit\Framework\TestCase;

/**
 * Retrieval (F2): the reading and judging prompts carry the workspace's past marks on similar
 * pages as short lines, and stay exactly as they were when there are none (an earlier run's
 * recorded calls still answer them).
 */
class ExamplePromptsTest extends TestCase
{
    public function test_the_reading_prompts_carry_the_lines_for_the_page_and_are_unchanged_without(): void
    {
        $plain = new FakeLlm();
        $plain->pushExtract(['rows' => []])->pushExtract([]);
        (new LlmExtractor($plain, 'm'))->rows('page', ['name', 'phone'], 'https://dir.example/shops/a-1');
        (new LlmExtractor($plain, 'm'))->record('page', ['name', 'phone'], 'https://dir.example/shops/a-1');

        $llm = new FakeLlm();
        $llm->pushExtract(['rows' => []])->pushExtract([])->pushExtract(['rows' => []]);
        $asked = [];
        $x = new LlmExtractor($llm, 'm');
        $x->useExamples(static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return $url === '' ? [] : ['- On dir.example/shops/*: the phone "0522" belonged to another entry or to the site itself.'];
        });
        $x->rows('page', ['name', 'phone'], 'https://dir.example/shops/a-1');
        $x->record('page', ['name', 'phone'], 'https://dir.example/shops/a-1');
        $x->rows('page', ['name', 'phone']);

        $this->assertSame(['https://dir.example/shops/a-1', 'https://dir.example/shops/a-1', ''], $asked);
        foreach ([0, 1] as $i) {
            $this->assertSame($plain->calls[$i]['messages'][0], $llm->calls[$i]['messages'][0], 'the instructions never change');
            $user = (string) $llm->calls[$i]['messages'][1]['content'];
            $this->assertStringStartsWith('PAST CORRECTIONS BY THE USER ON SIMILAR PAGES', $user, 'the lines are data, in the user message');
            $this->assertStringContainsString('never output their values', $user);
            $this->assertStringContainsString('the phone "0522" belonged to another entry', $user);
            $this->assertStringEndsWith((string) $plain->calls[$i]['messages'][1]['content'], $user, 'the page text follows as it was');
        }
        $this->assertSame($plain->calls[0]['messages'], $llm->calls[2]['messages'], 'no lines: the prompt is unchanged');
    }

    public function test_the_judge_prompt_carries_the_lines_for_the_rows_pages(): void
    {
        $llm = (new FakeLlm())->pushExtract(['verdicts' => []])->pushExtract(['verdicts' => []]);
        $judge = new RowJudge($llm, 'm');
        $rows = [new Row(data: ['name' => 'A'], provenance: ['url' => 'https://dir.example/shops?page=2'])];
        $judge->judgeBatch($rows, 'Find shops', ['name']);
        $judge->useExamples(static fn(array $rs): array => ['- On dir.example/shops: "All shops" was not an entry (a category, a directory or a list page).']);
        $judge->judgeBatch($rows, 'Find shops', ['name']);

        $before = $llm->promptText(0);
        $after = $llm->promptText(1);
        $this->assertStringNotContainsString('PAST DECISIONS', $before);
        $this->assertStringStartsWith((string) $llm->calls[0]['messages'][1]['content'], (string) $llm->calls[1]['messages'][1]['content']);
        $this->assertStringContainsString('PAST DECISIONS BY THE USER ON SIMILAR ROWS', $after);
        $this->assertStringContainsString('never output their values', $after);
        $this->assertStringContainsString('"All shops" was not an entry', $after);
    }
}
