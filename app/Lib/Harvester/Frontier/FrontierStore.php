<?php
namespace App\Lib\Harvester\Frontier;

/**
 * Where a search's frontier is kept between steps, passes and workers: the dataset's own
 * frontier file (FileFrontierRepository), never the dataset record. The writer owns the
 * concurrency rules: it writes under the frontier file's lock and skips the write when the
 * frontier was reset meanwhile (a new epoch) or the search moved on (RunService::frontierStore).
 * In memory for runs outside a search, and for tests.
 */
final class FrontierStore
{
    /** @var array<string,mixed> what an in-memory store holds */
    private array $memory = [];

    /**
     * @param ?callable():array $read the stored frontier ([] when none)
     * @param ?callable(array):void $write saves a frontier
     */
    public function __construct(
        private readonly string $searchId = '',
        private $read = null,
        private $write = null,
    ) {}

    public static function inMemory(string $searchId = '', array $stored = []): self
    {
        $s = new self($searchId);
        $s->memory = $stored;
        return $s;
    }

    public function load(): Frontier
    {
        $stored = $this->read !== null ? (array) ($this->read)() : $this->memory;
        return Frontier::fromArray($stored, $this->searchId);
    }

    /**
     * The frontier a pass walks (load()). The sources it reopened after the AI provider's failures (Frontier::reopenedAfterAi)
     * are said in the log, one line each (the search, the source's host, its old error), and kept at once, so the repair holds
     * even when the pass halts before it saves (CampaignStepper::save) and is said once.
     */
    public function loadForPass(): Frontier
    {
        $f = $this->load();
        $reopened = $f->reopenedAfterAi();
        if ($reopened === []) { return $f; }
        foreach ($reopened as $r) {
            error_log('SJ frontier: search ' . ($this->searchId !== '' ? $this->searchId : '(none)') . ': ' . ($r['host'] !== '' ? $r['host'] : $r['value'])
                . ' opened again (blocked by an AI provider failure, not its own): ' . mb_substr($r['error'], 0, 300));
        }
        $this->save($f);
        return $f;
    }

    public function save(Frontier $f): void
    {
        $a = $f->toArray();
        if ($this->write !== null) {
            ($this->write)($a);
            return;
        }
        $this->memory = $a;
    }

    /** The frontier as stored, before it is loaded for this search (a run's recording keeps it). */
    public function raw(): array
    {
        return $this->read !== null ? (array) ($this->read)() : $this->memory;
    }

    /** What an in-memory store holds (tests, and a later store for the next search). */
    public function stored(): array
    {
        return $this->memory;
    }
}
