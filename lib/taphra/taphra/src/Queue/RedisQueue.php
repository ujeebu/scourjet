<?php
namespace Taphra\Queue;

use Taphra\TaphraException;

/**
 * Redis-backed queue driver.
 *
 * Uses Predis (already a framework dependency). No polling — workers block on
 * Redis BRPOP, which returns the instant a job is available. This eliminates
 * the `sleep(1)` polling loop in DatabaseQueue and gives sub-millisecond
 * job pickup latency.
 *
 * ## queue.yml configuration
 *
 *   default:
 *     type: redis
 *     host: 127.0.0.1
 *     port: 6379
 *     # password: secret
 *     # database: 0
 *
 * ## Redis key layout
 *
 *   wa:queue:{name}          — LIST of pending job IDs (LPUSH to enqueue, BRPOP to dequeue)
 *   wa:queue:payloads        — HASH of id → serialised payload (for requeue and getById)
 *
 * The payload sits in a JSON envelope under `data`, stored with QueuePayload:
 * a string as it is, an array or other value as marked JSON that pull()
 * decodes again.
 *
 * ## Why a separate payloads hash?
 *
 * BRPOP atomically removes the job ID from the list. The payload hash lets
 * `requeue()` and `getJobById()` find the original payload after it has been
 * popped. Call `done()` or `delete()` to clean up the hash entry after processing.
 *
 * ## Dead-letter queue
 *
 * Override `delete()` in a subclass and push the payload to a
 * `wa:queue:failed` list before removing it from the payloads hash.
 */
class RedisQueue extends AbstractQueue
{
    /** @var \Predis\Client */
    private $client;

    /**
     * @param array $config  Keys: host, port, database (int), password (string)
     */
    public function __construct(array $config)
    {
        if (!class_exists(\Predis\Client::class)) {
            throw new TaphraException(
                'predis/predis is required for the Redis queue driver. '
                . 'Run: composer require predis/predis'
            );
        }

        $params = [
            'host'     => $config['host']     ?? '127.0.0.1',
            'port'     => (int) ($config['port'] ?? 6379),
            'database' => (int) ($config['database'] ?? 0),
        ];

        if (!empty($config['password'])) {
            $params['password'] = $config['password'];
        }

        $this->client = new \Predis\Client($params);
    }

    // -------------------------------------------------------------------------
    // AbstractQueue contract
    // -------------------------------------------------------------------------

    /**
     * Enqueue a job.
     *
     * Stores the payload in the payloads hash and pushes the UUID onto the
     * named list. Workers pop UUIDs; the payload hash provides requeue support.
     *
     * @param  string           $queueName  Channel name (e.g. 'emails', 'default')
     * @param  QueueJobOrMessage $msgOrJob
     * @return string  UUID of the enqueued job
     */
    public function push(string $queueName, QueueJobOrMessage $msgOrJob): mixed
    {
        $id      = $this->uuid();
        $payload = json_encode([
            'id'    => $id,
            'queue' => $queueName,
            'data'  => QueuePayload::encode($msgOrJob->getData()),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $this->client->hset('wa:queue:payloads', $id, $payload);
        $this->client->lpush("wa:queue:{$queueName}", [$id]);

        return $id;
    }

    /**
     * Pop the next job from the queue.
     *
     * Blocks until a job arrives or $timeout expires. With $timeout = null,
     * blocks forever (standard worker behaviour). With $timeout = 0 (or less),
     * does a non-blocking RPOP and returns at once when the queue is empty.
     *
     * No `sleep()`: Redis BRPOP wakes the worker the instant a job is pushed.
     *
     * @param  string   $queueName
     * @param  int|null $timeout   Seconds; null = block indefinitely; 0 = non-blocking
     * @return QueueJobOrMessage|null  null when the timeout expired or the job's payload is gone
     */
    public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage
    {
        if ($timeout !== null && $timeout <= 0) {
            // BRPOP with 0 would block forever: pop without waiting instead.
            $id = $this->client->rpop("wa:queue:{$queueName}");
            if ($id === null) {
                return null; // queue empty
            }
        } else {
            // BRPOP timeout: 0 means block forever in Redis
            $result = $this->client->brpop(["wa:queue:{$queueName}"], $timeout ?? 0);
            if ($result === null) {
                return null; // timeout expired
            }
            // $result = [list_key, popped_value]
            $id = $result[1];
        }

        $payload = $this->client->hget('wa:queue:payloads', $id);

        if ($payload === null) {
            // Orphaned ID — payload was deleted or expired externally.
            return null;
        }

        $data = $this->payloadData($payload);

        return new QueueJobOrMessage($this, $data, $id);
    }

    /**
     * Retrieve a job by its UUID for inspection or manual requeue.
     *
     * @param  string $jobId  UUID returned by push()
     * @return QueueJobOrMessage|null  null when no payload is stored under that id
     */
    public function getJobById(string $jobId): ?QueueJobOrMessage
    {
        $payload = $this->client->hget('wa:queue:payloads', $jobId);
        if ($payload === null) {
            return null;
        }
        $data = $this->payloadData($payload);
        return new QueueJobOrMessage($this, $data, $jobId);
    }

    /**
     * Mark a job as successfully processed.
     *
     * Removes the payload entry from the hash. The list entry was already
     * removed atomically by BRPOP.
     *
     * @param string $jobId
     */
    public function done(string $jobId): void
    {
        $this->client->hdel('wa:queue:payloads', [$jobId]);
    }

    /**
     * Mark a job as permanently failed.
     *
     * Removes the payload. Override to send to a dead-letter queue instead.
     *
     * @param string $jobId
     */
    public function delete(string $jobId): void
    {
        $this->client->hdel('wa:queue:payloads', [$jobId]);
    }

    /**
     * Re-enqueue a job (push its UUID back onto the list tail).
     *
     * The payload already exists in the hash; only the list pointer is added.
     *
     * @param string $jobId
     */
    public function requeue(string $jobId): void
    {
        $payload = $this->client->hget('wa:queue:payloads', (string) $jobId);
        if ($payload === null) {
            return;
        }
        $decoded   = json_decode($payload, true);
        $queueName = is_array($decoded) ? ($decoded['queue'] ?? 'default') : 'default';
        // Push to the tail so retried jobs don't starve new jobs at the front
        $this->client->rpush("wa:queue:{$queueName}", [(string) $jobId]);
    }

    // -------------------------------------------------------------------------
    // Internal
    // -------------------------------------------------------------------------

    /**
     * The payload pushed for a job, from its stored envelope.
     *
     * Jobs pushed before QueuePayload existed kept arrays as JSON inside the
     * envelope; decode() returns those as they are.
     */
    private function payloadData(string $stored): mixed
    {
        $decoded = json_decode($stored, true);
        if (!is_array($decoded) || !array_key_exists('data', $decoded)) {
            return $stored;
        }
        return QueuePayload::decode($decoded['data']);
    }

    /** Generate a v4-style UUID. */
    private function uuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff), mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff), mt_rand(0, 0xffff), mt_rand(0, 0xffff)
        );
    }
}
