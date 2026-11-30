<?php
namespace Taphra;

/**
 * Marker interface of every exception class of Taphra and its packages.
 *
 * Catch it to handle any Taphra error in one place, whatever its base
 * class (\RuntimeException, \InvalidArgumentException…):
 *
 *   try {
 *       $orders->insert($row);
 *   } catch (\Taphra\TaphraExceptionInterface $e) {
 *       // a DbException, DataStoreException, HttpException, AiException…
 *   }
 *
 * It lives in taphra/container, which every Taphra package can depend on.
 */
interface TaphraExceptionInterface extends \Throwable
{
}
