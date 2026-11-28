<?php
namespace Taphra\Ai\Builder;

use Taphra\Ai\AgentLoop;
use Taphra\Ai\ProviderInterface;
use Taphra\Ai\StructuredOutput;
use Taphra\Ai\Builder\Tools\CreateFileTool;
use Taphra\Ai\Builder\Tools\UpdateFileTool;
use Taphra\Ai\Builder\Tools\ReadFileTool;
use Taphra\Ai\Builder\Tools\ListFilesTool;
use Taphra\Ai\Builder\Tools\RunCommandTool;
use Symfony\Component\Process\Process;

/**
 * Orchestrates the two-phase AI app building process:
 *
 *   Phase 1 — Plan:    One structured-output call produces a BuildPlan
 *                      (the "code graph") listing all files and routes.
 *
 *   Phase 2 — Execute: AgentLoop uses file/command tools to generate every
 *                      file in the plan, run migrations, and confirm done.
 *
 * Features:
 *   - Post-build validation (php -l) with self-correction loop
 *   - Build receipts for rollback
 *   - Tool-call streaming via onToolCall callback
 *   - Context trimming for long iterate sessions
 *   - Migration rollback on execute() failure
 */
class AppBuilder
{
    private AgentLoop          $agent;
    private CreateFileTool     $createTool;
    private UpdateFileTool     $updateTool;
    private TokenTrackingProvider $trackingProvider;
    private TokenTracker       $tracker;
    private string             $projectRoot;

    /** @var string[] */
    private array $filesCreated = [];

    /** @var BuildReceipt|null  Current session receipt (null until execute() is called) */
    private ?BuildReceipt $receipt = null;

    /** @var callable|null  fn(array $errors): void */
    private $onValidationError = null;

    /** @var callable|null  fn(string $toolName, array $params, mixed $result): void */
    private $onToolCall = null;

    /** Reset agent history when total tokens exceed this threshold */
    private const CONTEXT_TRIM_THRESHOLD = 80_000;

    public function __construct(
        ProviderInterface $provider,
        TokenTracker      $tracker,
        string            $projectRoot,
        ?callable          $confirmFn    = null,
        array             $extraSafe    = [],
        array             $extraConfirm = []
    ) {
        $this->projectRoot      = $projectRoot;
        $this->tracker          = $tracker;
        $this->trackingProvider = new TokenTrackingProvider($provider, $tracker);
        $this->createTool       = new CreateFileTool($projectRoot, $confirmFn);
        $this->updateTool       = new UpdateFileTool($projectRoot);

        $this->agent = new AgentLoop($this->trackingProvider, maxIterations: 30);
        $this->agent->registerTool($this->createTool);
        $this->agent->registerTool($this->updateTool);
        $this->agent->registerTool(new ReadFileTool($projectRoot));
        $this->agent->registerTool(new ListFilesTool($projectRoot));
        $this->agent->registerTool(new RunCommandTool($projectRoot, $confirmFn, $extraSafe, $extraConfirm));
    }

    // ── Callbacks ─────────────────────────────────────────────────────────────

    public function onValidationError(callable $cb): void
    {
        $this->onValidationError = $cb;
    }

    /**
     * Fired after every tool call — use for live streaming output.
     * Signature: fn(string $toolName, array $params, mixed $result): void
     */
    public function onToolCall(callable $cb): void
    {
        $this->onToolCall = $cb;
        $this->agent->onToolCall($cb);
    }

    // ── Phase 1: Plan ─────────────────────────────────────────────────────────

