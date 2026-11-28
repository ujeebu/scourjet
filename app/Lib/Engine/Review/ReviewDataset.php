<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

use App\Lib\Engine\EngineChoice;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Domain\DatasetStatus;
use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\DatasetRecords;
use App\Lib\Harvester\Service\PlanWorkflow;
use App\Lib\Harvester\Service\SearchLoop;

/**
 * The search a review request is planned on, in memory only: the setup's structure as planning saves it on a new search
 * (PlanWorkflow::planAndBegin: its schema, sources, providers, duplicate key, and the default limits with the structure's own
 * budget keys), on engine v2. It is never stored, so no workspace shows it.
 */
final class ReviewDataset
{
    /** What its id starts with (the request's id follows): a search no workspace shows, the operator's own. */
    public const ID_PREFIX = 'review-';

    /** @param array<string, mixed> $structure the synthesizer's output */
    public static function of(ReviewRequest $r, array $structure): Dataset
    {
        $sources = is_array($structure['sources'] ?? null) && $structure['sources'] !== [] ? $structure['sources'] : DatasetRecords::DEFAULT_SOURCES;
        $budget = array_replace(['max_credits_monthly' => 0], SearchLoop::defaultBudget(),
            array_intersect_key((array) ($structure['budget'] ?? []), array_flip(PlanWorkflow::SYNTHESIZED_BUDGET_KEYS)));
        return Dataset::fromArray([
            'id' => self::ID_PREFIX . $r->id,
            'workspaceId' => WorkspaceContext::default()->id,
            'name' => trim((string) ($structure['name'] ?? '')) !== '' ? (string) $structure['name'] : mb_substr($r->text, 0, 60),
            'templateKey' => 'prompt',
            'objective' => trim((string) ($structure['objective'] ?? '')) !== '' ? (string) $structure['objective'] : $r->text,
            'schema' => (array) ($structure['schema'] ?? []),
            'sources' => array_replace($sources, ['engine' => EngineChoice::V2]),
            'providers' => (array) ($structure['providers'] ?? []) ?: DatasetRecords::DEFAULT_PROVIDERS,
            'budget' => $budget,
            'dedupKey' => (array) ($structure['dedupKey'] ?? []),
            'output' => [],
            'status' => DatasetStatus::Draft->value,
            'stats' => [],
            'request' => $r->text,
        ]);
    }
}
