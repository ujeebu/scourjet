<?php
namespace Taphra\Queue;

use Taphra\TaphraObject;
use Taphra\TaphraException;
use Taphra\Config;

/*
Taphra (https://github.com/taphra/taphra)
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
 *   $q->push('jobs', serialize($payload));   // a string is stored as it is
 *   $q->push('jobs', ['id' => 7]);            // an array comes back as an array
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
     * before being passed to the driver. The built-in drivers store a string
     * exactly as it is and an array (or any other value) as JSON, which
     * pull() decodes again: the job gets the same array back (see QueuePayload).
     *
     * @param  string $queueName  Channel / tube name.
     * @param  mixed  $msgOrJob   Payload string, array, or `QueueJobOrMessage`.
     * @return mixed              Driver-specific result (usually the new job ID).
     * @throws \InvalidArgumentException  When the payload cannot be stored as JSON.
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
     * The class must implement JobInterface (see resolveJobCallable()). The
     * callback must return true on success and false on failure. Failed or
     * refused jobs are deleted from the queue.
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
            $msg = self::decodeJob($msgObj->getData());

            if (isset($msg['type']) && $msg['type'] === 'job') {
                if (!isset($msg['method'])) {
                    $queue->err('no function/method specified for job id #' . $msgObj->getId() . " name={$msg['name']}.. Burying.");
                    $msgObj->delete();
                    break;
                }

                $params = isset($msg['params']) && is_array($msg['params']) ? array_values($msg['params']) : [];
                try {
                    $callable = self::resolveJobCallable($msg);
                } catch (\Throwable $e) {
                    $queue->err('job id #' . $msgObj->getId() . ' refused: ' . $e->getMessage());
                    $msgObj->delete();
                    continue;
                }
                try {
                    $result = call_user_func_array($callable, $params);
                } catch (\Throwable $e) {
                    $queue->err('job id #' . $msgObj->getId() . ' failed: ' . $e->getMessage() . '.. Deleting.');
                    $msgObj->delete();
                    continue;
                }

                if ($result) {
                    $msgObj->done();
                } else {
                    $queue->err('job id #' . $msgObj->getId() . " name={$msg['name']} returned false.. Deleting.");
                    $msgObj->delete();
                }
            }
        }
    }

    /**
     * Resolve the callable a job payload names, or throw when the payload
     * may not be run.
     *
     * Accepted: `[class, method]` where class implements JobInterface and
     * method is one of its public static methods (no `__` magic methods), and
     * the framework's Email::processQueue. Bare function names and any other
     * class are refused: a queue payload must never be able to call arbitrary
     * PHP functions.
     *
     * @param  array $msg  Decoded job payload.
     * @return callable
     * @throws \InvalidArgumentException  When the payload names something else.
     */
    public static function resolveJobCallable(array $msg): callable
    {
        $class  = isset($msg['class']) && is_string($msg['class']) ? ltrim($msg['class'], '\\') : '';
        $method = isset($msg['method']) && is_string($msg['method']) ? $msg['method'] : '';

        if ($class === '' || $method === '') {
            throw new \InvalidArgumentException(
                'Job payload must name a class implementing ' . JobInterface::class . ' and one of its static methods.'
            );
        }

        // The framework's own email job (Email::queue() pushes this).
        if (($class === 'Email' || $class === \Taphra\Email::class) && $method === 'processQueue') {
            return [\Taphra\Email::class, 'processQueue'];
        }

        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\\\\[A-Za-z_][A-Za-z0-9_]*)*$/', $class)
            || !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $method)
            || strncmp($method, '__', 2) === 0) {
            throw new \InvalidArgumentException('Job payload has an invalid class or method name.');
        }
        if (!class_exists($class) || !is_subclass_of($class, JobInterface::class)) {
            throw new \InvalidArgumentException("Job class {$class} does not implement " . JobInterface::class . '.');
        }
        $ref = new \ReflectionMethod($class, $method);
        if (!$ref->isPublic() || !$ref->isStatic()) {
            throw new \InvalidArgumentException("Job method {$class}::{$method} must be public and static.");
        }
        return [$class, $method];
    }

    /**
     * The job array of a pulled payload: a job pushed as an array comes back
     * as that array, a job pushed as a JSON string is decoded.
     *
     * @param  mixed $data  QueueJobOrMessage::getData() of a pulled job.
     * @return array|null   null when the payload is not a job array.
     */
    public static function decodeJob(mixed $data): ?array
    {
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        return is_array($data) ? $data : null;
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
