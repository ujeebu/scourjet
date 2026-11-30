<?php
namespace Taphra\Queue;

use Taphra\TaphraObject;

/*
Taphra (https://github.com/taphra/taphra)
*/

/**
 * Contract that all queue driver implementations must satisfy.
 *
 * Implement this class to add a new queue backend (RabbitMQ, SQS, etc.).
 * Name the concrete class `<Type>Queue` (e.g. `RabbitMqQueue`) and place it
 * in `app/Queue/` — the `Queue` factory resolves app-defined drivers
 * automatically.
 *
 * ## Required interface
 *
 *   push($channel, $job)   — enqueue a job
 *   pull($channel, $ttl)   — dequeue (blocking); return QueueJobOrMessage or null
 *   done($jobId)           — acknowledge success (remove from queue)
 *   delete($jobId)         — dead-letter a failed job
 *   requeue($jobId)        — re-enqueue for retry
 *   getJobById($jobId)     — fetch a specific job by ID
 *
 * Store payloads with QueuePayload::encode() in push() and give them back
 * with QueuePayload::decode() in pull() and getJobById(), as the built-in
 * drivers do, so a string stays as it is and an array comes back as an array.
 */
abstract class AbstractQueue extends TaphraObject
{
    /**
     * @param array $config  Driver-specific connection parameters from queue.yml.
     */
    abstract public function __construct(array $config);

    /**
     * Fetch a specific job by its driver-assigned ID.
     *
     * @param  string $jobId
     * @return QueueJobOrMessage|null
     */
    abstract public function getJobById(string $jobId): ?QueueJobOrMessage;

    /**
     * Enqueue a job or message.
     *
     * @param  string           $queueName  Channel / tube name.
     * @param  QueueJobOrMessage $msgOrJob  Wrapped job payload.
     * @return mixed                        Driver-specific result (usually the job ID).
     */
    abstract public function push(string $queueName, QueueJobOrMessage $msgOrJob);

    /**
     * Dequeue the next available job (blocking until timeout).
     *
     * @param  string   $queueName  Channel / tube name.
     * @param  int|null $timeout    Blocking timeout in seconds; null = wait forever.
     * @return QueueJobOrMessage|null  null when the queue is empty after timeout.
     */
    abstract public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage;

    /**
     * Permanently remove a job from the queue (delete / bury / dead-letter).
     *
     * @param string $jobId
     */
    abstract public function delete(string $jobId): void;

    /**
     * Acknowledge that a job completed successfully.
     *
     * For most drivers this is equivalent to delete; for Beanstalkd it
     * calls `delete()` on the reserved job.
     *
     * @param string $jobId
     */
    abstract public function done(string $jobId): void;

    /**
     * Re-enqueue a job for retry.
     *
     * @param string $jobId
     */
    abstract public function requeue(string $jobId): void;
}
