<?php
namespace App\Console;

use App\Lib\Harvester\Feedback\CorrectionApplier;
use App\Lib\Harvester\Feedback\FeedbackCsv;
use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Http\CurlHttpTransport;
use App\Lib\Harvester\JobConfig;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Provider\ProviderResolver;
use App\Lib\Harvester\Provider\ScrapeProvider;
use App\Lib\Harvester\SingleRecordExtractor;
use App\Lib\Harvester\Steering\FeedbackInterpreter;
use App\Lib\Harvester\Steering\FeedbackProposer;
use App\Lib\Harvester\Steering\SteeringProfile;
use App\Lib\Harvester\CostMeter;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Taphra\Ai\AI;

#[AsCommand(name: 'harvest:review', description: 'AI-propose data-quality review CSV, or ingest an edited review CSV to update the steering profile')]
class HarvestReviewCommand extends Command
{
    /**
     * @param ?Llm           $llm    AI critic / interpreter (null = build real TaphraLlm)
     * @param ?ScrapeProvider $scrape Scrape provider for correction re-extraction (null = resolve from catalog)
     */
    public function __construct(
        private readonly ?Llm $llm = null,
        private readonly ?ScrapeProvider $scrape = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('config', null, InputOption::VALUE_REQUIRED, 'Job config YAML path')
            ->addOption('mode', null, InputOption::VALUE_REQUIRED, 'propose or ingest')
            ->addOption('rows', null, InputOption::VALUE_REQUIRED, 'CSV of harvested rows (for --mode=propose)')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Edited review CSV path (for --mode=ingest)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $path = (string) $input->getOption('config');
        $mode = (string) $input->getOption('mode');

        if ($path === '' || !is_readable($path)) {
            $output->writeln('<error>--config must point to a readable job YAML</error>');
            return 1;
        }
        if ($mode !== 'propose' && $mode !== 'ingest') {
            $output->writeln('<error>--mode must be "propose" or "ingest"</error>');
            return 1;
        }

        $config = JobConfig::fromFile($path);
        $job = pathinfo($path, PATHINFO_FILENAME);
        $models = $config->models();

        // Build real LLM + scrape provider when not injected (production path).
        $llm = $this->llm;
        $scrape = $this->scrape;
        if ($llm === null || $scrape === null) {
            AI::configure([
                'default_provider' => 'anthropic',
                'providers' => ['anthropic' => [
                    'api_key' => getenv('ANTHROPIC_API_KEY') ?: '',
                    'model' => \App\Lib\Harvester\Llm\Models::strong(),
                ]],
            ]);
            if ($llm === null) {
                $llm = new TaphraLlm($models['interpreter']);
            }
            if ($scrape === null) {
                $catalog = ProviderCatalog::fromFile(__DIR__ . '/../Config/providers.yml');
                $meter = new CostMeter();
                $providers = (new ProviderResolver(
                    $catalog,
                    new CurlHttpTransport(45),
                    $meter,
                    (array) getenv(),
                ))->resolve($config->providers());
                $scrape = $providers->scrape;
            }
        }

        return $mode === 'propose'
            ? $this->runPropose($input, $output, $config, $job, $models, $llm)
            : $this->runIngest($input, $output, $config, $job, $models, $llm, $scrape);
    }

    // -------------------------------------------------------------------------
    // propose
    // -------------------------------------------------------------------------

