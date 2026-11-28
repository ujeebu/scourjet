<?php
namespace Taphra\Queue;

/*

Taphra (http://www.taphra.com)

*/

/**
 * uses Pheanstalk, one of the several beanstalkd php apis [https://github.com/pda/pheanstalk/]
 * Also for more details about beanstalk api calls [http://beanstalkc.readthedocs.org/en/latest/tutorial.html]
 */

use Pheanstalk\Pheanstalk;


class BeanstalkdQueue extends AbstractQueue {

  protected $pheanstalk = null;
  protected string $curQueueName = '';

  /**
   * @param array $config  array(host, port)
   */
  public function __construct(array $config) {
    $this->pheanstalk = new Pheanstalk($config['host'], $config['port']);
  }

  public function push(string $queueName, QueueJobOrMessage $msgOrJob): mixed {
    return $this->pheanstalk->useTube($queueName)->put($msgOrJob->getData());
  }

  /**
   * @param string   $queueName
   * @param int|null $timeout  null = block forever; 0 = return immediately
   */
  public function pull(string $queueName, ?int $timeout = null): ?QueueJobOrMessage {
    if ($this->curQueueName !== $queueName) {
      $this->pheanstalk->watch($queueName);
      $this->curQueueName = $queueName;
    }

    $job = $this->pheanstalk->reserve($timeout);
    if ($job) {
      return new QueueJobOrMessage($this, $job->getData(), $job->getId());
    }

    return null;
  }

  public function getJobById(string $jobId): ?QueueJobOrMessage {
    try {
      $job = $this->pheanstalk->peek($jobId);
    } catch (\Exception $e) {
      $this->log("Pheanstalk - " . $e->getMessage());
      return null;
    }
    if ($job) {
      return new QueueJobOrMessage($this, $job->getData(), $job->getId());
    }
    $this->log("Pheanstalk - No Error but job is empty");
    return null;
  }

  public function delete(string $jobId): void {
    $job = $this->pheanstalk->peek($jobId);
    $this->pheanstalk->bury($job);
  }

  public function done(string $jobId): void {
    $job = $this->pheanstalk->peek($jobId);
    $this->pheanstalk->delete($job);
  }

  public function requeue(string $jobId): void {
    $job = $this->pheanstalk->peek($jobId);
    $this->pheanstalk->release($job);
  }

  public function clear(string $queueName): void {
    try {
      while ($job = $this->pheanstalk->peekReady($queueName)) {
        $this->pheanstalk->bury($job);
      }
      while ($job = $this->pheanstalk->peekDelayed($queueName)) {
        $this->pheanstalk->bury($job);
      }
      while ($job = $this->pheanstalk->peekBuried($queueName)) {
        $this->pheanstalk->bury($job);
      }
    } catch (\Exception $e) {
      $this->dbg("BeanstalkQueue:clear() " . $e->getMessage());
    }
  }

}
