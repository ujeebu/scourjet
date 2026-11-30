<?php
namespace Taphra\Queue;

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
