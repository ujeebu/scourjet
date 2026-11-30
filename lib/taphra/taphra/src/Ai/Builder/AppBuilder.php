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
 *   Phase 1, Plan:    One structured-output call produces a BuildPlan
 *                      (the "code graph") listing all files and routes.
 *
 *   Phase 2, Execute: AgentLoop uses file/command tools to generate every
 *                      file in the plan, run migrations, and confirm done.
 *
 * Features:
 *   - Post-build validation (php -l) with self-correction loop
 *   - Build receipts for rollback, saved after every change so a build that
 *     fails half way can still be undone with ai:rollback
 *   - Every file write and every command outside the allow-list goes
 *     through a confirmation callback (see the tools in Builder/Tools)
 *   - Tool-call streaming via onToolCall callback
 *   - Context trimming for long iterate sessions
 */
class AppBuilder
{
    private AgentLoop          $agent;
    private CreateFileTool     $createTool;
    private UpdateFileTool     $updateTool;
    private RunCommandTool     $commandTool;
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

    /** Reset agent history when the tokens used in the current context exceed this threshold */
    private const CONTEXT_TRIM_THRESHOLD = 80_000;

    /** Tracker total when the agent's current context began (see trimContext()). */
    private int $contextStartTokens = 0;

    /**
     * @param callable|null $confirmFn         fn(string $message): bool. Asked before every file
     *                                         write, including the files make:* generators create.
     *                                         Also used for commands when $commandConfirmFn
     *                                         is null. Null denies every write and every command
     *                                         outside the allow-list.
     * @param string[]      $extraSafe         Extra command prefixes that may run without asking.
     * @param string[]      $extraConfirm      Kept for backward compatibility (no effect: every
     *                                         command outside the allow-list asks).
     * @param array         $providerOptions   Options passed with every model call, e.g. ['model' => 'gpt-4o'].
     * @param callable|null $commandConfirmFn  fn(string $message): bool. Asked before commands
     *                                         that are not on the allow-list.
     */
    public function __construct(
        ProviderInterface $provider,
        TokenTracker      $tracker,
        string            $projectRoot,
        ?callable          $confirmFn        = null,
        array             $extraSafe        = [],
        array             $extraConfirm     = [],
        array             $providerOptions  = [],
        ?callable          $commandConfirmFn = null
    ) {
        $this->projectRoot      = $projectRoot;
        $this->tracker          = $tracker;
        $this->trackingProvider = new TokenTrackingProvider($provider, $tracker, $providerOptions);
        $this->createTool       = new CreateFileTool($projectRoot, $confirmFn);
        $this->updateTool       = new UpdateFileTool($projectRoot, $confirmFn);
        $this->commandTool      = new RunCommandTool(
            $projectRoot,
            $commandConfirmFn ?? $confirmFn,
            $extraSafe,
            $extraConfirm,
            RunCommandTool::DEFAULT_TIMEOUT,
            // Generators write files: they get the file-write approval, and none means no.
            $confirmFn ?? static fn(string $message): bool => false
        );

        $this->agent = new AgentLoop($this->trackingProvider, maxIterations: 30);
        $this->agent->registerTool($this->createTool);
        $this->agent->registerTool($this->updateTool);
        $this->agent->registerTool(new ReadFileTool($projectRoot));
        $this->agent->registerTool(new ListFilesTool($projectRoot));
        $this->agent->registerTool($this->commandTool);
    }

    // ── Callbacks ─────────────────────────────────────────────────────────────

    public function onValidationError(callable $cb): void
    {
        $this->onValidationError = $cb;
    }

