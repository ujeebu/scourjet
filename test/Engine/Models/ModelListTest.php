<?php

declare(strict_types=1);

namespace App\Test\Engine\Models;

use App\Lib\Engine\Models\ModelList;
use PHPUnit\Framework\TestCase;

final class ModelListTest extends TestCase
{
    private static function page(array $ids, bool $more): array
    {
        return ['data' => array_map(fn ($id) => ['id' => $id], $ids), 'has_more' => $more, 'last_id' => end($ids) ?: null];
    }

    public function test_every_page_of_the_list_is_read(): void
    {
        $pages = ['' => self::page(['a', 'b'], true), 'b' => self::page(['c'], false)];
        $asked = [];
        $ids = ModelList::collect(function (?string $after) use ($pages, &$asked): array {
            $asked[] = $after;
            return $pages[$after ?? ''];
        });
        self::assertSame(['a', 'b', 'c'], $ids);
        self::assertSame([null, 'b'], $asked);
    }

    public function test_a_list_that_never_ends_throws_rather_than_returning_a_truncated_one(): void
    {
        $this->expectException(\RuntimeException::class);
        ModelList::collect(fn (?string $after): array => self::page(['x' . ($after ?? '')], true), 20);
    }

    public function test_a_page_that_says_more_without_a_cursor_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        ModelList::collect(fn (): array => ['data' => [['id' => 'a']], 'has_more' => true]);
    }

    public function test_an_empty_list_throws(): void
    {
        $this->expectException(\RuntimeException::class);
        ModelList::collect(fn (): array => ['data' => [], 'has_more' => false]);
    }
}
