<?php
namespace Taphra\Queue;

use Taphra\TaphraObject;
use Taphra\TaphraException;
use Taphra\Config;

/*
Taphra (http://www.taphra.com)
*/

/**
 * Named-connection queue factory and FIFO facade.
 *
 * Resolves a driver from `app/Config/queue.yml` and delegates all operations
 * to the underlying `AbstractQueue` implementation.
 *
 * ## Built-in drivers
 *
 * | Driver       | Backend                | Notes                              |
 * |---|---|---|
 * | `redis`      | Redis via Predis       | BRPOP (blocking, zero polling)     |
 * | `database`   | any databases.yml conn | Polling (`sleep(1)`)               |
 * | `beanstalkd` | Beanstalkd server      | `reserve()` blocking; legacy       |
 *
 * Custom drivers: extend `AbstractQueue`, name the class `<Type>Queue`
 * (e.g. `RabbitMqQueue`), and place it in `app/Queue/` or `app/Classes/`.
 * The factory resolves app-defined classes automatically.
 *
 * ## Configuration (queue.yml)
 *
 *   default:
 *     type: redis
 *     host: 127.0.0.1
 *     port: 6379
 *   emails:
 *     type: beanstalkd
 *     host: localhost
 *     port: 11300
 *
 * ## Usage
 *
 *   $q = Queue::connection('emails');
 *   $q->push('jobs', serialize($payload));
 *
 *   $job = $q->pull('jobs');              // blocking
 *   // … process …
 *   $job->done();
 */
class Queue extends TaphraObject
{
    /** @var AbstractQueue  Underlying driver instance. */
    protected $queueObj = null;

    /**
     * Instantiate the queue driver for the given config array.
     *
     * Pass `null` to read the default connection from `app.queue` in app.yml.
     * Prefer `Queue::connection()` for named connections from queue.yml.
     *
     * @param  array|null $config  Connection config (must include 'type' key),
     *                             or null to read `app.queue` from app.yml.
     * @throws TaphraException  When the driver class does not exist.
     */
    public function __construct(?array $config = null)
    {
        if ($config) {
            $type = $config['type'];
        } else {
            $config = Config::get('app.queue');
            $type   = $config['type'];
        }

        $className = ucfirst($type) . 'Queue';

        // Resolve built-in drivers (Taphra\Queue\*), then app-namespaced
        // drivers (App\Queue\*), then bare class name (global namespace).
        $fqn   = __NAMESPACE__ . '\\' . $className;
        $ns    = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $appFq = $ns ? $ns . '\\Queue\\' . $className : '';
        if (class_exists($fqn)) {
            unset($config['type']);
            $this->queueObj = new $fqn($config);
        } elseif ($appFq && class_exists($appFq)) {
            unset($config['type']);
            $this->queueObj = new $appFq($config);
        } elseif (class_exists($className)) {
            unset($config['type']);
            $this->queueObj = new $className($config);
        } else {
            throw new TaphraException(
                "No queue of type '{$type}' exists. Built-in types: beanstalkd, database, redis."
            );
        }
    }

    // ── Named connection factory ───────────────────────────────────────────────

    /**
     * Return a Queue instance for a named connection from queue.yml.
     *
     * @param  string $name  Connection key in queue.yml (e.g. 'default', 'emails').
     * @return self
     * @throws TaphraException  When the named connection is not configured.
     */
    public static function connection(string $name): self
    {
        $config = Config::get("queue.{$name}");
        if (empty($config)) {
            throw new TaphraException("Queue connection '{$name}' not found in queue.yml.");
        }
        return new self($config);
    }

    // ── Client API ────────────────────────────────────────────────────────────