    /**
     * Fired after every tool call; use for live streaming output.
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
        // Start the receipt and save it before anything is written, so a
        // crash at any point leaves a receipt that ai:rollback can use.
        $this->startReceipt(BuildReceipt::begin($description, 'ai:build'));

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
            $this->collectFileTracking();
            $result = $this->selfCorrect($result);
        } catch (\Throwable $e) {
            // Keep everything recorded so far; ai:rollback can undo it.
            $this->collectFileTracking();
            $this->finaliseReceipt(BuildReceipt::STATUS_FAILED);
            throw $e;
        }

        $this->finaliseReceipt(BuildReceipt::STATUS_COMPLETE);

        return $result;
    }

    // ── Iterate ───────────────────────────────────────────────────────────────

    public function iterate(string $request): array
    {
        if ($this->receipt === null) {
            $this->startReceipt(BuildReceipt::begin($request, 'ai:build'));
        } elseif ($this->receipt->status !== BuildReceipt::STATUS_IN_PROGRESS) {
            $this->receipt->markStatus(BuildReceipt::STATUS_IN_PROGRESS);
        }

        try {
            // Context trim: when the current context gets large, reset and re-inject state
            if ($this->tracker->total() - $this->contextStartTokens > self::CONTEXT_TRIM_THRESHOLD) {
                $result = $this->trimContext($request);
            } else {
                $result = $this->agent->run($request);
            }
            $this->collectFileTracking();
            $result = $this->selfCorrect($result);
        } catch (\Throwable $e) {
            $this->collectFileTracking();
            $this->finaliseReceipt(BuildReceipt::STATUS_FAILED);
            throw $e;
        }

        $this->finaliseReceipt(BuildReceipt::STATUS_COMPLETE);
        return $result;
    }

    /**
     * Initialise the builder from a previous session's receipt (--continue).
     * Injects a context summary so the agent knows what was already built.
     */
    public function continueFromReceipt(BuildReceipt $receipt): void
    {
        $this->startReceipt($receipt);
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

    /** Mark the session receipt complete if a session is still open. */
    public function close(): void
    {
        if ($this->receipt !== null && $this->receipt->status === BuildReceipt::STATUS_IN_PROGRESS) {
            $this->finaliseReceipt(BuildReceipt::STATUS_COMPLETE);
        }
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

    /** Attach a receipt to every tool that changes the project and save it now. */
    private function startReceipt(BuildReceipt $receipt): void
    {
        $this->receipt = $receipt;
        if ($receipt->status !== BuildReceipt::STATUS_IN_PROGRESS) {
            $receipt->status = BuildReceipt::STATUS_IN_PROGRESS;
        }
        $receipt->autosaveTo($this->projectRoot);

        $this->createTool->trackWith($receipt);
        $this->updateTool->trackWith($receipt);
        $this->commandTool->trackWith($receipt);
    }

    /** Files written in this session (created, overwritten or patched), for validation and display. */
    private function collectFileTracking(): void
    {
        $this->filesCreated = array_values(array_unique(array_merge(
            $this->filesCreated,
            $this->createTool->writtenFiles(),
            array_column($this->updateTool->patchedFiles(), 'path')
        )));
    }

    /**
     * Record the migrations run so far and set the receipt's status, which saves it. Does
     * nothing without a receipt.
     */
    private function finaliseReceipt(string $status): void
    {
        if ($this->receipt === null) {
            return;
        }
        $this->receipt->refreshMigrations($this->projectRoot);
        $this->receipt->markStatus($status);
    }

    /**
     * Run php -l on the files written so far and, while there are syntax errors, ask the agent
     * to fix them, up to $maxAttempts rounds. The errors go to the onValidationError callback
     * first. Returns the agent's last answer ($lastResult when nothing needed fixing).
     */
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
                 . "Fix them now; do not add new features, just fix the syntax:\n\n"
                 . implode("\n\n", $errors);
            $lastResult = $this->agent->run($msg);
            $this->collectFileTracking();
        }
        return $lastResult;
    }

    /**
     * Restart the agent on a fresh history: the system prompt with the current project state,
     * and a short note of the files written so far that ends with $request, so the agent
     * carries out the request in this run. Returns the agent's answer. Tokens are counted
     * from here on, so the next trim comes only when this new context grows past the threshold.
     */
    private function trimContext(string $request): array
    {
        $files   = array_unique($this->filesCreated);
        $excerpt = implode(', ', array_slice($files, -15));
        $summary = "Session context trimmed (token limit approached). "
                 . "Files created so far: " . ($excerpt ?: 'none') . ". "
                 . "Current project state is in the system prompt above. "
                 . "Continue with: {$request}";

        $this->contextStartTokens = $this->tracker->total();
        $this->agent->reset();
        return $this->agent->run([
            ['role' => 'system', 'content' => TaphraSkill::prompt($this->projectRoot)],
            ['role' => 'user',   'content' => $summary],
        ]);
    }
}
