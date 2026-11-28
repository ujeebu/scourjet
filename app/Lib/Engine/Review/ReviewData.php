<?php

declare(strict_types=1);

namespace App\Lib\Engine\Review;

/**
 * Where the plan review keeps its files: <storage>/plan-review, with plans/, reviews/, spend.json and the lock one
 * generator run holds. Nothing here is a search: no workspace shows it.
 */
final class ReviewData
{
    /** @param ?string $storageDir the storage it is in (its planning log labels the reviews; null: none) */
    public function __construct(private readonly string $root, private readonly ?string $storageDir = null) {}

    /** Under the install's storage (SCOURJET_STORAGE, else storage/scourjet). */
    public static function installed(): self
    {
        return self::in((string) (getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 4) . '/storage/scourjet'));
    }

    public static function in(string $storageDir): self
    {
        return new self(rtrim($storageDir, '/') . '/plan-review', rtrim($storageDir, '/'));
    }

    public function plans(): PlanStore
    {
        return new PlanStore(new RecordFiles($this->root . '/plans'));
    }

    public function reviews(): ReviewStore
    {
        return new ReviewStore(new RecordFiles($this->root . '/reviews'), $this->storageDir);
    }

    public function spend(): SpendLedger
    {
        return new SpendLedger($this->root . '/spend.json');
    }

    /** The file one generator run holds locked, so two runs never spend at once. */
    public function lockFile(): string
    {
        return $this->root . '/generate.lock';
    }
}
