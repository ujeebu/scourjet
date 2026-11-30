<?php
namespace Taphra\Queue;

/*

Taphra (https://github.com/taphra/taphra)

*/

/**
 * uses Pheanstalk, one of the several beanstalkd php apis [https://github.com/pda/pheanstalk/]
 * Also for more details about beanstalk api calls [http://beanstalkc.readthedocs.org/en/latest/tutorial.html]
 *
 * Payloads are stored with QueuePayload: strings as they are, arrays and
 * other values as JSON that pull() decodes again.
 */

use Pheanstalk\Contract\PheanstalkInterface;
use Pheanstalk\JobId;
use Pheanstalk\Pheanstalk;


class BeanstalkdQueue extends AbstractQueue {

  /** @var PheanstalkInterface */
  protected $pheanstalk = null;
  protected string $curQueueName = '';

  /**
   * @param array                    $config  host (default 127.0.0.1), port (default 11300), timeout (connect, seconds)
   * @param PheanstalkInterface|null $client  Ready client to use instead (tests, custom sockets)
   */
  public function __construct(array $config, ?PheanstalkInterface $client = null) {
    $this->pheanstalk = $client ?? Pheanstalk::create(
      (string) ($config['host'] ?? '127.0.0.1'),
      (int) ($config['port'] ?? 11300),
      (int) ($config['timeout'] ?? 10)
    );
  }

  /**
   * Put the job's data on the tube named $queueName.
   *
   * @return mixed The Pheanstalk job that was stored; its getId() is the beanstalkd job id.
   */
  public function push(string $queueName, QueueJobOrMessage $msgOrJob): mixed {
    return $this->pheanstalk->useTube($queueName)->put(QueuePayload::encode($msgOrJob->getData()));
  }

  /**
   * @param string   $queueName
   * @param int|null $timeout  null = block forever; 0 = return immediately
   */
  public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage {
    if ($this->curQueueName !== $queueName) {
      // Watch only this tube, so jobs of the default tube are not taken too.
      $this->pheanstalk->watchOnly($queueName);
      $this->curQueueName = $queueName;
    }

    $job = $timeout === null
      ? $this->pheanstalk->reserve()
      : $this->pheanstalk->reserveWithTimeout(max(0, $timeout));
    if ($job) {
      return new QueueJobOrMessage($this, QueuePayload::decode($job->getData()), (string) $job->getId());
    }

    return null;
  }

  /**
   * Look at a job by its beanstalkd id without reserving it.
   *
   * @return QueueJobOrMessage|null null (and the error is logged) when beanstalkd has no such job or the call fails.
   */
  public function getJobById(string $jobId): ?QueueJobOrMessage {
    try {
      $job = $this->pheanstalk->peek(new JobId((int) $jobId));
    } catch (\Exception $e) {
      $this->log("Pheanstalk - " . $e->getMessage());
      return null;
    }
    return new QueueJobOrMessage($this, QueuePayload::decode($job->getData()), (string) $job->getId());
  }

  /** Dead-letter a reserved job: it is buried (kept, never retried). */
  public function delete(string $jobId): void {
    $this->pheanstalk->bury(new JobId((int) $jobId));
  }

  /** Acknowledge a reserved job: it is removed from beanstalkd. */
  public function done(string $jobId): void {
    $this->pheanstalk->delete(new JobId((int) $jobId));
  }

  /** Put a reserved job back in its tube to be retried. */
  public function requeue(string $jobId): void {
    $this->pheanstalk->release(new JobId((int) $jobId));
  }

  /** Remove every ready, delayed and buried job of the tube. */
  public function clear(string $queueName): void {
    try {
      $this->pheanstalk->useTube($queueName);
      foreach (['peekReady', 'peekDelayed', 'peekBuried'] as $peek) {
        while ($job = $this->pheanstalk->$peek()) {
          $this->pheanstalk->delete($job);
        }
      }
    } catch (\Exception $e) {
      $this->dbg("BeanstalkQueue:clear() " . $e->getMessage());
    }
  }

}