    /**
     * Enqueue a job or message.
     *
     * Strings and arrays are automatically wrapped in a `QueueJobOrMessage`
     * before being passed to the driver.
     *
     * @param  string $queueName  Channel / tube name.
     * @param  mixed  $msgOrJob   Payload string, array, or `QueueJobOrMessage`.
     * @return mixed              Driver-specific result (usually the new job ID).
     */
    public function push(string $queueName, mixed $msgOrJob): mixed
    {
        $msgOrJob = $this->toObj($msgOrJob);
        return $this->queueObj->push($queueName, $msgOrJob);
    }

    /**
     * Dequeue the next job from a channel (blocking until timeout).
     *
     * @param  string   $queueName  Channel / tube name.
     * @param  int|null $timeout    Blocking timeout in seconds; null = use driver default.
     * @return QueueJobOrMessage|null  null when the queue is empty after timeout.
     */
    public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage
    {
        return $this->queueObj->pull($queueName, $timeout);
    }

    /**
     * Fetch a specific job by its driver-assigned ID.
     *
     * @param  string $jobId
     * @return QueueJobOrMessage|null
     */
    public function getJobById(string $jobId): ?QueueJobOrMessage
    {
        return $this->queueObj->getJobById($jobId);
    }

    /**
     * Permanently remove a job from the queue.
     *
     * @param string $jobId
     */
    public function delete(string $jobId): void
    {
        $this->queueObj->delete($jobId);
    }

    /**
     * Acknowledge that a job was processed successfully.
     *
     * @param string $jobId
     */
    public function done(string $jobId): void
    {
        $this->queueObj->done($jobId);
    }

    /**
     * Re-enqueue a job for retry.
     *
     * @param string $jobId
     */
    public function requeue(string $jobId): void
    {
        $this->queueObj->requeue($jobId);
    }

    /**
     * Drain all jobs from the named queue channel.
     *
     * @param string $queueName
     */
    public function clear(string $queueName): void
    {
        $this->queueObj->clear($queueName);
    }

    // ── Legacy worker ─────────────────────────────────────────────────────────

    /**
     * Run a synchronous blocking job-processing loop on the named channel.
     *
     * Expects jobs in the following JSON format:
     *   {"type":"job","name":"label","class":"ClassName","method":"methodName","params":[...]}
     *
     * The callback (`class::method` or bare `method`) must return true on
     * success and false on failure. Failed jobs are deleted from the queue.
     *
     * This is the legacy synchronous worker. Prefer the `queue:work` CLI
     * command, which supports retries, exponential backoff, and concurrency.
     *
     * @param string $queueName  Channel / tube name to consume.
     */
    public static function processJobs(string $queueName): void
    {
        $queue = new self();

        while ($msgObj = $queue->pull($queueName, 5)) {
            $msg = json_decode($msgObj->getData(), true);

            if (isset($msg['type']) && $msg['type'] === 'job') {
                if (!isset($msg['method'])) {
                    wa_err('no function/method specified for job id #' . $msgObj->getId() . " name={$msg['name']}.. Burying.");
                    $msgObj->delete();
                    break;
                }

                $params = isset($msg['params']) ? $msg['params'] : false;
                if (isset($msg['class']) && $msg['class']) {
                    $result = call_user_func_array([$msg['class'], $msg['method']], $params);
                } else {
                    $result = call_user_func_array($msg['method'], $params);
                }

                if ($result) {
                    $msgObj->done();
                } else {
                    wa_err('job id #' . $msgObj->getId() . " name={$msg['name']} returned false.. Deleting.");
                    $msgObj->delete();
                }
            }
        }
    }

    // ── Internal ──────────────────────────────────────────────────────────────

    /**
     * Wrap a raw payload in a `QueueJobOrMessage` if it is not already one.
     *
     * @param  mixed $msgOrJob
     * @return QueueJobOrMessage
     */
    protected function toObj(mixed $msgOrJob): QueueJobOrMessage
    {
        if ($msgOrJob instanceof QueueJobOrMessage) {
            return $msgOrJob;
        }
        return new QueueJobOrMessage($this->queueObj, $msgOrJob);
    }
}