    private function runPropose(
        InputInterface $input,
        OutputInterface $output,
        JobConfig $config,
        string $job,
        array $models,
        Llm $llm,
    ): int {
        $rowsCsv = (string) $input->getOption('rows');
        if ($rowsCsv === '' || !is_readable($rowsCsv)) {
            $output->writeln('<error>--rows must point to a readable harvested-rows CSV</error>');
            return 1;
        }

        // Parse the rows CSV (plain csv with header; row_id column expected).
        $rows = $this->parsePlainCsv($rowsCsv);
        if ($rows === []) {
            $output->writeln('<error>--rows CSV is empty or unreadable</error>');
            return 1;
        }

        $fb = HarvesterConfig::fromFile(__DIR__ . '/../Config/harvester.yml')->feedback();
        $schemaNames = array_map(static fn($f) => $f->name, $config->schema());

        $proposal = (new FeedbackProposer($llm, $models['interpreter']))
            ->propose($config->objective(), $rows, $schemaNames, $fb);

        // Build lookup: row_id => {action, reason}
        $marksById = [];
        foreach ($proposal['row_marks'] as $mark) {
            $rid = (string) ($mark['row_id'] ?? '');
            if ($rid !== '') {
                $marksById[$rid] = $mark;
            }
        }

        // Determine output dir.
        $storageDir = $this->storageDir($job);
        @mkdir($storageDir, 0775, true);

        $reviewCsv = $storageDir . '/' . $job . '.review.csv';
        $summaryTxt = $storageDir . '/' . $job . '.review-summary.txt';

        // Write review CSV.
        $this->writeReviewCsv($reviewCsv, $rows, $schemaNames, $marksById, $proposal['blanket_guidance']);

        // Write summary.
        file_put_contents($summaryTxt, $proposal['summary']);

        $output->writeln('<info>Summary:</info>');
        $output->writeln($proposal['summary']);
        $output->writeln('');
        $output->writeln("<info>Review CSV written to:</info> {$reviewCsv}");
        $output->writeln('Edit the review CSV (set action=exclude/boost/correct, fill corrected_value for correct rows),');
        $output->writeln("then run: php taphra harvest:review --config={$this->inputPath($job)} --mode=ingest --from={$reviewCsv}");

        return 0;
    }

    /**
     * @param array<string,array{action?:string,reason?:string}> $marksById
     * @param list<string> $schemaNames
     */
    private function writeReviewCsv(
        string $path,
        array $rows,
        array $schemaNames,
        array $marksById,
        string $blanketGuidance,
    ): void {
        $fh = fopen($path, 'w');
        if ($fh === false) {
            throw new \RuntimeException("Cannot write review CSV: $path");
        }

        // Leading guidance comment.
        if ($blanketGuidance !== '') {
            fwrite($fh, '# guidance: ' . str_replace("\n", ' ', $blanketGuidance) . "\n");
        }

        // Header: action, reason, corrected_value, <schema cols>.
        $header = array_merge(['action', 'reason', 'corrected_value'], $schemaNames);
        fputcsv($fh, $header, ',', '"', '');

        foreach ($rows as $row) {
            $rowId = (string) ($row['row_id'] ?? '');
            $mark = $marksById[$rowId] ?? null;

            $line = [
                'action'          => $mark !== null ? (string) ($mark['action'] ?? '') : '',
                'reason'          => $mark !== null ? (string) ($mark['reason'] ?? '') : '',
                'corrected_value' => '',
            ];
            // Append schema-column values from the row.
            foreach ($schemaNames as $col) {
                $line[] = (string) ($row[$col] ?? '');
            }
            fputcsv($fh, $line, ',', '"', '');
        }

        fclose($fh);
    }

    // -------------------------------------------------------------------------
    // ingest
    // -------------------------------------------------------------------------

