<?php
namespace Taphra\Db;

/**
 * Thrown by DataStore::findOrFail() when no row matches.
 *
 * Part of taphra/db, so it carries no framework dependency. Inside a Taphra
 * application the HTTP layer maps it to a 404 response.
 */
class RecordNotFoundException extends DataStoreException {}
