<?php
namespace App\Test\Console;

use App\Console\HarvestReviewCommand;
use App\Lib\Harvester\Llm\FakeLlm;
use App\Lib\Harvester\Provider\ScrapeProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

class HarvestReviewCommandTest extends TestCase
{
    // -------------------------------------------------------------------------
    // Shared helpers
    // -------------------------------------------------------------------------

    /** Write a minimal job config YAML to a temp file and return its path. */
    private function writeTempJobConfig(): string
    {
        $path = sys_get_temp_dir() . '/harvest_review_job_' . uniqid() . '.yml';
        file_put_contents($path, <<<'YAML'
objective: "Find dentists in Casablanca"
schema:
  - {name: name,  type: string, required: true,  priority: high, role: identity}
  - {name: phone, type: phone,  required: false, priority: high, role: contact}
  - {name: url,   type: url,    required: false, priority: low,  role: meta}
sources:
  mode: search
  location: "Casablanca, Morocco"
YAML
        );
        return $path;
    }

    /**
     * Write a small "harvested rows" CSV (the kind produced by harvest:run).
     * Includes a row_id column plus the schema columns.
     */
    private function writeTempRowsCsv(string $dir): string
    {
        $path = $dir . '/rows_' . uniqid() . '.csv';
        $fh = fopen($path, 'w');
        fputcsv($fh, ['row_id', 'name', 'phone', 'url'], ',', '"', '');
        fputcsv($fh, ['1', 'Cabinet Dentaire Amine', '+212522001122', 'https://cabinet-amine.ma/'], ',', '"', '');
        fputcsv($fh, ['2', 'MonDentiste.ma',         '',              'https://www.mondentiste.ma/profile/123'], ',', '"', '');
        fputcsv($fh, ['3', 'Cabinet Benali',         '+212522003344', 'https://benali-dentiste.ma/'], ',', '"', '');
        fclose($fh);
        return $path;
    }

    /** Build a fake ScrapeProvider that returns canned HTML for any URL. */
    private function fakeScraper(string $html = '<html><body>irrelevant</body></html>'): ScrapeProvider
    {
        return new class($html) implements ScrapeProvider {
            public function __construct(private string $html) {}
            public function fetch(string $url, array $opts = []): string { return $this->html; }
        };
    }

    /** Return a propose-mode FakeLlm primed with a standard proposal response. */
    private function fakeProposeLlm(): FakeLlm
    {
        return (new FakeLlm())->pushExtract([
            'summary' => 'Row 2 has a host-like name; rest looks fine.',
            'blanket_guidance' => 'Prefer pages with a real clinic name over directory pages.',
            'pattern_rules' => [
                ['action' => 'correct', 'field' => 'name', 'contains' => '.ma', 'reason' => 'Name resembles host domain'],
            ],
            'row_marks' => [
                ['row_id' => 2, 'action' => 'correct', 'reason' => 'Name "MonDentiste.ma" is the directory host, not a real clinic'],
            ],
        ]);
    }