    private function runIngest(
        InputInterface $input,
        OutputInterface $output,
        JobConfig $config,
        string $job,
        array $models,
        Llm $llm,
        ScrapeProvider $scrape,
    ): int {
        $from = (string) $input->getOption('from');
        if ($from === '' || !is_readable($from)) {
            $output->writeln('<error>--from must point to a readable review CSV</error>');
            return 1;
        }

        $items = FeedbackCsv::parse($from);
        $blanket = FeedbackCsv::parseGuidance($from);

        // Load prior steering profile (file-based, no SQLite needed).
        $steeringFile = $this->steeringFile($job);
        $priorProfile = is_file($steeringFile)
            ? SteeringProfile::fromArray(json_decode((string) file_get_contents($steeringFile), true) ?: [])
            : SteeringProfile::empty();

        // Re-extract rows flagged as 'correct'.
        $correctedCount = 0;
        $droppedCount = 0;
        $correctedRows = [];
        $extractor = new SingleRecordExtractor(
            $scrape,
            null,   // no LLM for re-extraction (deterministic only is fine)
            $models['judge'],
            $config->schema(),
            12000,
            $config->objective(),
            (string) ($config->sources()['location'] ?? $config->sources()['serp_location'] ?? ''),
        );
        $applier = new CorrectionApplier($extractor);
        foreach ($items as $item) {
            if ($item['verdict'] === 'correct') {
                $corrected = $applier->apply($item['row']);
                if ($corrected !== null) {
                    $correctedRows[] = $corrected;
                    $correctedCount++;
                } else {
                    $droppedCount++;
                }
            }
        }

        // Interpret all feedback items (including exclude/boost/correct) into a new profile.
        $newProfile = (new FeedbackInterpreter($llm, $models['interpreter']))
            ->interpret($config->objective(), $items, $priorProfile, $blanket);

        // Save merged profile (file-based).
        @mkdir(dirname($steeringFile), 0775, true);
        file_put_contents($steeringFile, json_encode($newProfile->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        // Summary output.
        $excludeCount = count(array_filter($items, static fn($i) => $i['verdict'] === 'exclude'));
        $boostCount   = count(array_filter($items, static fn($i) => $i['verdict'] === 'boost'));
        $correctTotal = count(array_filter($items, static fn($i) => $i['verdict'] === 'correct'));

        $output->writeln('<info>Ingest complete.</info>');
        $output->writeln("  exclude: {$excludeCount}  boost: {$boostCount}  correct: {$correctTotal} ({$correctedCount} re-extracted, {$droppedCount} dropped)");
        if ($blanket !== '') {
            $output->writeln("  blanket guidance folded in: yes");
        }
        $output->writeln('  exclude_rules: ' . count($newProfile->excludeRules));
        $output->writeln('  reextract_rules: ' . count($newProfile->reextractRules));
        $output->writeln('  guidance: ' . ($newProfile->guidance !== '' ? mb_substr($newProfile->guidance, 0, 120) . '…' : '(none)'));
        $output->writeln("<info>Steering profile saved to:</info> {$steeringFile}");

        if ($correctedRows !== []) {
            $output->writeln('<info>Corrected rows (' . count($correctedRows) . '):</info>');
            foreach ($correctedRows as $r) {
                $output->writeln('  - ' . ($r['name'] ?? $r[array_key_first($r)] ?? '?'));
            }
        }

        return 0;
    }

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    /**
     * Parse a plain CSV (with header row; no leading comment lines) into an array of assoc arrays.
     * @return list<array<string,string>>
     */
    private function parsePlainCsv(string $path): array
    {
        $fh = fopen($path, 'r');
        if ($fh === false) {
            return [];
        }
        $header = fgetcsv($fh, null, ',', '"', '');
        if ($header === false || $header === null) {
            fclose($fh);
            return [];
        }
        $rows = [];
        while (($cols = fgetcsv($fh, null, ',', '"', '')) !== false) {
            $assoc = [];
            foreach ($header as $i => $name) {
                $assoc[(string) $name] = $cols[$i] ?? '';
            }
            $rows[] = $assoc;
        }
        fclose($fh);
        return $rows;
    }

    /** Return the storage/runs dir for the given job (overridable in tests). */
    protected function storageDir(string $job): string
    {
        return __DIR__ . '/../../storage/runs';
    }

    /** Return the steering JSON file path for a job (overridable in tests). */
    protected function steeringFile(string $job): string
    {
        return $this->storageDir($job) . '/' . $job . '.steering.json';
    }

    /** Best-effort: reconstruct a config path hint for the user message. */
    private function inputPath(string $job): string
    {
        return 'app/Config/jobs/' . $job . '.yml';
    }
}
