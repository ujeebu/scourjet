<?php

declare(strict_types=1);

namespace App\Test\Engine\Review;

use App\Lib\Engine\Review\RequestSet;
use App\Lib\Engine\Review\ReviewRequest;
use PHPUnit\Framework\TestCase;

/**
 * The plan review's request set (app/Config/engine/plan-review/requests.json), as the operator asked for it on 2026-11-23:
 * 40 requests, English 60% and French, Spanish and Arabic 40%, difficulty about a third each and spread across languages,
 * 10% unusual entity types, a quarter held out and balanced across language and difficulty.
 */
final class RequestSetTest extends TestCase
{
    /** @return list<ReviewRequest> */
    private static function all(): array
    {
        return RequestSet::installed()->all();
    }

    /** @param list<ReviewRequest> $rs @return array<string, int> */
    private static function by(array $rs, string $trait): array
    {
        $out = [];
        foreach ($rs as $r) { $out[$r->traits()[$trait]] = ($out[$r->traits()[$trait]] ?? 0) + 1; }
        ksort($out);
        return $out;
    }

    public function test_every_entry_has_its_fields_and_a_unique_slug(): void
    {
        $all = self::all();
        $this->assertCount(40, $all);
        $ids = array_map(static fn(ReviewRequest $r): string => $r->id, $all);
        $this->assertSame($ids, array_values(array_unique($ids)));
        foreach ($all as $r) {
            $this->assertMatchesRegularExpression(ReviewRequest::ID, $r->id);
            $this->assertContains($r->language, ['en', 'fr', 'es', 'ar'], $r->id);
            $this->assertContains($r->difficulty, ['easy', 'medium', 'hard'], $r->id);
            $this->assertNotSame('', $r->kind, $r->id);
            $this->assertGreaterThanOrEqual(30, mb_strlen($r->text), "$r->id reads as a request a person types");
            $this->assertStringStartsWith($r->language . '-', $r->id, 'the id names its language');
        }
    }

    public function test_english_is_sixty_percent_and_the_other_three_share_forty(): void
    {
        $this->assertSame(['ar' => 5, 'en' => 24, 'es' => 5, 'fr' => 6], self::by(self::all(), 'language'));
    }

    public function test_difficulty_is_about_a_third_each_and_spread_across_languages(): void
    {
        $d = self::by(self::all(), 'difficulty');
        foreach ($d as $level => $n) { $this->assertEqualsWithDelta(40 / 3, $n, 1.0, $level); }
        foreach (['en', 'fr', 'es', 'ar'] as $lang) {
            $mine = array_values(array_filter(self::all(), static fn(ReviewRequest $r): bool => $r->language === $lang));
            $this->assertCount(3, self::by($mine, 'difficulty'), "$lang has every difficulty");
        }
    }

    public function test_ten_percent_are_unusual_entity_types_one_of_them_held_out(): void
    {
        $unusual = array_values(array_filter(self::all(), static fn(ReviewRequest $r): bool => $r->unusual));
        $this->assertCount(4, $unusual);
        $this->assertCount(4, array_unique(array_map(static fn(ReviewRequest $r): string => $r->kind, $unusual)), 'four different kinds');
        $this->assertSame(['no' => 3, 'yes' => 1], self::by($unusual, 'held_out'));
        $kinds = array_map(static fn(ReviewRequest $r): string => $r->kind, $unusual);
        foreach (['videos', 'user profiles', 'images'] as $k) { $this->assertContains($k, $kinds); }
    }

    public function test_a_quarter_is_held_out_balanced_across_language_and_difficulty(): void
    {
        $held = array_values(array_filter(self::all(), static fn(ReviewRequest $r): bool => $r->heldOut));
        $this->assertCount(10, $held);
        $share = 10 / 40;
        foreach (self::by(self::all(), 'language') as $lang => $n) {
            $mine = self::by($held, 'language')[$lang] ?? 0;
            $this->assertGreaterThanOrEqual(1, $mine, "$lang has a held-out request");
            $this->assertEqualsWithDelta($n * $share, $mine, 1.0, "$lang's held-out share");
        }
        foreach (self::by(self::all(), 'difficulty') as $level => $n) {
            $this->assertEqualsWithDelta($n * $share, self::by($held, 'difficulty')[$level] ?? 0, 1.0, "$level's held-out share");
        }
    }

    public function test_the_scope_spans_the_kinds_asked_for(): void
    {
        $kinds = array_count_values(array_map(static fn(ReviewRequest $r): string => $r->kind, self::all()));
        foreach (['local businesses', 'users of a product', 'events', 'products and prices', 'job postings', 'research papers', 'people with roles', 'large list'] as $k) {
            $this->assertArrayHasKey($k, $kinds, $k);
        }
        $this->assertGreaterThanOrEqual(5, $kinds['companies by criteria'] ?? 0, 'B2B companies by criteria, the first market, several times');
    }

    public function test_a_bad_file_or_entry_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        RequestSet::of([ReviewRequest::fromArray(['id' => 'Bad Id', 'language' => 'en', 'text' => 'x', 'difficulty' => 'easy', 'kind' => 'k',
            'held_out' => false, 'unusual' => false])])->all();
    }
}