    /** Return an ingest-mode FakeLlm primed with a standard interpreter response. */
    private function fakeIngestLlm(): FakeLlm
    {
        return (new FakeLlm())->pushExtract([
            'guidance' => 'Exclude rows where the name matches the directory host domain.',
            'exclude_rules' => [
                ['field' => 'name', 'contains' => 'mondentiste'],
            ],
            'positives' => [],
            'negatives' => [],
            'reextract_rules' => [
                ['field' => 'name', 'contains' => '.ma', 'note' => 'Name resembles site host — re-extract for real clinic name'],
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Test 1 — propose: review CSV + summary are written correctly
    // -------------------------------------------------------------------------

    public function test_propose_writes_review_csv_and_summary(): void
    {
        $tmpDir = sys_get_temp_dir() . '/hrv_propose_' . uniqid();
        mkdir($tmpDir, 0775, true);

        $configPath = $this->writeTempJobConfig();
        $rowsCsv    = $this->writeTempRowsCsv($tmpDir);
        $llm        = $this->fakeProposeLlm();
        $scraper    = $this->fakeScraper();

        // We need to redirect storage to our temp dir.  Override storageDir by
        // subclassing the command with a test double.
        $tmpStorage = $tmpDir;
        $cmd = new class($llm, $scraper, $tmpStorage) extends HarvestReviewCommand {
            public function __construct(
                mixed $llm,
                mixed $scrape,
                private string $tmpStorage,
            ) {
                parent::__construct($llm, $scrape);
            }
            protected function storageDir(string $job): string { return $this->tmpStorage; }
            protected function steeringFile(string $job): string { return $this->tmpStorage . '/' . $job . '.steering.json'; }
        };

        $tester = new CommandTester($cmd);
        $tester->execute([
            '--config' => $configPath,
            '--mode'   => 'propose',
            '--rows'   => $rowsCsv,
        ]);

        $this->assertSame(0, $tester->getStatusCode(), 'propose should exit 0');

        $job = pathinfo($configPath, PATHINFO_FILENAME);
        $reviewCsv   = $tmpDir . '/' . $job . '.review.csv';
        $summaryTxt  = $tmpDir . '/' . $job . '.review-summary.txt';

        // Both files must exist.
        $this->assertFileExists($reviewCsv, 'review.csv must be created');
        $this->assertFileExists($summaryTxt, 'review-summary.txt must be created');

        // Summary content.
        $summary = file_get_contents($summaryTxt);
        $this->assertStringContainsString('host-like name', $summary);

        // Review CSV must start with a # guidance: line.
        $csvContent = file_get_contents($reviewCsv);
        $this->assertStringStartsWith('# guidance:', $csvContent,
            'review CSV must start with # guidance: line when blanket_guidance is non-empty');

        // The row with row_id=2 (MonDentiste.ma) must be pre-marked as "correct".
        $lines = explode("\n", trim($csvContent));
        // Find the data lines (skip comment + header).
        $dataLines = array_values(array_filter($lines, static fn($l) => !str_starts_with(ltrim($l), '#')));
        $this->assertGreaterThanOrEqual(2, count($dataLines), 'must have header + at least one data row');

        // Parse the header line.
        $header = str_getcsv($dataLines[0], ',', '"', '');
        $actionIdx = array_search('action', $header, true);
        $this->assertNotFalse($actionIdx, 'header must include "action" column');

        // Find the row that has "MonDentiste.ma" somewhere.
        $mondentisteRow = null;
        foreach (array_slice($dataLines, 1) as $line) {
            if ($line === '') continue;
            $cols = str_getcsv($line, ',', '"', '');
            if (in_array('MonDentiste.ma', $cols, true)) {
                $mondentisteRow = $cols;
                break;
            }
        }
        $this->assertNotNull($mondentisteRow, 'a row containing "MonDentiste.ma" must be present');
        $this->assertSame('correct', $mondentisteRow[$actionIdx],
            'MonDentiste.ma row must be pre-marked with action=correct');

        // Clean up.
        @unlink($configPath);
        @unlink($rowsCsv);
        @unlink($reviewCsv);
        @unlink($summaryTxt);
        @rmdir($tmpDir);
    }

    // -------------------------------------------------------------------------
    // Test 2 — ingest: steering.json written, correct row re-extraction ran
    // -------------------------------------------------------------------------

    public function test_ingest_writes_steering_json_and_runs_correction(): void
    {
        $tmpDir = sys_get_temp_dir() . '/hrv_ingest_' . uniqid();
        mkdir($tmpDir, 0775, true);

        $configPath = $this->writeTempJobConfig();
        $llm        = $this->fakeIngestLlm();

        // Real HTML that exposes a clinic name + phone so SingleRecordExtractor can
        // produce a non-null record for the "correct" row.
        $realHtml = '<meta property="og:site_name" content="Cabinet Dentaire El Fath">'
            . '<a href="tel:+212522009988">x</a>';
        $scraper = $this->fakeScraper($realHtml);

        // Write a review CSV with:
        //   - a leading "# guidance:" comment
        //   - a "correct" row (the mondentiste URL that the fake scraper will re-fetch)
        //   - an "exclude" row
        $from = $tmpDir . '/review.csv';
        $fh = fopen($from, 'w');
        fwrite($fh, "# guidance: Prefer real clinic names over directory placeholder names.\n");
        fputcsv($fh, ['action', 'reason', 'corrected_value', 'name', 'phone', 'url'], ',', '"', '');
        fputcsv($fh, ['correct', 'Name is the directory host, not a real clinic', '', 'MonDentiste.ma', '', 'https://www.mondentiste.ma/profile/123'], ',', '"', '');
        fputcsv($fh, ['exclude', 'Off-topic result, not a Casablanca dentist', '', 'Random Shop', '', 'https://shop.example.com/'], ',', '"', '');
        fclose($fh);

        $tmpStorage = $tmpDir;
        $cmd = new class($llm, $scraper, $tmpStorage) extends HarvestReviewCommand {
            public function __construct(
                mixed $llm,
                mixed $scrape,
                private string $tmpStorage,
            ) {
                parent::__construct($llm, $scrape);
            }
            protected function storageDir(string $job): string { return $this->tmpStorage; }
            protected function steeringFile(string $job): string { return $this->tmpStorage . '/' . $job . '.steering.json'; }
        };

        $tester = new CommandTester($cmd);
        $tester->execute([
            '--config' => $configPath,
            '--mode'   => 'ingest',
            '--from'   => $from,
        ]);

        $this->assertSame(0, $tester->getStatusCode(), 'ingest should exit 0');

        $job = pathinfo($configPath, PATHINFO_FILENAME);
        $steeringFile = $tmpDir . '/' . $job . '.steering.json';

        $this->assertFileExists($steeringFile, 'steering.json must be created after ingest');

        $profile = json_decode((string) file_get_contents($steeringFile), true);
        $this->assertIsArray($profile, 'steering.json must be valid JSON');

        // The guidance from the FakeLlm response must be saved.
        $this->assertNotEmpty($profile['guidance'] ?? '', 'guidance must be set in the steering profile');
        $this->assertStringContainsString('directory host', $profile['guidance'] ?? '');

        // exclude_rules must be populated.
        $this->assertNotEmpty($profile['exclude_rules'] ?? [], 'exclude_rules must be present');

        // reextract_rules from the fake LLM response must be in the profile.
        $this->assertNotEmpty($profile['reextract_rules'] ?? [], 're-extract rules must be present');

        // The correct row re-extraction must have run — the command output says so.
        $cmdOutput = $tester->getDisplay();
        $this->assertStringContainsString('correct:', $cmdOutput,
            'output must report the count of correct items processed');

        // Clean up.
        @unlink($configPath);
        @unlink($from);
        @unlink($steeringFile);
        @rmdir($tmpDir);
    }

    // -------------------------------------------------------------------------
    // Test 3 — missing options produce error exits
    // -------------------------------------------------------------------------

    public function test_missing_mode_returns_error(): void
    {
        $configPath = $this->writeTempJobConfig();
        $cmd = new HarvestReviewCommand(new FakeLlm(), $this->fakeScraper());
        $tester = new CommandTester($cmd);
        $tester->execute(['--config' => $configPath, '--mode' => 'invalid']);
        $this->assertSame(1, $tester->getStatusCode());
        @unlink($configPath);
    }

    public function test_missing_config_returns_error(): void
    {
        $cmd = new HarvestReviewCommand(new FakeLlm(), $this->fakeScraper());
        $tester = new CommandTester($cmd);
        $tester->execute(['--config' => '/nonexistent/path.yml', '--mode' => 'propose']);
        $this->assertSame(1, $tester->getStatusCode());
    }
}
