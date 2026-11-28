<?php
namespace App\Lib\Harvester\Http\Go;

/**
 * The Go transport sent nothing for this call (the pass was cancelled, its time ran out before its turn, its caller's
 * queue was full, the transport was stopping, the ledger refused it, or its connection to Ujeebu was never made): it
 * cost nothing, so its reservation is given back (UjeebuProvider). Its message says why, in the words the read
 * classifiers read (a host that does not resolve, a refused connection, as libcurl says them).
 */
final class NotSent extends \RuntimeException
{
    public function __construct(string $message, public readonly string $why = '')
    {
        parent::__construct($message);
    }
}
