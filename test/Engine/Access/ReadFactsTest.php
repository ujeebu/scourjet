<?php

declare(strict_types=1);

namespace App\Test\Engine\Access;

use App\Lib\Engine\Access\{PageType, ReadError, ReadFacts};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * What the install remembers of reading a host's pages: never a ban on one failure, never a whole host, scoped by page type,
 * expiring, with one retry, cleared by a read that works; no address, no content, and none of our own failures.
 */
final class ReadFactsTest extends TestCase
{
    private const DAY = 86400;
    private const T0 = 1_800_000_000;

    private static function blocked(): ReadError
    {
        return ReadError::of('dir.test blocked the read, also on the higher proxy tier: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403"}');
    }

    public function test_one_failure_is_a_doubt_two_in_a_row_avoid_that_page_type_only(): void
    {
        $f = ReadFacts::inMemory();
        $f->failed('www.dir.test', PageType::LISTING, self::blocked(), self::T0);
        $this->assertSame(ReadFacts::DOUBT, $f->verdict('dir.test', PageType::LISTING, self::T0 + 60), 'one failure never bans');
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0 + 120);
        $this->assertSame(ReadFacts::AVOID, $f->verdict('dir.test', PageType::LISTING, self::T0 + 180));
        $this->assertSame(ReadFacts::OK, $f->verdict('dir.test', PageType::HOME, self::T0 + 180), 'its home page is another scope');
        $this->assertSame(ReadFacts::OK, $f->verdict('dir.test', PageType::DETAIL, self::T0 + 180), "its records' own pages too");
        $this->assertSame(ReadFacts::OK, $f->verdict('other.test', PageType::LISTING, self::T0 + 180));
    }

    public function test_an_avoided_page_type_is_retried_once_halfway_then_expires(): void
    {
        $f = ReadFacts::inMemory();
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0);
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0);
        $this->assertSame(ReadFacts::AVOID, $f->verdict('dir.test', PageType::LISTING, self::T0 + 6 * self::DAY));
        $this->assertSame(ReadFacts::RETRY, $f->verdict('dir.test', PageType::LISTING, self::T0 + 7 * self::DAY), 'a block lasts 14 days, retried at half');
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0 + 7 * self::DAY);
        $this->assertSame(ReadFacts::AVOID, $f->verdict('dir.test', PageType::LISTING, self::T0 + 8 * self::DAY), 'the retry failed: the wait starts again');
        $this->assertSame(ReadFacts::OK, $f->verdict('dir.test', PageType::LISTING, self::T0 + 22 * self::DAY), 'expired');
    }

    public function test_a_throttle_is_remembered_a_day_and_a_read_that_works_clears_its_page_type(): void
    {
        $f = ReadFacts::inMemory();
        $throttle = ReadError::of('recipe: board: Ujeebu /scrape returned HTTP 429: {"message":"API rate limit exceeded"}');
        $f->failed('board.test', PageType::LISTING, $throttle, self::T0);
        $f->failed('board.test', PageType::LISTING, $throttle, self::T0);
        $this->assertSame(ReadFacts::AVOID, $f->verdict('board.test', PageType::LISTING, self::T0 + 3600));
        $this->assertSame(ReadFacts::OK, $f->verdict('board.test', PageType::LISTING, self::T0 + self::DAY + 1));
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0);
        $f->failed('dir.test', PageType::LISTING, ReadError::of('Ujeebu /markdown returned HTTP 500: {"error":"Failed to fetch the URL"}'), self::T0);
        $this->assertSame(ReadFacts::DOUBT, $f->verdict('dir.test', PageType::LISTING, self::T0 + 1), 'two failures with two tools or reasons are one in a row each');
        $f->worked('dir.test', PageType::LISTING, self::T0 + 2);
        $this->assertSame(ReadFacts::OK, $f->verdict('dir.test', PageType::LISTING, self::T0 + 3));
    }

    public function test_our_failures_and_an_address_that_does_not_exist_are_not_kept(): void
    {
        $f = ReadFacts::inMemory();
        foreach (["LLM extraction failed after a retry: Property keys should match pattern", "The pass's credit cap: a /markdown request's worst cost does not fit the 5 credits it leaves",
                  'not found: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 404"}'] as $error) {
            $f->failed('dir.test', PageType::LISTING, ReadError::of($error), self::T0);
            $f->failed('dir.test', PageType::LISTING, ReadError::of($error), self::T0);
        }
        $this->assertSame([], $f->entries());
    }

    public function test_the_planner_is_told_host_page_type_reason_and_tool_no_address(): void
    {
        $f = ReadFacts::inMemory();
        $f->failed('https://www.dir.test/companies/list?page=2', PageType::LISTING, self::blocked(), self::T0);
        $f->failed('dir.test', PageType::LISTING, self::blocked(), self::T0 + 1);
        $f->failed('slow.test', PageType::HOME, ReadError::of('the read timed out after 60 s'), self::T0);
        $this->assertSame([
            'dir.test, its listing pages: blocked, 2 times in a row (last 2027-01-15, with markdown, also on the higher proxy tier): avoid',
            'slow.test, its home page: timeout, once (last 2027-01-15)',
        ], $f->lines(20, self::T0 + 2));
        $this->assertStringNotContainsString('companies', json_encode($f->entries()), 'no address is kept');
    }

    public function test_an_app_shell_is_kept_per_host_and_page_type_and_told_in_plain_words(): void
    {
        $shell = ReadError::of('app shell: the page is a JavaScript app that did not show its content in its /markdown read, also after waiting 5 s');
        $f = ReadFacts::inMemory();
        $f->failed('ted.example', PageType::LISTING, $shell, self::T0);
        $this->assertSame(ReadFacts::DOUBT, $f->verdict('ted.example', PageType::LISTING, self::T0 + 1));
        $f->failed('ted.example', PageType::LISTING, $shell, self::T0 + 2);
        $this->assertSame(ReadFacts::AVOID, $f->verdict('ted.example', PageType::LISTING, self::T0 + 3), 'the planner reaches it another way next time');
        $this->assertSame(ReadFacts::OK, $f->verdict('ted.example', PageType::DETAIL, self::T0 + 3));
        $this->assertSame(['ted.example, its listing pages: a JavaScript app that did not show its content, 2 times in a row (last 2027-01-15, with markdown): avoid'],
            $f->lines(20, self::T0 + 3));
        $this->assertSame(ReadFacts::RETRY, $f->verdict('ted.example', PageType::LISTING, self::T0 + 2 + 7 * self::DAY + 1), 'remembered 14 days, retried halfway');
        $this->assertSame(ReadFacts::OK, $f->verdict('ted.example', PageType::LISTING, self::T0 + 2 + 14 * self::DAY + 1));
    }

    public function test_a_pass_applies_its_observations_to_the_file_as_another_left_it(): void
    {
        $dir = TempDir::make('sj_readfacts_');
        try {
            $a = ReadFacts::inStorage($dir);
            $b = ReadFacts::inStorage($dir);
            $a->failed('dir.test', PageType::LISTING, self::blocked(), self::T0);
            $a->save(self::T0);
            $b->failed('dir.test', PageType::LISTING, self::blocked(), self::T0 + 10);
            $b->save(self::T0 + 10);
            $this->assertSame(ReadFacts::AVOID, ReadFacts::inStorage($dir)->verdict('dir.test', PageType::LISTING, self::T0 + 20), "both passes' failures count");
            $this->assertFileExists($dir . '/' . ReadFacts::FILE);
        } finally {
            TempDir::remove($dir, 'sj_readfacts_');
        }
    }
}
