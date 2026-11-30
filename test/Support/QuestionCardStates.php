<?php
namespace App\Test\Support;

use App\Lib\Harvester\Domain\{SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Understanding\{Assignment, AssignmentReader, Understander};

/**
 * A production search's request ("Get me the list of ScourJet/Exa/Parallel competitors. Commerical and open
 * source") read as the questions-first prompt reads it, and a search seeded waiting on its questions as PlanWorkflow leaves it,
 * for the question card's tests and screenshots. Fakes only: no AI, no network.
 */
final class QuestionCardStates
{
    public const REQUEST = 'Get me the list of ScourJet/Exa/Parallel competitors. Commerical and open source';

    /** The reading: ScourJet unknown, its open choices with their stakes; $patch over it. @return array<string, mixed> */
    public static function reading(array $patch = []): array
    {
        return $patch + [
            'named' => [['name' => 'ScourJet', 'known' => false], ['name' => 'Exa', 'what' => 'an AI web search API', 'known' => true],
                ['name' => 'Parallel', 'what' => 'a web search API for AI agents', 'known' => true]],
            'lookups' => ['ScourJet'], 'kind' => 'web search API', 'kind_plural' => 'web search APIs', 'language' => 'en',
            'criteria' => 'offers a web search or retrieval API for AI agents, like Exa and Parallel, commercial or open source',
            'relation' => 'competitors', 'subject' => 'ScourJet/Exa/Parallel', 'confidence' => 'medium',
            'reason' => 'Exa and Parallel are AI web search APIs; ScourJet is not known.',
            'assumptions' => [
                ['about' => 'details', 'label' => 'Details', 'chose' => 'Name, website and pricing', 'alternatives' => ['Name, website, pricing and licence', 'Name and website only'],
                    'question' => 'Which details matter most for each competitor?', 'stakes' => 'medium'],
                ['about' => 'scope', 'label' => 'Tool types', 'chose' => 'Only AI web search APIs like Exa and Parallel',
                    'alternatives' => ['Also scrapers and crawlers', 'Also AI research agents'], 'question' => 'Which tools count as competitors?', 'stakes' => 'high'],
                ['about' => 'sources', 'label' => 'Where to look', 'chose' => 'Comparison sites and GitHub', 'alternatives' => ['Vendor sites only'],
                    'question' => 'Where should the search look?', 'stakes' => 'high'],
                ['about' => 'name', 'label' => 'ScourJet', 'chose' => 'An AI web search API like Exa', 'alternatives' => ['A web data harvesting tool', 'A plumbing hydro-jet service'],
                    'question' => 'What is ScourJet?', 'stakes' => 'high'],
                ['about' => 'time', 'label' => 'Active', 'chose' => 'Products available today', 'alternatives' => ['Also discontinued ones'],
                    'question' => 'Only products available today?', 'stakes' => 'low'],
            ],
        ];
    }

    /** The reading as the Understander makes it from reading(). */
    public static function read(array $patch = []): Assignment
    {
        return (new Understander(new AssignmentReader((new FakeLlm())->pushExtract(self::reading($patch)), 'm')))->understand(self::REQUEST);
    }

    /** A search in $storage waiting on the reading's questions, as PlanWorkflow leaves it; its id. */
    public static function waiting(string $storage): string
    {
        $svc = RunServiceFactory::fileBacked($storage, null, null, false);
        $a = self::read();
        $ds = $svc->createCustomDataset(WorkspaceContext::default(), self::REQUEST, [['name' => 'name', 'type' => 'string', 'required' => true]]);
        $svc->updateDataset($ds->id, [
            'request' => self::REQUEST, 'objective' => self::REQUEST,
            'sources' => ['mode' => 'search', 'understanding' => $a->toArray()],
            'search' => SearchState::fresh([])->with(['status' => 'waiting', 'pending' => ['step' => 'Understanding the request'] + Assignment::pendingOf($a->questions())
                + ['review_plan' => true, 'lang' => $a->language]])->toArray(),
        ]);
        return $ds->id;
    }
}
