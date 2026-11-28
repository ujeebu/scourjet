<?php
namespace Taphra\Ai\Traits;

use Taphra\Ai\AI;
use Taphra\Cache\Cache;

/**
 * AiSummarizable DataStore trait — per-record AI summarization with caching.
 *
 * Usage:
 *   class ArticleDataStore extends AppDataStore {
 *     use \Taphra\Ai\Traits\AiSummarizable;
 *
 *     protected $summarizableColumns = ['body'];
 *     protected $summaryColumn       = 'ai_summary';
 *     protected $summaryPrompt       = 'Summarise the following in 2 sentences: {text}';
 *     protected $summaryCacheTtl     = 86400; // 24 hours
 *   }
 *
 *   $article = new ArticleDataStore();
 *   $article->read(42);
 *   echo $article->getSummary(); // cached AI summary
 */
trait AiSummarizable
{
    /** Columns to concatenate for summarization. */
    protected $summarizableColumns = [];

    /** DB column that stores the cached summary (optional — uses cache only if not set). */
    protected $summaryColumn = null;

    /** Prompt template. Use {text} placeholder for the content. */
    protected $summaryPrompt = 'Summarise the following text concisely in 2-3 sentences:\n\n{text}';

    /** Cache TTL in seconds (default 24 hours). */
    protected $summaryCacheTtl = 86400;

    /** AI provider name for summarization (default: config default). */
    protected $summaryProvider = null;

    /**
     * Get the AI-generated summary for the current active record.
     * Result is cached by record primary key.
     */
    public function getSummary(): string
    {
        if (empty($this->activeRecord)) {
            return '';
        }

        $pk      = $this->activeRecord[$this->getPrimaryKeyForSummary()] ?? null;
        $cacheKey = 'ai_summary_' . $this->objectName . '_' . $pk;

        // Check in-DB cache first
        if ($this->summaryColumn !== null) {
            $stored = $this->activeRecord[$this->summaryColumn] ?? '';
            if (!empty($stored)) {
                return $stored;
            }
        }

        // Check cache
        try {
            $cached = Cache::getInstance()->read($cacheKey);
            if ($cached !== null && $cached !== false) {
                return $cached;
            }
        } catch (\Throwable $e) {
            // silently skip
        }

        // Generate summary via AI
        $text    = $this->buildSummarizableText();
        if (empty($text)) {
            return '';
        }

        $prompt  = str_replace('{text}', $text, $this->summaryPrompt);
        try {
            $response = AI::provider($this->summaryProvider)->complete([
                ['role' => 'user', 'content' => $prompt],
            ]);
            $summary = trim($response['content']);
        } catch (\Throwable $e) {
            return '';
        }

        // Store in cache
        try {
            Cache::getInstance()->write($cacheKey, $summary, $this->summaryCacheTtl);
        } catch (\Throwable $e) {
            // silently skip
        }

        // Persist to DB column if configured
        if ($this->summaryColumn !== null && $pk !== null) {
            $this->update(
                [$this->getPrimaryKeyForSummary() => $pk],
                [$this->summaryColumn => $summary]
            );
        }

        return $summary;
    }

    /**
     * Invalidate the cached summary (call after content changes).
     */
    public function clearSummary(): void
    {
        $pk = $this->activeRecord[$this->getPrimaryKeyForSummary()] ?? null;
        if ($pk === null) {
            return;
        }
        $cacheKey = 'ai_summary_' . $this->objectName . '_' . $pk;
        try {
            Cache::getInstance()->delete($cacheKey);
        } catch (\Throwable $e) {
            // silently skip
        }
    }

    private function buildSummarizableText(): string
    {
        $parts = [];
        foreach ($this->summarizableColumns as $col) {
            $val = $this->activeRecord[$col] ?? '';
            if ($val !== '' && $val !== null) {
                $parts[] = strip_tags((string) $val);
            }
        }
        return implode("\n\n", $parts);
    }

    private function getPrimaryKeyForSummary(): string
    {
        return $this->primaryKey ?? 'id';
    }
}
