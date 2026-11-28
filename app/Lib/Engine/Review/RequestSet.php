<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * The plan review's request set, read from its data file when first asked (never at construction: the web app builds it
 * for every request). A file that cannot be read, or an entry that is not a request, throws: the set is the operator's.
 */
final class RequestSet
{
    /** @var ?list<ReviewRequest> */
    private ?array $requests = null;

    /** @param \Closure(): list<ReviewRequest> $load */
    private function __construct(private readonly \Closure $load) {}

    /** The install's set (app/Config/engine/plan-review/requests.json). */
    public static function installed(): self
    {
        return self::fromFile(dirname(__DIR__, 3) . '/Config/engine/plan-review/requests.json');
    }

    public static function fromFile(string $path): self
    {
        return new self(static function () use ($path): array {
            $d = json_decode((string) @file_get_contents($path), true);
            if (!is_array($d) || !is_array($d['requests'] ?? null)) {
                throw new \RuntimeException('unreadable plan-review requests: ' . basename($path));
            }
            return array_map(static fn($r): ReviewRequest => ReviewRequest::fromArray(is_array($r) ? $r : []), array_values($d['requests']));
        });
    }

    /** @param list<ReviewRequest> $requests */
    public static function of(array $requests): self
    {
        return new self(static fn(): array => array_values($requests));
    }

    /** @return list<ReviewRequest> in the file's order */
    public function all(): array
    {
        if ($this->requests === null) {
            $all = ($this->load)();
            $ids = array_map(static fn(ReviewRequest $r): string => $r->id, $all);
            if (count($ids) !== count(array_unique($ids))) {
                throw new \RuntimeException('plan-review request ids must be unique');
            }
            $this->requests = $all;
        }
        return $this->requests;
    }

    public function get(string $id): ?ReviewRequest
    {
        foreach ($this->all() as $r) {
            if ($r->id === $id) { return $r; }
        }
        return null;
    }

    /** The request whose words are $text (spaces aside), when the set has one. */
    public function byText(string $text): ?ReviewRequest
    {
        $want = self::plain($text);
        foreach ($this->all() as $r) {
            if (self::plain($r->text) === $want) { return $r; }
        }
        return null;
    }

    public static function plain(string $text): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
