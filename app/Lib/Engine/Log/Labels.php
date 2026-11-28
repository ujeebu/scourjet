<?php

declare(strict_types=1);

namespace App\Lib\Engine\Log;

use App\Lib\Engine\EngineChoice;
use App\Lib\Engine\Review\Review;
use App\Lib\Engine\Review\ReviewDataset;
use App\Lib\Engine\Review\ReviewParts;
use App\Lib\Harvester\Domain\Dataset;

/**
 * The planning log's `label` lines, written where the labels are saved: the operator's plan reviews (/admin/plans), a
 * person's marks on a v2 search's rows and cells (weak labels), the blind audits' verdicts on a search's cells. Each says
 * what it labels (label_type), its value, who gave it (label_source, and the reviewer's id: never an email), how sure it
 * is (confidence), and for an audit the probability its cell was drawn. Kept apart from the pass's raw yield: a label says
 * whether a row is right, the pass only what it kept. Never fails what saves the label.
 */
final class Labels
{
    public const PLAN_REVIEW = 'plan_review';
    public const ROW_MARK = 'row_mark';
    public const CELL_MARK = 'cell_mark';
    public const AUDIT_CELL = 'audit_cell';

    /** A review of a plan of the review set (the operator's own requests): its score's share as its value, each part's verdict. */
    public static function planReview(?string $storageDir, string $requestId, Review $review, ?string $reviewerId): void
    {
        $datasetId = ReviewDataset::ID_PREFIX . $requestId;
        $log = PlanningEvents::open($storageDir, null, $datasetId);
        if ($log === null) { return; }
        try {
            $parts = [];
            $good = 0;
            foreach ($review->parts as $part => $p) {
                $parts[] = ['part' => (string) $part, 'verdict' => (string) ($p['verdict'] ?? ''), 'take' => (string) ($p['take'] ?? ''),
                    'proposed' => (string) ($p['proposed'] ?? '')];
                if (($p['verdict'] ?? '') === Review::GOOD) { $good++; }
            }
            // Its value: the share of the parts accepted unchanged (the review's score, unrounded).
            $log->write('label', ['dataset_id' => $datasetId, 'request_id' => $requestId, 'plan_version' => $review->planVersion,
                'label_type' => self::PLAN_REVIEW, 'label_value' => $parts !== [] ? round($good / count($parts), 4) : 0.0, 'label_source' => 'operator',
                'reviewer' => self::reviewer($reviewerId ?? $review->by), 'confidence' => 1.0,
                'rubric_version' => 'review_parts:' . substr(sha1(implode(',', ReviewParts::keys())), 0, 8), 'parts' => $parts]);
        } catch (\Throwable $e) {
            $log->failed($e);
        }
    }

    /**
     * A person's marks on a v2 search's rows or cells (ReviewWorkflow, as LabelStore keeps them: MarkLabels): weak labels,
     * at the confidence planning-log.json gives them.
     *
     * @param list<array<string, mixed>> $labels the labels as stored
     */
    public static function marks(?string $storageDir, Dataset $ds, array $labels): void
    {
        if ($labels === [] || EngineChoice::of($ds->sources) !== EngineChoice::V2) { return; }
        $log = PlanningEvents::open($storageDir, $ds->workspaceId, $ds->id);
        if ($log === null) { return; }
        try {
            $confidence = $log->fields()->markConfidence();
            foreach ($labels as $l) {
                if (!empty($l['migrated'])) { continue; }   // an old mark moved into the label store: labelled when it was made
                $cell = is_string($l['column'] ?? null) && $l['column'] !== '';
                $mark = (string) ($l['mark'] ?? '');
                $code = is_string($l['code'] ?? null) && $l['code'] !== '' ? $l['code'] : null;
                $search = is_string($l['search'] ?? null) && $l['search'] !== '' ? $l['search'] : (is_string($ds->search['id'] ?? null) ? $ds->search['id'] : null);
                $log->write('label', ['dataset_id' => $ds->id, 'label_type' => $cell ? self::CELL_MARK : self::ROW_MARK,
                    'label_value' => $cell && $mark === 'cell' ? ($code ?? 'cell') : $mark, 'label_source' => 'person',
                    'reviewer' => self::reviewer($ds->workspaceId), 'confidence' => $confidence,
                    'row_id' => (string) ($l['row'] ?? ''), 'mark' => $mark, 'code' => $code,
                    'column' => $cell ? (string) $l['column'] : null, 'column_type' => is_string($l['field_type'] ?? null) ? $l['field_type'] : null,
                    'host' => (string) ($l['host'] ?? ''), 'cell_value' => is_scalar($l['value'] ?? null) ? (string) $l['value'] : null,
                    'text' => (string) ($l['text'] ?? '')], $search);
            }
        } catch (\Throwable $e) {
            $log->failed($e);
        }
    }

    /**
     * A blind audit's verdicts on a search's cells (bin/audit-judge.php): each judged cell's verdict, the judge's confidence,
     * and the probability the audit's sample drew the cell (null when the audit's file does not say it: never guessed).
     *
     * @param array<string, mixed> $dataset the search as stored (its workspace and id)
     * @param list<array<string, mixed>> $items the audit's items judged now ({cell, pass1|pass2: {verdict: {verdict, confidence}}})
     */
    public static function audit(?string $storageDir, array $dataset, array $items, int $pass, string $judgeModel, string $rubric): void
    {
        $id = (string) ($dataset['id'] ?? '');
        $log = PlanningEvents::open($storageDir, is_string($dataset['workspaceId'] ?? null) ? $dataset['workspaceId'] : null, $id);
        if ($log === null || $items === []) { return; }
        try {
            $search = is_string($dataset['search']['id'] ?? null) ? $dataset['search']['id'] : null;
            foreach ($items as $it) {
                $cell = (array) ($it['cell'] ?? []);
                $v = (array) ($it['pass' . $pass]['verdict'] ?? []);
                if (!is_string($v['verdict'] ?? null)) { continue; }
                $p = $cell['sampling_probability'] ?? null;
                $log->write('label', ['dataset_id' => $id, 'label_type' => self::AUDIT_CELL, 'label_value' => $v['verdict'],
                    'label_source' => 'audit_judge:pass' . $pass, 'reviewer' => null, 'teacher_version' => $judgeModel, 'rubric_version' => $rubric,
                    'confidence' => is_numeric($v['confidence'] ?? null) ? round((float) $v['confidence'], 4) : null,
                    'audit_sampling_probability' => is_numeric($p) ? round((float) $p, 6) : null,
                    'row_id' => (string) ($cell['row'] ?? ''), 'cell_id' => (string) ($cell['id'] ?? ''),
                    'column' => (string) ($cell['column'] ?? ''), 'column_type' => (string) ($cell['type'] ?? ''), 'host' => (string) ($cell['host'] ?? ''),
                    'cell_value' => is_scalar($cell['value'] ?? null) ? (string) $cell['value'] : null], $search);
            }
        } catch (\Throwable $e) {
            $log->failed($e);
        }
    }

    /** A reviewer as an id: a workspace id as it is, anything else (an email) as a short hash of it. */
    private static function reviewer(?string $who): ?string
    {
        $who = trim((string) $who);
        if ($who === '') { return null; }
        return preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $who) === 1 ? $who : 'r' . substr(sha1('reviewer:' . strtolower($who)), 0, 12);
    }
}
