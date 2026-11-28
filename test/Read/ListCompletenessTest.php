<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\ListCompleteness;
use PHPUnit\Framework\TestCase;

/** Lists a listing shows cut short. Fixtures are made up. */
final class ListCompletenessTest extends TestCase
{
    public function test_a_marked_list_or_a_page_that_shows_every_list_at_one_small_length_is_cut_short(): void
    {
        $types = ['title' => 'string', 'authors' => 'string', 'journal' => 'string', 'address' => 'string'];
        $page = [
            ['title' => 'P1', 'authors' => 'Ann Lee, Bo Chan, Cy Diaz', 'journal' => 'J One', 'address' => '1 Main St, Springfield'],
            ['title' => 'P2', 'authors' => 'Dee Ek, Fay Gu, Hal Ito', 'journal' => 'J Two', 'address' => 'Elm Road, Shelbyville'],
            ['title' => 'P3', 'authors' => 'Ida Jo, Kim Lo', 'journal' => 'J One', 'address' => 'Oak Lane, Ogdenville'],
            ['title' => 'P4', 'authors' => 'Mo Ng, Ola Pi, Quin Ru', 'journal' => 'J Three'],
            ['title' => 'P5', 'authors' => 'Sam Tu et al.', 'journal' => 'J One'],
        ];
        $this->assertSame([0 => ['authors'], 1 => ['authors'], 3 => ['authors'], 4 => ['authors']], ListCompleteness::truncated($page, $types, 'title', ['address']));

        // Lists of every length: none is cut at a common cap; a marked one still is.
        $free = [['authors' => 'A Bo, C Do'], ['authors' => 'E Fo, G Ho, I Jo, K Lo, M No'], ['authors' => 'O Po, Q Ro, S To, U Vo, W Xo, Y Zo'], ['authors' => 'Ab Cd + 4 more']];
        $this->assertSame([3 => ['authors']], ListCompleteness::truncated($free, ['authors' => 'string'], null));
    }
}
