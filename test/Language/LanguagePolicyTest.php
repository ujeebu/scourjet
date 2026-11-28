<?php
namespace Test\Language;

use App\Lib\Harvester\{ConfigSynthesizer, JobConfig, Planner};
use App\Lib\Harvester\Language\LanguagePolicy;
use App\Lib\Harvester\Llm\Llm;
use PHPUnit\Framework\TestCase;

/**
 * One language policy in the drafting prompts (M6): the drafter and the planner are told the same
 * thing, once: copy what is written as it is written, name the columns and the entity type in
 * the request's language, search in the search's languages; and nothing in them tells a request
 * in another language to name things in English (snake_case) or to check a city by its English name.
 */
final class LanguagePolicyTest extends TestCase
{
    private static function llm(array $out): Llm
    {
        return new class ($out) implements Llm {
            public array $asked = [];
            public function __construct(private readonly array $out) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array { $this->asked[] = $messages; return $this->out; }
        };
    }

    public function test_the_drafter_and_the_planner_share_the_language_policy(): void
    {
        $llm = self::llm(['name' => 'x', 'schema' => [['name' => 'nom', 'type' => 'string']], 'sources' => []]);
        (new ConfigSynthesizer($llm, 'm'))->synthesize('Collecter les dentistes à Rabat avec leur nom et leur téléphone');
        $drafter = $llm->asked[0][0]['content'];
        $llm = self::llm(['seed_queries' => ['dentistes Rabat']]);
        (new Planner($llm, 'm'))->plan(JobConfig::fromArray(['objective' => 'Collecter les dentistes à Rabat', 'schema' => [['name' => 'nom', 'type' => 'string']]]));
        $planner = $llm->asked[0][0]['content'];
        foreach (['drafter' => $drafter, 'planner' => $planner] as $who => $system) {
            $this->assertStringContainsString(LanguagePolicy::drafting(), $system, $who);
        }
        $this->assertStringContainsString('never translate', LanguagePolicy::drafting());
        $this->assertStringContainsString('in the language the request is written in', LanguagePolicy::drafting());
        $this->assertStringContainsString('sources.languages', LanguagePolicy::drafting());
    }

    public function test_no_english_only_naming_or_city_advice_is_left(): void
    {
        $llm = self::llm(['name' => 'x', 'schema' => [], 'sources' => []]);
        (new ConfigSynthesizer($llm, 'm'))->synthesize('x');
        $drafter = $llm->asked[0][0]['content'];
        $this->assertStringNotContainsString('snake_case', $drafter);
        $this->assertStringNotContainsString('geo:<City>', $drafter);
    }
}
