<?php
namespace App\Test\Read;

use App\Lib\Harvester\Read\DocumentType;
use PHPUnit\Framework\TestCase;

/** A link's document type, from its extension, or its content type when known. */
final class DocumentTypeTest extends TestCase
{
    public function test_the_type_comes_from_the_extension_or_the_content_type(): void
    {
        $this->assertSame('pdf', DocumentType::of('https://x.test/files/Report%20Final.PDF?dl=1'));
        $this->assertSame('doc', DocumentType::of('https://x.test/a.docx'));
        $this->assertSame('ppt', DocumentType::of('https://x.test/a.pptx'));
        $this->assertSame('xls', DocumentType::of('https://x.test/a.xls'));
        $this->assertSame('image', DocumentType::of('https://x.test/a.webp'));
        $this->assertSame('video', DocumentType::of('https://x.test/a.mp4'));
        $this->assertSame('other', DocumentType::of('https://x.test/a.zip'));
        $this->assertNull(DocumentType::of('https://x.test/page.html'), 'a web page');
        $this->assertNull(DocumentType::of('https://x.test/about'));
        $this->assertSame('pdf', DocumentType::of('https://x.test/download?id=4', 'application/pdf; charset=binary'));
        $this->assertSame('doc', DocumentType::of('https://x.test/d', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'));
    }
}
