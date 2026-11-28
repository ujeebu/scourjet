<?php
namespace App\Test\Feedback;

use App\Lib\Harvester\Feedback\CorrectionApplier;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\SingleRecordExtractor;
use PHPUnit\Framework\TestCase;

class CorrectionApplierTest extends TestCase
{
    /** Build a fake scraper that always returns the given HTML. */
    private function scraper(string $html): ScrapeProvider
    {
        return new class($html) implements ScrapeProvider {
            public function __construct(private string $html) {}
            public function fetch(string $url, array $opts = []): string { return $this->html; }
        };
    }

    /**
     * When the re-extracted page exposes a real practice name + phone, apply() must return
     * a row with the real name overlaid on the existing (bad) name.
     */
    public function test_apply_returns_corrected_row_with_real_name(): void
    {
        // Page for the mondentiste URL now exposes a real clinic name + phone.
        $html = '<meta property="og:site_name" content="Cabinet Dentaire Al Fath">'
            . '<a href="tel:+212522001199">x</a>';

        $extractor = new SingleRecordExtractor($this->scraper($html));
        $applier   = new CorrectionApplier($extractor);

        $row = [
            'name'  => 'MonDentiste.ma',
            'url'   => 'https://www.mondentiste.ma/cabinet-al-fath',
            'phone' => '',
        ];

        $result = $applier->apply($row);

        $this->assertNotNull($result, 'apply() must return a corrected row, not null');
        $this->assertSame('Cabinet Dentaire Al Fath', $result['name'],
            'real name from re-extraction must replace the host-like name');
        $this->assertStringStartsWith('+212', $result['phone'],
            'phone from re-extraction must be merged in');
    }

    /**
     * When re-extraction yields nothing usable (null), apply() must return null — the row
     * remains unusable and should be dropped.
     */
    public function test_apply_returns_null_when_reextraction_yields_nothing(): void
    {
        // Empty page — no name, no value fields — extraction will return null.
        $html = '<html><body>Under construction</body></html>';

        $extractor = new SingleRecordExtractor($this->scraper($html));
        $applier   = new CorrectionApplier($extractor);

        $row = [
            'name' => 'MonDentiste.ma',
            'url'  => 'https://www.mondentiste.ma/empty-page',
        ];

        $result = $applier->apply($row);

        $this->assertNull($result, 'apply() must return null when re-extraction yields nothing');
    }

    /**
     * A row with no url must be returned unchanged — nothing to re-fetch.
     */
    public function test_apply_returns_row_unchanged_when_no_url(): void
    {
        // Scraper content doesn't matter — it should never be called.
        $html = '<html><body>irrelevant</body></html>';

        $extractor = new SingleRecordExtractor($this->scraper($html));
        $applier   = new CorrectionApplier($extractor);

        $row = ['name' => 'SomeName', 'phone' => '+212522001199'];

        $result = $applier->apply($row);

        $this->assertSame($row, $result, 'row without url must be returned unchanged');
    }

    /**
     * Fields already present in the original row but absent in the re-extracted record
     * must be preserved in the merged result (new values win; old values survive for
     * fields not covered by re-extraction).
     */
    public function test_apply_preserves_original_fields_not_overwritten_by_reextraction(): void
    {
        // Page has name + phone but no email — the original row's email must survive.
        $html = '<meta property="og:site_name" content="Cabinet Dentaire Amine">'
            . '<a href="tel:+212522003344">x</a>';

        $extractor = new SingleRecordExtractor($this->scraper($html));
        $applier   = new CorrectionApplier($extractor);

        $row = [
            'name'  => 'badname.ma',
            'url'   => 'https://cabinet-amine.ma/',
            'email' => 'contact@cabinet-amine.ma',   // not on the page, must survive
        ];

        $result = $applier->apply($row);

        $this->assertNotNull($result);
        $this->assertSame('Cabinet Dentaire Amine', $result['name']);
        $this->assertSame('contact@cabinet-amine.ma', $result['email'],
            'email from original row must be preserved when re-extraction did not find one');
    }
}
