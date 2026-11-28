<?php

declare(strict_types=1);

namespace App\Lib\Engine\Store;

use App\Lib\Clock;
use App\Lib\Engine\Contract\JobContract;
use App\Lib\Engine\Contract\PersonGuard;
use App\Lib\Engine\Integrity\Normalize;
use PDO;

/**
 * The shared company graph: companies and public facts, each value with its source and last-seen date.
 * People never enter it: names and roles stay in the customer's own results.
 */
class GraphStore
{
    /** @var list<array{key: string, owner: int, wanted: int}> */
    private array $conflicts = [];

    private readonly PersonGuard $people;

    /** Tries of one entityFor when a concurrent writer wins a key or a deadlock is chosen. */
    private const ATTEMPTS = 3;

    /** SQLSTATEs worth a new transaction: unique_violation (another writer took a key first), serialization_failure, deadlock_detected. */
    private const RETRY = ['23505', '40001', '40P01'];

    /** @param PersonGuard|null $people the person guard; null is db.json's (which refuses to exist without a list) */
    public function __construct(private readonly PDO $db, ?PersonGuard $people = null)
    {
        $this->people = $people ?? PersonGuard::default();
    }

    /**
     * The entity any of the keys belongs to, or a new one holding them. When keys belong to two
     * entities nothing is merged: the first key's owner is returned, only keys nobody owns are
     * attached, and the clash is kept in conflicts().
     *
     * @param list<string> $keys hard keys, already normalised
     */
    public function entityFor(string $kind, array $keys): int
    {
        $keys = array_values(array_unique(array_map('strval', $keys)));
        if ($keys === []) {
            throw new \InvalidArgumentException('an entity needs at least one hard key');
        }
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->attempt($kind, $keys);
            } catch (\PDOException $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                // Another writer took a key first, or this transaction lost a deadlock: a new transaction
                // sees what the winner committed.
                $state = (string) ($e->errorInfo[0] ?? $e->getCode());
                $retry = in_array($state, self::RETRY, true);
                if (!$retry || $attempt >= self::ATTEMPTS) {
                    throw $retry
                        ? new \RuntimeException('entityFor gave up after ' . self::ATTEMPTS . ' attempts against concurrent writers: ' . $e->getMessage(), 0, $e)
                        : $e;
                }
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) {
                    $this->db->rollBack();
                }
                throw $e;
            }
        }
    }

    /** Test seam: runs between the key lookup and the inserts. */
    protected function afterLookup(): void
    {
    }

    /** @param list<string> $keys */
    private function attempt(string $kind, array $keys): int
    {
        $this->db->beginTransaction();
        $owners = [];
        $sel = $this->db->prepare('SELECT entity_id FROM entity_keys WHERE hard_key = ?');
        foreach ($keys as $k) {
            $sel->execute([$k]);
            $o = $sel->fetchColumn();
            $owners[$k] = $o === false ? null : (int) $o;
        }
        $this->afterLookup();
        $found = array_values(array_filter($owners, static fn ($o) => $o !== null));
        if ($found === []) {
            $new = $this->db->prepare('INSERT INTO entities (kind, created_at) VALUES (?, ?) RETURNING id');
            $new->execute([$kind, Clock::now()]);
            $id = (int) $new->fetchColumn();
        } else {
            $id = $found[0];
        }
        $clashes = [];
        $ins = $this->db->prepare('INSERT INTO entity_keys (entity_id, hard_key) VALUES (?, ?)');
        foreach ($owners as $k => $o) {
            if ($o === null) {
                $ins->execute([$id, $k]);
            } elseif ($o !== $id) {
                $clashes[] = ['key' => (string) $k, 'owner' => $o, 'wanted' => $id];
            }
        }
        $this->db->commit();
        array_push($this->conflicts, ...$clashes);
        return $id;
    }

    /** @return list<array{key: string, owner: int, wanted: int}> keys that two entities claim, seen by this instance */
    public function conflicts(): array
    {
        return $this->conflicts;
    }

    /**
     * Stores one public fact with its source. Only the contract's graph columns may be written (the allowlist):
     * a field the contract does not have, or one about a person (PersonGuard), is refused, so a person's name,
     * LinkedIn URL, direct phone or email never reaches the shared graph. The value's type is its column's.
     *
     * @throws \DomainException when the field is not one the graph may hold
     */
    public function observe(JobContract $contract, int $entityId, string $field, string $value, string $sourceUrl, string $sourceHash, int $fetchedAt, string $via, float $confidence): void
    {
        $column = null;
        foreach ($contract->columns as $c) {
            if ($c->name === $field) {
                $column = $c;
                break;
            }
        }
        if ($column === null) {
            throw new \DomainException('not a column of the contract: ' . $field);
        }
        if ($this->people->isPersonColumn($column)) {
            throw new \DomainException('person data stays per customer: ' . $field);
        }
        $norm = mb_substr(Normalize::value($value, $column->type), 0, 512);
        $this->db->prepare(
            'INSERT INTO observations (entity_id, field, value, value_norm, source_url, source_hash, fetched_at, via, confidence)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$entityId, $field, $value, $norm, $sourceUrl, $sourceHash, $fetchedAt, $via, $confidence]);
    }

    /** @return array<string, array{value: string, source_url: string, fetched_at: int}> */
    public function latest(int $entityId): array
    {
        $st = $this->db->prepare('SELECT field, value, source_url, fetched_at FROM observations WHERE entity_id = ? ORDER BY fetched_at ASC, id ASC');
        $st->execute([$entityId]);
        $out = [];
        foreach ($st->fetchAll() as $r) {
            $out[(string) $r['field']] = ['value' => (string) $r['value'], 'source_url' => (string) $r['source_url'], 'fetched_at' => (int) $r['fetched_at']];
        }
        return $out;
    }
}
