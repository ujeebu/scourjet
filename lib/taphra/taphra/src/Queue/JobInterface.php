<?php
namespace Taphra\Queue;

/**
 * Marks a class whose public static methods queue workers may run.
 *
 * queue:work (and Queue::processJobs()) only call `[class, method]` from a
 * job payload when the class implements this interface and the method is a
 * public static method of it (not a magic `__` method). Plain functions and
 * other classes are refused, so whoever can write to the queue cannot make
 * the worker call arbitrary PHP functions.
 *
 *   final class SendInvoiceJob implements JobInterface
 *   {
 *       public static function handle(int $invoiceId): bool { ... }
 *   }
 *
 *   Queue::connection('default')->push('jobs', json_encode([
 *       'type'   => 'job',
 *       'name'   => 'send_invoice',
 *       'class'  => SendInvoiceJob::class,
 *       'method' => 'handle',
 *       'params' => [42],
 *   ]));
 *
 * The framework's own Email::processQueue (used by Email::queue()) is also
 * accepted.
 */
interface JobInterface
{
}