    public function plan(string $description): BuildPlan
    {
        $schema = [
            'type'       => 'object',
            'properties' => [
                'summary'        => ['type' => 'string', 'description' => 'One sentence summary of what will be built'],
                'files'          => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'path'        => ['type' => 'string'],
                            'type'        => ['type' => 'string', 'description' => 'migration|datastore|controller|view|route|config|other'],
                            'description' => ['type' => 'string'],
                        ],
                        'required' => ['path', 'type', 'description'],
                    ],
                ],
                'routes'         => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'method'      => ['type' => 'string'],
                            'path'        => ['type' => 'string'],
                            'description' => ['type' => 'string'],
                        ],
                    ],
                ],
                'commands_after' => ['type' => 'array', 'items' => ['type' => 'string']],
                'out_of_scope'   => ['type' => 'array', 'items' => ['type' => 'string']],
            ],
            'required' => ['summary', 'files', 'routes'],
        ];

        $messages = [
            ['role' => 'system', 'content' => TaphraSkill::prompt($this->projectRoot)],
            ['role' => 'user',   'content' =>
                "Generate a build plan for this Taphra application:\n\n$description\n\n"
                . "List every file that needs to be created in dependency order "
                . "(migrations first, then datastores, then controllers, then views, then routes). "
                . "Be specific about file paths following Taphra conventions."
            ],
        ];

        $data = StructuredOutput::from($this->trackingProvider)
            ->schema($schema)
            ->extract($messages);

        return BuildPlan::fromArray($data);
    }

    // ── Phase 2: Execute ──────────────────────────────────────────────────────

    public function execute(BuildPlan $plan, string $description): array
    {
        // Start receipt and snapshot migration state
        $this->receipt = BuildReceipt::begin($description);
        $migrationsBefore = BuildReceipt::readMigrationIds($this->projectRoot);

        $fileList = implode("\n", array_map(
            fn($f) => "  - {$f['path']} ({$f['type']}): {$f['description']}",
            $plan->files
        ));

        $prompt = <<<PROMPT
Build this Taphra application:

Description: $description

Files to create (in this order):
$fileList

Use create_file for new files and update_file to modify existing ones (e.g. adding routes to an existing routes.yml).
Follow Taphra conventions exactly as specified in your system prompt.
After creating all migration files, run `migrate` via run_command.
When all files are written, provide a brief confirmation summary.
PROMPT;

        $messages = [
            ['role' => 'system', 'content' => TaphraSkill::prompt($this->projectRoot)],
            ['role' => 'user',   'content' => $prompt],
        ];

        try {
            $result = $this->agent->run($messages);
        } catch (\Throwable $e) {
            // Rollback migrations that ran before the failure
            $this->rollbackNewMigrations($migrationsBefore);
            throw $e;
        }

        $this->collectFileTracking();
        $result = $this->selfCorrect($result);
        $this->finaliseReceipt($migrationsBefore);

        return $result;
    }

    // ── Iterate ───────────────────────────────────────────────────────────────

    public function iterate(string $request): array
    {
        // Context trim: when history gets large, reset and re-inject state
        if ($this->tracker->total() > self::CONTEXT_TRIM_THRESHOLD) {
            $this->trimContext($request);
            return $this->processIterateResult();
        }

        $result = $this->agent->run($request);
        $this->collectFileTracking();
        return $this->selfCorrect($result);
    }

    /**
     * Initialise the builder from a previous session's receipt (--continue).
     * Injects a context summary so the agent knows what was already built.
     */
    public function continueFromReceipt(BuildReceipt $receipt): void
    {
        $this->receipt      = $receipt;
        $this->filesCreated = $receipt->filesCreated;

        // Warm up the agent with session context
        $files   = implode(', ', array_slice($receipt->filesCreated, 0, 10));
        $summary = "## Continuing previous session\n\n"
                 . "Description: {$receipt->description}\n\n"
                 . "Files already created: {$files}" . (count($receipt->filesCreated) > 10 ? ', …' : '') . "\n\n"
                 . "The current project state is reflected in the system prompt above. "
                 . "Continue building on top of what already exists.";

        $this->agent->run([
            ['role' => 'system',    'content' => TaphraSkill::prompt($this->projectRoot)],
            ['role' => 'user',      'content' => $summary],
            ['role' => 'assistant', 'content' => "Understood. I can see the current project state and the previously built files. I'm ready to continue."],
        ]);
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /**
     * Run php -l on every PHP file created or modified in this session.
     * Returns error strings; empty array = all OK.
     */
    public function validate(): array
    {
        $errors = [];
        foreach (array_unique($this->filesCreated) as $rel) {
            $full = $this->projectRoot . DIRECTORY_SEPARATOR . $rel;
            if (!file_exists($full) || pathinfo($full, PATHINFO_EXTENSION) !== 'php') {
                continue;
            }
            $p = new Process([PHP_BINARY, '-l', $full], $this->projectRoot, null, null, 15);
            $p->run();
            if ($p->getExitCode() !== 0) {
                $out = trim($p->getOutput() . "\n" . $p->getErrorOutput());
                $errors[] = "Syntax error in {$rel}:\n{$out}";
            }
        }
        return $errors;
    }

    // ── Receipt access ────────────────────────────────────────────────────────

    public function receipt(): ?BuildReceipt
    {
        return $this->receipt;
    }

    /** @return string[] Files created/modified across all runs */
    public function filesCreated(): array
    {
        return array_unique($this->filesCreated);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function collectFileTracking(): void
    {
        $this->filesCreated = array_merge($this->filesCreated, $this->createTool->createdFiles());
        // UpdateFileTool patched files are not added to filesCreated (they're existing files)
    }

    private function finaliseReceipt(array $migrationsBefore): void
    {
        if ($this->receipt === null) {
            return;
        }

        // Merge created/overwritten from CreateFileTool
        $this->receipt->filesCreated    = array_values(array_unique($this->filesCreated));
        $this->receipt->filesOverwritten = $this->createTool->overwrittenFiles();
        $this->receipt->filesPatched     = $this->updateTool->patchedFiles();

        // Detect which migrations ran during this build
        $migrationsAfter = BuildReceipt::readMigrationIds($this->projectRoot);
        $this->receipt->migrationsRun = array_values(
            array_diff($migrationsAfter, $migrationsBefore)
        );

        $this->receipt->save($this->projectRoot);
    }

    private function selfCorrect(array $lastResult, int $maxAttempts = 2): array
    {
        for ($i = 0; $i < $maxAttempts; $i++) {
            $errors = $this->validate();
            if (empty($errors)) {
                break;
            }
            if ($this->onValidationError !== null) {
                ($this->onValidationError)($errors);
            }
            $msg = "Validation found syntax errors in files you just wrote. "
                 . "Fix them now — do not add new features, just fix the syntax:\n\n"
                 . implode("\n\n", $errors);
            $lastResult = $this->agent->run($msg);
            $this->collectFileTracking();
        }
        return $lastResult;
    }

    private function trimContext(string $request): void
    {
        $files   = array_unique($this->filesCreated);
        $excerpt = implode(', ', array_slice($files, -15));
        $summary = "Session context trimmed (token limit approached). "
                 . "Files created so far: " . ($excerpt ?: 'none') . ". "
                 . "Current project state is in the system prompt above. "
                 . "Continue with: {$request}";

        $this->agent->reset();
        $this->agent->run([
            ['role' => 'system', 'content' => TaphraSkill::prompt($this->projectRoot)],
            ['role' => 'user',   'content' => $summary],
        ]);
    }

    private function processIterateResult(): array
    {
        // After trimContext(), run the next request on a fresh context
        // The last run was the trim/warm-up — results are in agent history
        $this->collectFileTracking();
        return ['content' => '(context trimmed and refreshed — ready to continue)'];
    }

    private function rollbackNewMigrations(array $migrationsBefore): void
    {
        $migrationsAfter = BuildReceipt::readMigrationIds($this->projectRoot);
        $ran             = array_diff($migrationsAfter, $migrationsBefore);

        if (empty($ran)) {
            return;
        }

        // Roll back to the state we had before this build
        $taphra = $this->projectRoot . '/taphra';
        if (!file_exists($taphra)) {
            return;
        }

        $before   = array_filter($migrationsBefore, 'strlen');
        $targetId = empty($before) ? 'reset' : (string) max(array_map('intval', $before));
        $args     = [PHP_BINARY, $taphra, 'migrate:down', $targetId];

        $p = new Process($args, $this->projectRoot, null, null, 60);
        $p->run();
    }
}
