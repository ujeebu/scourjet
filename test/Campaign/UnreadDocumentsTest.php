<?php
namespace App\Test\Campaign;

use App\Lib\Harvester\Campaign\UnreadDocuments;
use PHPUnit\Framework\TestCase;

/** The documents a pass saw but could not read, per type, and how many were wanted rows' pages. */
final class UnreadDocumentsTest extends TestCase
{
    public function test_each_link_counts_once_per_type_and_rows_with_gaps_apart(): void
    {
        $u = new UnreadDocuments();
        $u->note('https://x.test/a.pdf');
        $u->note('https://x.test/a.pdf', true);
        $u->note('https://x.test/b.pdf');
        $u->note('https://x.test/c.docx', true);
        $u->note('https://x.test/page');   // a web page that failed: not a document

        $this->assertSame(['pdf' => ['links' => 2, 'rows' => 1], 'doc' => ['links' => 1, 'rows' => 1]], $u->summary());
        $this->assertSame("Skipped 2 PDFs and 1 Word file this search can't read yet (2 of them pages of rows with empty columns)", $u->line());
        $this->assertNull((new UnreadDocuments())->line());
    }
}
