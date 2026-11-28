<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\PageLinkList;
use PHPUnit\Framework\TestCase;

/** A page read in parts gives each part the links of its own entries. Fixtures are made up. */
final class PageLinkListTest extends TestCase
{
    private const TEXT = "# Offers\nShop Alpha has it at 999.\n\nShop Beta has it at 1,049."
        . PageLinkList::HEADING
        . "- [Shop Alpha 999](https://alpha.example/p/1)\n- [https://alpha.example/p/1?img](https://alpha.example/p/1?img)\n- [Shop Beta 1,049](https://beta.example/p/2)\n- [About us](https://deals.example/about)";

    public function test_the_list_comes_apart_from_the_text(): void
    {
        [$body, $links] = PageLinkList::split(self::TEXT);
        $this->assertSame("# Offers\nShop Alpha has it at 999.\n\nShop Beta has it at 1,049.", $body);
        $this->assertCount(4, $links);
        $this->assertSame(['Shop Alpha 999', 'https://alpha.example/p/1'], $links[0]);
    }

    public function test_each_part_gets_the_links_whose_label_it_holds_and_the_unlabelled_ones_beside_them(): void
    {
        [, $links] = PageLinkList::split(self::TEXT);
        $parts = PageLinkList::spread(["# Offers\nShop Alpha has it at 999.", "Shop Beta has it at 1,049."], $links);

        $this->assertStringContainsString('(https://alpha.example/p/1)', $parts[0]);
        $this->assertStringContainsString('(https://alpha.example/p/1?img)', $parts[0], 'unlabelled: with the link before it');
        $this->assertStringNotContainsString('beta.example', $parts[0]);
        $this->assertStringContainsString('(https://beta.example/p/2)', $parts[1]);
        $this->assertStringContainsString('(https://deals.example/about)', $parts[1], 'a label no part holds: with the link before it');
        $this->assertStringNotContainsString('alpha.example', $parts[1]);
        $this->assertStringStartsWith('Shop Beta has it at 1,049.' . PageLinkList::HEADING, $parts[1]);
    }

    public function test_text_without_a_list_is_left_as_it_is(): void
    {
        $this->assertSame(['plain text', []], PageLinkList::split('plain text'));
        $this->assertSame(['a', 'b'], PageLinkList::spread(['a', 'b'], []));
    }
}
