<?php
namespace App\Lib\Harvester\Knowledge;

/**
 * A user's mark that a cell's value is wrong (wrong value, wrong column, another entry's) on a
 * page a learned recipe read (RulesStore::recipeReadOf: the host's recipe reads) counts as that
 * recipe's failure: once its failures within the expiry reach $dropAfter it is dropped, and the
 * layout goes back to the reading LLM. The page is the cell's source url, as the label keeps it.
 */
final class RecipeMarks
{
    /** The cell reasons that say a value is wrong. */
    public const CODES = ['wrong_value', 'wrong_column', 'other_entity'];

    public function __construct(
        private readonly RulesStore $store,
        private readonly int $dropAfter = 1,
        private readonly int $expiryDays = RulesStore::DEFAULT_EXPIRY_DAYS,
    ) {}

    /** The same rule, counted against the recipes of $store (a workspace's own: KnowledgeScope). */
    public function withStore(RulesStore $store): self
    {
        return new self($store, $this->dropAfter, $this->expiryDays);
    }

    /**
     * @param list<array<string,mixed>> $labels the labels just appended (Feedback\MarkLabels)
     * @return int the marks counted against a recipe
     */
    public function note(array $labels, ?int $now = null): int
    {
        $n = 0;
        foreach ($labels as $l) {
            $url = (string) ($l['url'] ?? '');
            $host = (string) ($l['host'] ?? '');
            if (($l['mark'] ?? '') !== 'cell' || !in_array($l['code'] ?? '', self::CODES, true) || $url === '' || $host === '') {
                continue;
            }
            $read = $this->store->recipeReadOf($host, $url);
            if ($read === null) {
                continue;
            }
            $this->store->noteRecipeCheck($host, $read['layout'], $read['mode'], false, $url, $now, $this->expiryDays, $this->dropAfter);
            $n++;
        }
        return $n;
    }
}
