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
    // Configuration: declare these on the DataStore (a trait cannot declare
    // them too, PHP rejects a class that redeclares a trait property with a
    // different default):
    //   protected $summarizableColumns = ['body'];   // text to summarise
    //   protected $summaryColumn       = null;       // DB column to keep it in (optional)
    //   protected $summaryPrompt       = '... {text}';
    //   protected $summaryCacheTtl     = 86400;      // seconds
    //   protected $summaryProvider     = null;       // null = config default

    /** The columns whose text is summarised: $summarizableColumns. */
    private function aiSummarizableColumns(): array { return (array) ($this->summarizableColumns ?? []); }
    /** The column that keeps the summary in the database: $summaryColumn, or null for the cache only. */
    private function aiSummaryColumn(): ?string { return $this->summaryColumn ?? null; }
    /** The prompt template: $summaryPrompt, where {text} is replaced by the record's text. */
    private function aiSummaryPrompt(): string { return (string) ($this->summaryPrompt ?? "Summarise the following text concisely in 2-3 sentences:\n\n{text}"); }
    /** Seconds a summary stays in the cache: $summaryCacheTtl, default 86400 (one day). */
    private function aiSummaryCacheTtl(): int { return (int) ($this->summaryCacheTtl ?? 86400); }
    /** The provider used to summarise: $summaryProvider, or null for the default provider. */
    private function aiSummaryProvider(): ?string { return $this->summaryProvider ?? null; }

    /**
     * Get the AI-generated summary for the current active record.
     * Result is cached by record primary key. A record without a primary key
     * value (not saved yet) is summarised but never cached or stored, since
     * all such records would share one cache entry.
     */
    public function getSummary(): string
    {
        if (empty($this->activeRecord)) {
            return '';
        }

        $pkColumn = $this->getPrimaryKeyForSummary();
        $pk       = $this->activeRecord[$pkColumn] ?? null;
        $hasKey   = $pk !== null && $pk !== '';
        $cacheKey = 'ai_summary_' . $this->objectName . '_' . $pk;

        // Check in-DB cache first
        if ($this->aiSummaryColumn() !== null) {
            $stored = $this->activeRecord[$this->aiSummaryColumn()] ?? '';
            if (!empty($stored)) {
                return $stored;
            }
        }

        // Check cache
        try {
            $cached = $hasKey ? Cache::getInstance()->read($cacheKey) : null;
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

        $prompt  = str_replace('{text}', $text, $this->aiSummaryPrompt());
        try {
            $response = AI::provider($this->aiSummaryProvider())->complete([
                ['role' => 'user', 'content' => $prompt],
            ]);
            $summary = trim($response['content']);
        } catch (\Throwable $e) {
            return '';
        }

        // Store in cache
        try {
            if ($hasKey) {
                Cache::getInstance()->write($cacheKey, $summary, $this->aiSummaryCacheTtl());
            }
        } catch (\Throwable $e) {
            // silently skip
        }

        // Persist to DB column if configured. Written by the framework, not
        // mass-assigned: straight to the connection (bound key), so
        // $fillable / $guarded do not drop the summary column.
        if ($this->aiSummaryColumn() !== null && $hasKey) {
            $this->connectionManager->update(
                new \Taphra\Criteria($pkColumn, '=', $pk),
                [$this->aiSummaryColumn() => $summary],
                $this->objectName,
                []
            );
            $this->activeRecord[$this->aiSummaryColumn()] = $summary;
        }

        return $summary;
    }

    /**
     * Invalidate the cached summary (call after content changes). With a
     * $summaryColumn the stored summary is emptied too, so the next
     * getSummary() makes a new one.
     */
    public function clearSummary(): void
    {
        $pkColumn = $this->getPrimaryKeyForSummary();
        $pk       = $this->activeRecord[$pkColumn] ?? null;
        if ($pk === null || $pk === '') {
            return;
        }
        $cacheKey = 'ai_summary_' . $this->objectName . '_' . $pk;
        try {
            Cache::getInstance()->delete($cacheKey);
        } catch (\Throwable $e) {
            // silently skip
        }

        // Written by the framework, like the summary itself (see getSummary()).
        if ($this->aiSummaryColumn() !== null) {
            $this->connectionManager->update(
                new \Taphra\Criteria($pkColumn, '=', $pk),
                [$this->aiSummaryColumn() => ''],
                $this->objectName,
                []
            );
            $this->activeRecord[$this->aiSummaryColumn()] = '';
        }
    }

    /**
     * The text to summarise: the non-empty $summarizableColumns values of the active record,
     * HTML tags stripped, separated by blank lines.
     */
    private function buildSummarizableText(): string
    {
        $parts = [];
        foreach ($this->aiSummarizableColumns() as $col) {
            $val = $this->activeRecord[$col] ?? '';
            if ($val !== '' && $val !== null) {
                $parts[] = strip_tags((string) $val);
            }
        }
        return implode("\n\n", $parts);
    }

    /** First primary-key column ($primaryKey holds column => details). */
    private function getPrimaryKeyForSummary(): string
    {
        $pk = $this->getPrimaryKey();
        return is_array($pk) && $pk !== [] ? (string) array_key_first($pk) : 'id';
    }
}
