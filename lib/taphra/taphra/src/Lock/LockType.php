<?php
namespace Taphra\Lock;

/**
 * Enum of available distributed lock drivers.
 *
 * Usage:
 *   Lock::getLock('report-generation', LockType::File);
 *   Lock::getLock('cron-import',       LockType::Database);
 *
 * The string-backed values match the YAML config values
 * (app.lock.method: 'file' | 'database').
 */
enum LockType: string
{
    case File     = 'file';
    case Database = 'database';
}
