<?php
namespace Taphra\Db;

/**
 * Thrown by DataStore and related classes for configuration, query, and runtime errors.
 * Extends RuntimeException so it carries no dependency on taphra/taphra core.
 */
class DataStoreException extends \RuntimeException implements \Taphra\TaphraExceptionInterface {}
