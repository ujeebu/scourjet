<?php
namespace Taphra\Queue;

use Taphra\TaphraObject;

/*
Taphra (http://www.taphra.com)
*/

/**
 * Represents a single job or message retrieved from a queue.
 *
 * Wraps the raw payload data along with the queue driver instance so that
 * lifecycle operations (done, delete, requeue) can be called directly on the
 * job object without needing to pass the job ID back to the queue manually.
 */
class QueueJobOrMessage
{
    /** @var mixed  Serialized job payload. */
    protected $data = [];

    /** @var string  Driver-assigned job identifier. */
    protected $id = '';

    /** @var AbstractQueue  Queue driver instance that produced this job. */
    protected $queue = null;

    /**
     * @param AbstractQueue $queue  Queue driver instance.
     * @param mixed         $data   Raw job payload.
     * @param string        $id     Driver-assigned job ID.
     */
    public function __construct(AbstractQueue $queue, mixed $data, string $id = '')
    {
        $this->setData($data);
        $this->setQueue($queue);
        $this->setId($id);
    }

    /**
     * Permanently remove this job from the queue (dead-letter / failed job).
     */
    public function delete(): void
    {
        $this->queue->delete($this->id);
    }

    /**
     * Acknowledge successful processing and remove the job from the queue.
     */
    public function done(): void
    {
        $this->queue->done($this->id);
    }

    /**
     * Re-enqueue the job for retry.
     */
    public function requeue(): void
    {
        $this->queue->requeue($this->id);
    }

    /**
     * Drain all jobs from the named queue channel.
     *
     * @param string $queueName  Queue channel name.
     */
    public function clear(string $queueName): void
    {
        $this->queue->clear($queueName);
    }

    /** @return string */
    public function getId(): string
    {
        return $this->id;
    }

    /** @param string $id */
    public function setId(string $id): void
    {
        $this->id = $id;
    }

    /** @param AbstractQueue $queue */
    public function setQueue(AbstractQueue $queue): void
    {
        $this->queue = $queue;
    }

    /** @param mixed $data */
    public function setData(mixed $data): void
    {
        $this->data = $data;
    }

    /** @return mixed */
    public function getData()
    {
        return $this->data;
    }

    /**
     * Return the payload as a string (for string-context usage).
     *
     * @return string
     */
    public function __toString(): string
    {
        return (string) $this->data;
    }
}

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
