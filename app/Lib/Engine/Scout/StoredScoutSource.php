<?php

declare(strict_types=1);

namespace App\Lib\Engine\Scout;

use App\Lib\Harvester\Domain\Dataset;

/**
 * The first answers a head-to-head run stored (bin/head-to-head.php, Test\Eval\HeadToHead): each case's answer of each arm, as
 * the battery's scorer reads a search (<run dir>/searches/<arm>/<case>.json). A search's answer is its case's, found by its
 * request (the case's request, as the battery creates the search), from the first arm that has rows for it ($arms in order:
 * an arm, then its fallback). No call is made.
 */
final class StoredScoutSource implements ScoutSource
{
    /** The arms whose answers came from a model with web search (Test\Eval\HeadToHead\Arm): the pages they cite exist. */
    public const WEB_ARMS = ['chatgpt', 'deep_research'];

    /** @var ?array<string, string> folded request => case */
    private ?array $cases = null;

    /** @param list<string> $arms the arms asked, in order (the first with rows for a case answers it) */
    public function __construct(private readonly string $dir, private readonly array $arms)
    {
        if ($arms === []) { throw new \InvalidArgumentException('a stored first answer names its arm'); }
        foreach ($arms as $arm) {
            if (preg_match('/^[a-z][a-z0-9_]*$/', $arm) !== 1) { throw new \InvalidArgumentException("not an arm: $arm"); }
            if (!is_dir($this->dir . '/searches/' . $arm)) { throw new \InvalidArgumentException("the head-to-head run $dir holds no answers of $arm (searches/$arm)"); }
        }
    }

    /** From its spec, `<run dir>:<arm>[,<fallback arm>...]` (Scout::ENV). @throws \InvalidArgumentException */
    public static function fromSpec(string $spec): self
    {
        $at = strrpos($spec, ':');
        if ($at === false) { throw new \InvalidArgumentException("a stored first answer is <head-to-head run dir>:<arm>[,<arm>]: $spec"); }
        $arms = array_values(array_filter(array_map('trim', explode(',', substr($spec, $at + 1))), 'strlen'));
        return new self(rtrim(substr($spec, 0, $at), '/'), $arms);
    }

    /** Its spec (fromSpec's). */
    public function spec(): string
    {
        return $this->dir . ':' . implode(',', $this->arms);
    }

    public function dir(): string
    {
        return $this->dir;
    }

    /** @return list<string> */
    public function arms(): array
    {
        return $this->arms;
    }

    public function answer(Dataset $d): ?ScoutAnswer
    {
        foreach (array_unique(array_filter([$d->request, $d->objective], 'strlen')) as $text) {
            $case = $this->caseOf($text);
            if ($case !== null) { return $this->forCase($case)['answer'] ?? null; }
        }
        return null;
    }

    /**
     * A case's first answer: its first arm's that holds rows, with that arm's name; null when none does (each arm failed, or
     * found nothing).
     *
     * @return ?array{arm: string, answer: ScoutAnswer}
     */
    public function forCase(string $case): ?array
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]*$/', $case) !== 1) { return null; }
        foreach ($this->arms as $arm) {
            $stored = json_decode((string) @file_get_contents("$this->dir/searches/$arm/$case.json"), true);
            if (!is_array($stored) || (array) ($stored['rows'] ?? []) === []) { continue; }
            $answer = ScoutAnswer::fromStoredSearch($stored, $arm . "'s answer in head-to-head " . basename($this->dir), in_array($arm, self::WEB_ARMS, true));
            if ($answer->rows !== []) { return ['arm' => $arm, 'answer' => $answer]; }
        }
        return null;
    }

    /** The case whose stored request is $request (spacing and case aside), or null. */
    public function caseOf(string $request): ?string
    {
        if ($this->cases === null) {
            $this->cases = [];
            foreach ($this->arms as $arm) {
                foreach (glob("$this->dir/searches/$arm/*.json") ?: [] as $f) {
                    $stored = json_decode((string) file_get_contents($f), true);
                    $asked = is_array($stored) && is_string($stored['dataset']['objective'] ?? null) ? self::fold($stored['dataset']['objective']) : '';
                    if ($asked !== '') { $this->cases[$asked] ??= basename($f, '.json'); }
                }
            }
        }
        return $this->cases[self::fold($request)] ?? null;
    }

    private static function fold(string $s): string
    {
        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $s)));
    }
}
